<?php

namespace App\Services\Agent\Compaction;

use App\Contracts\Agent\Compaction\CompactionServiceInterface;
use App\Contracts\Agent\CommandInstructionBuilderInterface;
use App\Contracts\Agent\CommandParserInterface;
use App\Contracts\Agent\ToolCallParserInterface;
use App\Contracts\Agent\ContextModeResolverInterface;
use App\Contracts\Agent\Journal\JournalServiceInterface;
use App\Contracts\Agent\Memory\MemoryServiceInterface;
use App\Contracts\Agent\Models\PresetRegistryInterface;
use App\Contracts\Agent\Models\PresetServiceInterface;
use App\Contracts\Agent\Plugins\PluginMetadataServiceInterface;
use App\Contracts\Agent\ShortcodeManagerServiceInterface;
use App\Models\AiPreset;
use App\Models\Message;
use App\Services\Agent\DTO\ModelRequestDTO;
use Psr\Log\LoggerInterface;

/**
 * CompactionService — see interface for the contract.
 *
 * The compressor-preset invocation mirrors InnerVoiceEnricher::callVoice:
 * applyPreset → assemble a flat synthetic context → engine->generate over a
 * ModelRequestDTO → strip_tags the text → restore the main preset in finally.
 * We do NOT route the compressor output through AgentActionsHandler: the
 * compressor is a pure summariser, we want its text, not tool execution.
 *
 * The recap write mirrors ChatService::sendVoiceInput: role=user,
 * from_user_id=null, is_visible_to_user=true, metadata['source'] set — plus a
 * metadata['compaction'] range so a future "unfold / show original" path stays
 * open, and (pool mode) the recap enters via inputPoolService like any source.
 */
class CompactionService implements CompactionServiceInterface
{
    /**
     * Label wrapping the recap text in the window. English on purpose: it is
     * addressed to the MODEL, not the user, and every model reads English —
     * not worth another options row. The first-person body comes from the
     * compressor; this wrapper only tells the model what kind of message it is.
     */
    private const RECAP_LABEL = '[Recovered context — the conversation so far was '
        . 'consolidated into memory and the working window was cleared. '
        . 'This is your own summary of what came before]';

    /**
     * Breather between the compressor generation and returning to the cycle,
     * so two back-to-back provider hits (compressor, then the speaking pass
     * that follows in the same tick) don't risk a rate-limit. Mirrors
     * Agent::PRE_PASS_COOLDOWN_SECONDS.
     */
    private const COOLDOWN_SECONDS = 3;

    /**
     * "Fold is near" notice state (set by Agent::maybeCompact, shown once by
     * CycleContextBuilder, reset here after every fold).
     */
    public const NOTICE_NAMESPACE = 'compaction';
    public const NOTICE_GIVEN     = 'notice_given';
    public const NOTICE_PENDING   = 'notice_pending';

    /** Work mode: how many last steps are quoted verbatim into the recap */
    private const LAST_STEPS = 2;

    public function __construct(
        protected Message                            $messageModel,
        protected PresetServiceInterface             $presetService,
        protected PresetRegistryInterface            $presetRegistry,
        protected JournalServiceInterface            $journalService,
        protected MemoryServiceInterface             $memoryService,
        protected CommandInstructionBuilderInterface $commandInstructionBuilder,
        protected ShortcodeManagerServiceInterface   $shortcodeManagerService,
        protected PluginMetadataServiceInterface     $pluginMetadataService,
        protected ContextModeResolverInterface       $contextModeResolver,
        protected \App\Contracts\Agent\PluginRegistryInterface $pluginRegistry,
        protected LoggerInterface                    $logger,
        protected ?CommandParserInterface            $commandParser = null,
        protected ?ToolCallParserInterface           $toolCallParser = null,
    ) {
    }

