<?php

namespace App\Services\Agent\Plugins;

use App\Contracts\Agent\CommandPluginInterface;
use App\Contracts\Agent\Plugins\PluginMetadataServiceInterface;
use App\Models\Message;
use App\Services\Agent\Plugins\DTO\PluginExecutionContext;
use App\Services\Agent\Plugins\Traits\PluginConfigTrait;
use App\Services\Agent\Plugins\Traits\PluginExecutionMetaTrait;
use App\Services\Agent\Plugins\Traits\PluginMethodTrait;

/**
 * CompactPlugin — agent-initiated memory consolidation.
 *
 * The agent calls this on a logical boundary (a topic closed, a task finished,
 * the conversation's centre of gravity moved) to fold the current window into a
 * first-person recap and clear the working context — the "sleep / consolidate"
 * cycle. It does NOT compact inline: like Reflect, it sets a one-shot flag that
 * the agent handler consumes at the START of the next cycle, before the context
 * is assembled, so the fold happens against a settled window and the recap is
 * in place before the builder runs.
 *
 * Usage (tag mode):
 *   [compact][/compact]                 — consolidate now, profile from context mode
 *   [compact]task-state[/compact]       — consolidate, bias toward task-state
 *   [compact]salience[/compact]         — consolidate, bias toward what mattered
 *
 *   [compact unfold][/compact]          — read back the raw messages of the latest fold
 *   [compact unfold]2[/compact]         — the fold before that; "2 | 3" = its page 3
 *
 * Usage (tool_calls mode):
 *   compact(content: "")                — consolidate now
 *   compact(content: "task-state")      — with a focus hint
 *   compact(method: "unfold", content: "")
 *
 * The focus string is forwarded to the compressor prompt AND selects the
 * journal entry type for this one pass (task/state → observation, salience/
 * reflect → reflection); empty leaves the mode-derived default.
 *
 * Watchdog compaction (forced when the window grows past the preset's limit)
 * runs the same CompactionService directly and does not touch this plugin —
 * this plugin is only the agent-driven trigger.
 */
class CompactPlugin implements CommandPluginInterface
{
    use PluginMethodTrait;
    use PluginConfigTrait;
    use PluginExecutionMetaTrait;

    public const PLUGIN_NAME = 'compact';

    /** Plugin-metadata namespace/keys for the one-shot handoff to the cycle. */
    public const META_PENDING = 'pending';
    public const META_FOCUS   = 'focus';

    /** Characters of folded transcript returned per unfold page. */
    private const UNFOLD_PAGE_CHARS = 8000;

    /** Any single message is clipped to this in an unfold. */
    private const UNFOLD_MESSAGE_CHARS = 1500;

    public function __construct(
        protected PluginMetadataServiceInterface $pluginMetadataService,
        protected Message $messageModel,
    ) {
    }

    public function getName(): string
    {
        return self::PLUGIN_NAME;
    }

    public function getDescription(array $config = []): string
    {
        return 'Consolidate the current conversation into memory and clear the working window. '
            . 'Use on a logical boundary — a topic closed, a task done — to keep a continuous sense '
            . 'of self without carrying the whole raw context. Your summary is kept; details remain '
            . 'reachable: the recap goes to the journal, and the raw messages of a fold can be read back '
            . 'with unfold.';
    }

    public function getInstructions(array $config = []): array
    {
        return [
            'Consolidate now: [compact][/compact]',
            'With a focus on task state: [compact]task-state[/compact]',
            'With a focus on what mattered: [compact]salience[/compact]',
            'Takes effect at the start of the next cycle: the window is folded into a first-person '
                . 'recap and cleared, and your recap returns as the opening of the fresh window. '
                . 'The recap is kept in the journal; the raw messages are not searchable by recall, '
                . 'but you can read them back:',
            'Read the raw messages of the latest fold: [compact unfold][/compact]',
            'The fold before it: [compact unfold]2[/compact] — page 3 of it: [compact unfold]2 | 3[/compact]',
        ];
    }

    public function getToolSchema(array $config = []): array
    {
        return [
            'name'        => self::PLUGIN_NAME,
            'description' => 'Consolidate the current conversation into memory and clear the working '
                . 'window, keeping a first-person recap. Use on a logical boundary (topic closed, task '
                . 'done). Takes effect at the start of the next cycle. The recap goes to the journal; '
                . 'the raw folded messages are not searchable by recall, but method "unfold" reads them back.',
            'parameters'  => [
                'type'       => 'object',
                'properties' => [
                    'method' => [
                        'type'        => 'string',
                        'description' => 'execute (default): consolidate now. unfold: read back the raw '
                            . 'messages of an earlier fold.',
                        'enum'        => ['execute', 'unfold'],
                    ],
                    'content' => [
                        'type'        => 'string',
                        'description' => 'execute: optional focus hint — "task-state" to preserve active '
                            . 'constraints/decisions/IDs, "salience" to preserve affect and what was '
                            . 'left unresolved; empty follows the current context mode. '
                            . 'unfold: which fold, counting back — empty or "1" = latest, "2" = the one '
                            . 'before; add " | N" for page N of a long fold, e.g. "2 | 3".',
                    ],
                ],
                'required'   => [],
            ],
        ];
    }