    /**
     * @inheritDoc
     */
    /**
     * @param string|null $focus      Agent-given focus ([compact] content). Steers the
     *                                compressor AND may pick the journal entry type.
     * @param string|null $threadHint System-given hint (e.g. the goal in focus during a
     *                                watchdog fold). Steers the compressor ONLY — never
     *                                the journal type, so a goal title that happens to
     *                                contain "task"/"state" can't flip the entry type.
     */
    public function compact(AiPreset $preset, ?string $focus = null, ?string $threadHint = null): ?Message
    {
        // Feature gate: no compressor preset → compaction is off.
        $compressorId = $preset->getCompressorPresetId();
        if ($compressorId === null) {
            $this->logger->info('CompactionService: no compressor preset configured — skipping', [
                'preset_id' => $preset->getId(),
            ]);
            return null;
        }

        $compressor = $this->presetService->findById($compressorId);
        if (!$compressor || !$compressor->isActive()) {
            $this->logger->warning('CompactionService: compressor preset missing or inactive — skipping', [
                'preset_id'     => $preset->getId(),
                'compressor_id' => $compressorId,
            ]);
            return null;
        }

        // Work mode may have its own compressor (work-state profile). Missing
        // or inactive → the main one, never a skipped fold.
        $extended = $this->contextModeResolver->isExtended($preset);
        $workId   = $preset->getCompressorExtendedPresetId();
        if ($extended && $workId !== null && $workId !== $compressorId) {
            $work = $this->presetService->findById($workId);
            if ($work && $work->isActive()) {
                $compressor = $work;
            } else {
                $this->logger->warning('CompactionService: work-mode compressor missing or inactive — using the main one', [
                    'preset_id'     => $preset->getId(),
                    'compressor_id' => $workId,
                ]);
            }
        }

        $lastAgentTurnId = (int) ($this->messageModel
            ->forPreset($preset->getId())
            ->activeWindow()
            ->whereIn('role', ['command','assistant','thinking'])
            ->max('id') ?? 0);

        // The fresh recap represents the active window boundary; we do not fold it.
        // OLD recaps, conversely, are sent to the fold: otherwise, they accumulate
        // (remaining compacted=0 indefinitely) and inflate activeWindowCount,
        // causing the watchdog to trigger increasingly often.
        $latestRecapId = (int) ($this->messageModel
            ->forPreset($preset->getId())
            ->activeWindow()
            ->where('metadata->source', Message::SOURCE_COMPACTION)
            ->max('id') ?? 0);

        // ── Gather the foldable range ─────────────────────────────────────────
        // Active window, excluding any existing recap (a recap must survive its
        // own future compaction — it IS the nerve holding the thread; folding it
        // away would lose exactly what we kept). System rows are excluded to
        // match what the context builders actually feed the model.
        $foldable = $this->messageModel
            ->forPreset($preset->getId())
            ->activeWindow()
            ->where('role', '!=', 'system')
            ->when($lastAgentTurnId > 0, fn ($q) => $q->where('id', '<=', $lastAgentTurnId))
            ->when($latestRecapId > 0, fn ($q) => $q->where('id', '!=', $latestRecapId))
            ->orderBy('id', 'asc')
            ->get();

        // Nothing meaningful to fold — don't burn a generation.
        if ($foldable->count() < 2) {
            $this->logger->info('CompactionService: foldable range too small — skipping', [
                'preset_id' => $preset->getId(),
                'count'     => $foldable->count(),
            ]);
            return null;
        }

        $fromId = (int) $foldable->first()->id;
        $toId   = (int) $foldable->last()->id;

        // Result rows of the range. Tool output is what work is made of, but
        // in tag mode it lives in role=system rows (not part of the foldable
        // set — the context builders don't feed them to the model), so they
        // are read separately and merged back in id order for the transcript.
        $resultRows = $this->messageModel
            ->forPreset($preset->getId())
            ->where('role', 'system')
            ->whereBetween('id', [$fromId, $toId])
            ->orderBy('id', 'asc')
            ->get();

        // The fold ends at the last agent turn, so the result of that very
        // turn (the next row) is outside the range — and it is exactly the
        // one the agent needs most. Read it for the transcript only; marking
        // below stays on [fromId, toId] as before.
        $following = $this->messageModel
            ->forPreset($preset->getId())
            ->where('id', '>', $toId)
            ->orderBy('id', 'asc')
            ->first();
        if ($following !== null && in_array($following->role, ['result', 'system'], true)) {
            $resultRows->push($following);
        }

        $transcript = new FoldTranscript(
            $foldable->concat($resultRows)->sortBy('id')->values(),
            $this->commandParser ?? app(CommandParserInterface::class),
            $this->toolCallParser ?? app(ToolCallParserInterface::class),
        );

        // ── Generate the recap text via the compressor preset ─────────────────
        $recapText = $this->generateRecap($compressor, $transcript, $focus, $threadHint);

        if ($recapText === null || $recapText === '') {
            $this->logger->warning('CompactionService: compressor returned empty — aborting, window untouched', [
                'preset_id'     => $preset->getId(),
                'compressor_id' => $compressorId,
            ]);
            return null;
        }

        // ── Write order matters ───────────────────────────────────────────────
        // 1) journal (durable safety net), 2) recap message into the window,
        // 3) mark the folded range. The recap row must exist BEFORE the mark so
        // the next context assembly sees a non-empty window with the recap as
        // its trailing turn (otherwise the builder's empty-context branch would
        // fire and inject a cold-start instruction instead).

        $this->writeJournal($preset, $recapText, $focus);

        // The desk survives the fold (loaded skills are re-injected every cycle), so
        // the recap says what is on it: facts, not a decision. Window recap only —
        // the journal keeps the pure summary.
        // Recorded parts go next to the retold part, never through it: the
        // ledger of actions always, the verbatim last steps in work mode.
        $body     = FoldTranscript::assemble(
            $recapText,
            $transcript->ledger(),
            $extended ? $transcript->lastSteps(self::LAST_STEPS) : '',
        );

        $recap = $this->writeRecapMessage($preset, $this->withLoadedSkillsSnapshot($preset, $body), $fromId, $toId);

        // Mark the folded range compacted. The recap itself is NOT in this set
        // (it was created just now with a higher id, outside [fromId, toId]).
        $this->messageModel
            ->forPreset($preset->getId())
            ->whereBetween('id', [$fromId, $toId])
            ->update(['compacted' => true]);

        // A new window: the "fold is near" notice may be given again later.
        $this->clearFoldNotice($preset);

        $this->logger->info('CompactionService: compacted window', [
            'preset_id'  => $preset->getId(),
            'from_id'    => $fromId,
            'to_id'      => $toId,
            'folded'     => $foldable->count(),
            'recap_id'   => $recap->id,
        ]);

        // Breather before the cycle's speaking pass hits the provider again.
        sleep(self::COOLDOWN_SECONDS);

        return $recap;
    }

    /**
     * @inheritDoc
     */
    public function activeWindowCount(AiPreset $preset): int
    {
        return $this->messageModel
            ->forPreset($preset->getId())
            ->activeWindow()
            ->where('role', '!=', 'system')
            ->count();
    }

    /**
     * Run the compressor preset over the foldable range and return clean text.
     *
     * Skeleton copied from InnerVoiceEnricher::callVoice: apply the compressor
     * preset, build a flat synthetic context from the range, generate, strip
     * tags, restore the main preset in finally. No tools attached — we want
     * text, not tool calls.
     */
    private function generateRecap(
        $compressor,
        FoldTranscript $transcript,
        ?string $focus,
        ?string $threadHint = null
    ): ?string {
        try {
            $this->pluginRegistry->applyPreset($compressor);

            // Calls rendered readably, each followed by its result; our own
            // "Continue" nudges dropped; images as their traces.
            $conversationText = $transcript->compressorText();

            if (trim($conversationText) === '') {
                return null;
            }

            $focusNote = ($focus !== null && trim($focus) !== '')
                ? "\n\nThis time, focus on: " . trim($focus)
                : '';

            if ($threadHint !== null && trim($threadHint) !== '') {
                $focusNote .= "\n\n" . trim($threadHint);
            }

            $flatContext = [[
                'role'         => 'user',
                'content'      => "=== CONVERSATION TO CONSOLIDATE ===\n{$conversationText}\n=== END ==="
                    . $focusNote,
                'from_user_id' => null,
            ]];

            $engine   = $this->presetRegistry->createInstance($compressor->getId());
            $response = $engine->generate(new ModelRequestDTO(
                preset:                    $compressor,
                memoryService:             $this->memoryService,
                commandInstructionBuilder: $this->commandInstructionBuilder,
                shortcodeManager:          $this->shortcodeManagerService,
                pluginMetadataService:     $this->pluginMetadataService,
                context:                   $flatContext,
            ));

            if ($response->isError()) {
                $this->logger->warning('CompactionService: compressor generation error', [
                    'compressor_id' => $compressor->getId(),
                    'error'         => $response->getResponse(),
                ]);
                return null;
            }

            return trim(strip_tags($response->getResponse())) ?: null;

        } catch (\Throwable $e) {
            $this->logger->error('CompactionService::generateRecap error: ' . $e->getMessage(), [
                'compressor_id' => $compressor->getId(),
                'trace'         => $e->getTraceAsString(),
            ]);
            return null;
        } finally {
            // Always restore the thinking preset's plugin context.
            // (The caller applies it again before generation anyway, but leaving
            // the compressor applied here would be a latent footgun.)
        }
    }