    /**
     * Default execute — arm the one-shot compaction flag for the next cycle.
     * The optional content is the focus/profile hint.
     */
    public function execute(string $content, PluginExecutionContext $context): string
    {
        if (!$context->enabled) {
            return 'Error: Compact plugin is disabled.';
        }

        if (!$context->preset->hasCompaction()) {
            return 'Compaction is not configured for this preset (no compressor preset set). '
                . 'Ask the operator to assign one, or continue without compacting.';
        }

        $this->pluginMetadataService->set(
            $context->preset,
            self::PLUGIN_NAME,
            self::META_PENDING,
            true
        );

        $focus = trim($content);
        if ($focus !== '') {
            $this->pluginMetadataService->set(
                $context->preset,
                self::PLUGIN_NAME,
                self::META_FOCUS,
                $focus
            );
            return "Consolidation scheduled for the next cycle (focus: {$focus}).";
        }

        return 'Consolidation scheduled for the next cycle.';
    }

    /**
     * Read back the raw messages a fold replaced with its recap.
     *
     * The recap stores the id range it folded (metadata.compaction.from_id /
     * to_id); those messages stay in the database marked compacted. Content:
     * "" or "1" = latest fold, "2" = the one before, "2 | 3" = page 3 of it.
     */
    public function unfold(string $content, PluginExecutionContext $context): string
    {
        if (!$context->enabled) {
            return 'Error: Compact plugin is disabled.';
        }

        [$which, $page] = array_pad(array_map('trim', explode('|', $content, 2)), 2, '');
        $which = max(1, (int) ($which !== '' ? $which : 1));
        $page  = max(1, (int) ($page !== '' ? $page : 1));

        $recap = $this->messageModel->newQuery()
            ->forPreset($context->preset->getId())
            ->where('metadata->source', Message::SOURCE_COMPACTION)
            ->orderByDesc('id')
            ->skip($which - 1)
            ->first();

        $range = $recap?->metadata['compaction'] ?? null;
        if ($recap === null || !isset($range['from_id'], $range['to_id'])) {
            return $which === 1
                ? 'There is no fold to unfold yet.'
                : "There is no fold #{$which} — there are fewer folds than that.";
        }

        $messages = $this->messageModel->newQuery()
            ->forPreset($context->preset->getId())
            ->whereBetween('id', [(int) $range['from_id'], (int) $range['to_id']])
            ->where('role', '!=', 'system')
            ->orderBy('id')
            ->get(['id', 'role', 'content', 'created_at']);

        if ($messages->isEmpty()) {
            return "Fold #{$which} has no messages left to show.";
        }

        // Paginate by characters over whole messages.
        $pages   = [];
        $current = '';
        foreach ($messages as $m) {
            $text = trim((string) $m->content);
            if (mb_strlen($text) > self::UNFOLD_MESSAGE_CHARS) {
                $text = mb_substr($text, 0, self::UNFOLD_MESSAGE_CHARS) . ' …[clipped]';
            }
            $line = '[' . ($m->created_at?->format('Y-m-d H:i') ?? '?') . "] {$m->role}: {$text}";

            if ($current !== '' && mb_strlen($current) + mb_strlen($line) > self::UNFOLD_PAGE_CHARS) {
                $pages[] = $current;
                $current = '';
            }
            $current .= ($current === '' ? '' : "\n\n") . $line;
        }
        $pages[] = $current;

        $total = count($pages);
        if ($page > $total) {
            return "Fold #{$which} has {$total} page(s).";
        }

        $header = "Fold #{$which} — {$messages->count()} messages folded "
            . ($recap->created_at?->format('Y-m-d H:i') ?? '') . ", page {$page}/{$total}:";
        $footer = $page < $total ? "\n\nNext page: unfold \"{$which} | " . ($page + 1) . '"' : '';

        return $header . "\n\n" . $pages[$page - 1] . $footer;
    }

    // ── Config ────────────────────────────────────────────────────────────────

    public function getConfigFields(): array
    {
        return [
            'enabled' => [
                'type'        => 'checkbox',
                'label'       => 'Enable Compact Plugin',
                'description' => 'Allow the agent to consolidate its own context on demand. '
                    . 'Requires a compressor preset configured on the preset.',
                'required'    => false,
            ],
        ];
    }

    public function getDefaultConfig(): array
    {
        return [
            'enabled' => false,
        ];
    }

    // ── Boilerplate ───────────────────────────────────────────────────────────

    public function getCustomSuccessMessage(): ?string
    {
        return null;
    }

    public function getCustomErrorMessage(): ?string
    {
        return null;
    }

    public function canBeMerged(): bool
    {
        return false;
    }

    public function getMergeSeparator(): ?string
    {
        return null;
    }

    public function getSelfClosingTags(): array
    {
        // [compact][/compact] and [compact unfold][/compact] with no body are the common cases.
        return ['execute', 'unfold'];
    }
}