    /**
     * Write the recap into the journal as an episodic entry — the durable
     * safety net. Type follows the active context mode (extended = work =
     * observation; normal = reflection), overridable by an explicit focus:
     * a "task"/"state" focus forces observation, anything else leaves the
     * mode-derived default.
     *
     * The recap is split across the journal's two text fields: a short gist
     * (first sentence) into summary (varchar 255, the listing header) and the
     * full recap into details (TEXT). This uses the "type | summary | details"
     * format as designed and avoids truncating a paragraph-length recap at the
     * summary column boundary. addEntry() parses '|' as field separators, so
     * pipes in both parts are neutralised first.
     */
    private function writeJournal(AiPreset $preset, string $recapText, ?string $focus): void
    {
        try {
            $type = $this->contextModeResolver->isExtended($preset) ? 'observation' : 'reflection';

            if ($focus !== null) {
                $f = strtolower(trim($focus));
                if (str_contains($f, 'task') || str_contains($f, 'state')) {
                    $type = 'observation';
                } elseif (str_contains($f, 'salien') || str_contains($f, 'reflect')) {
                    $type = 'reflection';
                }
            }

            // Journal's summary column is varchar(255); details is TEXT. A recap
            // is a paragraph, so putting the whole thing in summary truncates it
            // at the column boundary. Split instead — exactly what the journal's
            // "type | summary | details" format is designed for: a short gist as
            // the summary (the one-line header shown in listings) and the full
            // recap as details (TEXT, untruncated). Embedding is computed over
            // summary+details in addEntry(), so semantic search still sees the
            // whole recap. Pipes are neutralised in both parts so addEntry()'s
            // '|' parsing doesn't mis-split the text into spurious fields.
            $gist         = $this->firstSentence($recapText);
            $safeSummary  = str_replace('|', '—', $gist);
            $safeDetails  = str_replace('|', '—', $recapText);

            $result = $this->journalService->addEntry(
                $preset,
                "{$type} | {$safeSummary} | {$safeDetails}"
            );

            if (!($result['success'] ?? false)) {
                $this->logger->warning('CompactionService: journal write reported failure', [
                    'preset_id' => $preset->getId(),
                    'message'   => $result['message'] ?? null,
                ]);
            }
        } catch (\Throwable $e) {
            // Journal is the safety net, but a journal failure must not abort the
            // compaction — the recap message + fold still proceed. Log and move on.
            $this->logger->error('CompactionService::writeJournal error: ' . $e->getMessage(), [
                'preset_id' => $preset->getId(),
            ]);
        }
    }

    /**
     * Extract a short gist for the journal summary column (varchar 255).
     *
     * Takes the first sentence (up to the first . ! ? … including their
     * multibyte forms), and hard-caps at 200 chars as a floor of safety — a
     * single very long sentence must still fit the column with room to spare.
     * The FULL recap always lives in details regardless, so nothing this
     * trims is lost; this is only the listing header.
     */
    private function firstSentence(string $text): string
    {
        $text = trim(preg_replace('/\s+/', ' ', $text));

        if ($text === '') {
            return '(empty recap)';
        }

        // First sentence-ending punctuation (ASCII + common multibyte).
        if (preg_match('/^(.*?[.!?…])(\s|$)/u', $text, $m)) {
            $candidate = trim($m[1]);
            if ($candidate !== '' && mb_strlen($candidate) <= 200) {
                return $candidate;
            }
        }

        // No sentence break within range (or first sentence too long): hard cap.
        if (mb_strlen($text) > 200) {
            return rtrim(mb_substr($text, 0, 197)) . '…';
        }

        return $text;
    }

    /**
     * Write the recap message into the active window.
     *
     * Two branches, same as every other inbound source in ChatService:
     *   pool mode → enter via inputPoolService so it joins the JSON payload
     *   plain     → a direct role=user row
     *
     * Either way metadata carries source=compaction (so cycleWasOrchestrated
     * won't mistake it for external input and drag the cycle into pipeline
     * mode) and the folded id range (for a future unfold path).
     */
    /**
     * Write the recap message into the active window.
     *
     * The recap is NOT a pool source. A pool source is an *input* (a sensor
     * reading, a user turn) that gets woven into the next JSON payload mixed
     * with everything else. The recap is not input — it is the window boundary,
     * the agent's own consolidated memory opening the fresh window. Mixing it
     * into the pool JSON would bury it among current inputs instead of letting
     * it stand as the trailing turn the cycle continues from. So it is written
     * the same way in both modes: a direct, persisted role=user row.
     *
     * The context builders' "last message is user → no continuation needed"
     * logic then picks it up as the trailing turn (it IS role=user), in pool
     * mode and plain mode alike — the recap row sits after any pool flush, so
     * it is what the model sees last.
     *
     * metadata carries source=compaction (so cycleWasOrchestrated won't mistake
     * it for external input and drag the cycle into pipeline mode) and the
     * folded id range (for a future unfold path). Both survive because we own
     * the row directly rather than delegating it to the pool flush.
     */
    /**
     * Append the deterministic loaded-skills line (SkillService::loadedSkillsSnapshot)
     * to the recap. Never fatal: compaction must not fail over a courtesy line.
     */
    private function withLoadedSkillsSnapshot(AiPreset $preset, string $recapText): string
    {
        try {
            /** @var \App\Services\Agent\Skills\SkillLoadService $load */
            $load   = app(\App\Services\Agent\Skills\SkillLoadService::class);
            $loaded = $load->loadedSkillNumbers($preset);
            if ($loaded === []) {
                return $recapText;
            }
            $line = app(\App\Contracts\Agent\Skills\SkillServiceInterface::class)
                ->loadedSkillsSnapshot($preset, $loaded, $load->untouchedCycles($preset));
            return $line === '' ? $recapText : rtrim($recapText) . "\n\n" . $line;
        } catch (\Throwable $e) {
            $this->logger->warning('CompactionService: loaded-skills snapshot failed — recap written without it', [
                'preset_id' => $preset->getId(),
                'error'     => $e->getMessage(),
            ]);
            return $recapText;
        }
    }

    private function clearFoldNotice(AiPreset $preset): void
    {
        foreach ([self::NOTICE_GIVEN, self::NOTICE_PENDING] as $key) {
            try {
                $this->pluginMetadataService->remove($preset, self::NOTICE_NAMESPACE, $key);
            } catch (\Throwable $e) {
                $this->logger->warning('CompactionService: could not reset the fold notice', [
                    'key'   => $key,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    private function writeRecapMessage(AiPreset $preset, string $recapText, int $fromId, int $toId): Message
    {
        $body = self::RECAP_LABEL . "\n" . $recapText;

        return $this->messageModel->create([
            'role'               => 'user',
            'content'            => $body,
            'from_user_id'       => null,
            'preset_id'          => $preset->getId(),
            'is_visible_to_user' => true,
            'compacted'          => false, // the recap IS the active summary — stays in-window
            'metadata'           => [
                'source'     => Message::SOURCE_COMPACTION,
                'kind'       => Message::KIND_RECAP,
                'compaction' => ['from_id' => $fromId, 'to_id' => $toId],
            ],
        ]);
    }
}
