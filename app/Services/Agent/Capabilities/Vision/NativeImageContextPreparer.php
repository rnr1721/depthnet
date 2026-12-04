<?php

namespace App\Services\Agent\Capabilities\Vision;

use App\Contracts\Agent\Capabilities\NativeVisionProviderInterface;
use App\Contracts\Agent\Capabilities\VisionServiceInterface;
use App\Models\AiPreset;
use App\Models\Message;
use App\Services\Agent\Capabilities\Vision\Drivers\NativeVisionProvider;
use Psr\Log\LoggerInterface;

/**
 * Last step of context assembly for native vision: decides, per cycle, which
 * images the model actually sees.
 *
 * Runs in Agent::buildContext() AFTER the context builder, so RAG query
 * formulation and inner voices (which run inside the builder) only ever saw
 * the text markers — they may use text-only models, and an image per voice
 * would multiply the cost. The pre-pass and the speaking pass get the result.
 *
 * Two kinds of rows carry metadata['images']:
 *   - user turns  — images sent in chat; shown in that same turn;
 *   - agent rows  — images returned by tools (MCP, browser) in that cycle;
 *                   shown with the NEXT user turn (see deliverToolImages()).
 * Both count toward visible_turns, newest first, with the same aging:
 *
 * Per row that carries metadata['images'] (newest first):
 *
 *   visible (the newest visibleTurns() such turns, native driver active)
 *     → files are read and put into metadata[RESOLVED_KEY] as base64 blocks;
 *       engines render them as image parts. A missing file degrades to a
 *       "no longer available" trace in the text.
 *
 *   aged (everything older, or ALL of them when the driver is not native —
 *         the current model may not accept images at all)
 *     → the marker in the text becomes a trace: name + note + description.
 *       With aged_images = describe, a missing description is generated once
 *       by the vision service (the preset's own model under the native driver)
 *       and cached on the message, at most MAX_DESCRIBE_PER_CYCLE per cycle.
 *
 * Nothing here is persisted except cached descriptions. base64 lives only in
 * the returned array. Any failure leaves that entry as plain text: an image is
 * never worth a failed cycle.
 */
class NativeImageContextPreparer
{
    /**
     * Upper bound on describe calls in one cycle. Switching a preset with a long
     * image history to "describe" must not turn the next cycle into twenty
     * back-to-back generations; the rest are described on later cycles.
     */
    private const MAX_DESCRIBE_PER_CYCLE = 3;

    public function __construct(
        protected VisionServiceInterface $vision,
        protected VisionImageStore $store,
        protected Message $messageModel,
        protected LoggerInterface $logger,
    ) {
    }

    public function prepare(array $context, AiPreset $preset): array
    {
        $context    = array_values($context);
        $withImages = [];
        foreach ($context as $i => $entry) {
            if (!empty(VisionImageStore::refsFromMetadata($entry['metadata'] ?? null))) {
                $withImages[] = $i;
            }
        }

        if (empty($withImages)) {
            return $context; // the common case: no images, no lookups
        }

        // Tool images sit on agent rows; the model reads tool results with the
        // next user turn, so that is where they go. Guarantee there is one.
        if (($context[array_key_last($context)]['role'] ?? null) !== 'user'
            && ($context[array_key_last($context)]['role'] ?? null) !== null) {
            $context[] = ['role' => 'user', 'content' => '', 'from_user_id' => null, 'metadata' => []];
        }

        $native       = $this->safeNativeProvider($preset);
        $visibleCount = $native ? $native->visibleTurns() : 0;
        $describeAged = $native !== null
            && $native->agedImagesMode() === NativeVisionProviderInterface::AGED_DESCRIBE;

        $visible        = array_slice(array_reverse($withImages), 0, $visibleCount);
        $describeBudget = self::MAX_DESCRIBE_PER_CYCLE;

        foreach ($withImages as $i) {
            try {
                if (($context[$i]['role'] ?? null) !== 'user') {
                    $this->deliverToolImages($context, $i, $preset, in_array($i, $visible, true), $describeAged, $describeBudget);
                    continue;
                }

                $refs    = VisionImageStore::refsFromMetadata($context[$i]['metadata'] ?? null);
                $content = (string) ($context[$i]['content'] ?? '');

                if (in_array($i, $visible, true)) {
                    [$blocks, $missing] = $this->load($preset, $refs);

                    if (!empty($blocks)) {
                        // Merge: tool images of the previous cycle may already be here.
                        $existing = $context[$i]['metadata'][NativeVisionProvider::RESOLVED_KEY] ?? [];
                        $context[$i]['metadata'][NativeVisionProvider::RESOLVED_KEY] = array_merge(
                            is_array($existing) ? $existing : [],
                            $blocks
                        );
                    }
                    if (!empty($missing)) {
                        $content = ImageTrace::withTraces($content, $missing, ImageTrace::NOTE_UNAVAILABLE);
                    }
                } else {
                    if ($describeAged && $describeBudget > 0) {
                        $refs = $this->ensureDescriptions($preset, $context[$i], $refs, $describeBudget);
                    }
                    $content = ImageTrace::withTraces($content, $refs);
                }

                $context[$i]['content'] = $content;

            } catch (\Throwable $e) {
                $this->logger->warning('NativeImageContextPreparer: entry left as text — ' . $e->getMessage(), [
                    'preset_id' => $preset->getId(),
                ]);
            }
        }

        return $context;
    }

    /**
     * Images that tools returned in the cycle of agent row $i.
     *
     * Assistant turns cannot carry images (neither Anthropic nor OpenAI-style
     * APIs allow it), and in tag mode the results themselves live in the system
     * prompt. So the images — or, once aged, their traces — are attached to the
     * NEXT user turn: in tag mode that is where the model reads the results, in
     * tool_calls mode it comes right after the tool turns. The agent row itself
     * stays untouched (in tool_calls mode its content is the raw call JSON that
     * engines compare against tool_calls_raw).
     */
    private function deliverToolImages(
        array &$context,
        int $i,
        AiPreset $preset,
        bool $visible,
        bool $describeAged,
        int &$describeBudget,
    ): void {
        $target = null;
        for ($j = $i + 1, $n = count($context); $j < $n; $j++) {
            if (($context[$j]['role'] ?? null) === 'user') {
                $target = $j;
                break;
            }
        }
        if ($target === null) {
            return; // prepare() guarantees a trailing user turn; defensive only
        }

        $refs  = VisionImageStore::refsFromMetadata($context[$i]['metadata'] ?? null);
        $names = implode(', ', array_map(fn ($r) => (string) ($r['name'] ?? 'image'), $refs));
        $lines = [];

        if ($visible) {
            [$blocks, $missing] = $this->load($preset, $refs);

            if (!empty($blocks)) {
                $existing = $context[$target]['metadata'][NativeVisionProvider::RESOLVED_KEY] ?? [];
                $context[$target]['metadata'][NativeVisionProvider::RESOLVED_KEY] = array_merge(
                    is_array($existing) ? $existing : [],
                    $blocks
                );
                $lines[] = "[Images returned by your tools in the previous step are attached: {$names}]";
            }
            foreach ($missing as $ref) {
                $lines[] = ImageTrace::trace($ref, ImageTrace::NOTE_UNAVAILABLE);
            }
        } else {
            if ($describeAged && $describeBudget > 0) {
                $refs = $this->ensureDescriptions($preset, $context[$i], $refs, $describeBudget);
            }
            $lines[] = '[Images your tools returned earlier, no longer attached:]';
            foreach ($refs as $ref) {
                $lines[] = ImageTrace::trace($ref);
            }
        }

        if ($lines !== []) {
            $content = (string) ($context[$target]['content'] ?? '');
            $context[$target]['content'] = implode("\n", $lines) . ($content !== '' ? "\n\n" . $content : '');
        }
    }

    /**
     * @return array{0: array<int, array{base64: string, mime: string}>, 1: array<int, array>}
     *         [image blocks, refs whose file is gone]
     */
    private function load(AiPreset $preset, array $refs): array
    {
        $blocks  = [];
        $missing = [];

        foreach ($refs as $ref) {
            $image = $this->store->read($preset->getId(), $ref);

            if ($image === null) {
                $missing[] = $ref;
                continue;
            }

            $blocks[] = ['base64' => $image->getBase64(), 'mime' => $image->getMimeType()];
        }

        return [$blocks, $missing];
    }

    /**
     * Fill in missing descriptions (within budget) and cache them on the
     * message row. A failed attempt is remembered too (description_failed), so
     * a model that can't describe isn't asked again every cycle.
     */
    private function ensureDescriptions(AiPreset $preset, array $entry, array $refs, int &$budget): array
    {
        $changed = false;

        foreach ($refs as $k => $ref) {
            if ($budget <= 0) {
                break;
            }
            if (trim((string) ($ref['description'] ?? '')) !== '' || !empty($ref['description_failed'])) {
                continue;
            }

            $image = $this->store->read($preset->getId(), $ref);
            if ($image === null) {
                continue;
            }

            $budget--;
            $result = $this->vision->describeResult($image, null, $preset);

            if ($result->success && trim((string) $result->text) !== '') {
                $refs[$k]['description'] = trim((string) $result->text);
            } else {
                $refs[$k]['description_failed'] = true;
            }
            $changed = true;
        }

        if ($changed) {
            $this->persist($entry, $refs);
        }

        return $refs;
    }

    /**
     * Write updated refs back to the message (matched by file name, so a
     * concurrent change to other metadata keys is not clobbered).
     */
    private function persist(array $entry, array $refs): void
    {
        $id = $entry['message_id'] ?? null;
        if (!$id) {
            return; // ephemeral entry (no row) — the description just isn't cached
        }

        $message = $this->messageModel->newQuery()->find($id);
        if (!$message) {
            return;
        }

        $byFile = [];
        foreach ($refs as $ref) {
            $byFile[$ref['file']] = $ref;
        }

        $meta   = $message->metadata ?? [];
        $stored = $meta[VisionImageStore::META_KEY] ?? [];

        foreach ($stored as $k => $ref) {
            $file = is_array($ref) ? ($ref['file'] ?? null) : null;
            if ($file !== null && isset($byFile[$file])) {
                $stored[$k] = array_merge($ref, array_intersect_key(
                    $byFile[$file],
                    ['description' => true, 'description_failed' => true]
                ));
            }
        }

        $meta[VisionImageStore::META_KEY] = $stored;
        $message->metadata = $meta;
        $message->save();
    }

    private function safeNativeProvider(AiPreset $preset): ?NativeVisionProviderInterface
    {
        try {
            return $this->vision->nativeProvider($preset);
        } catch (\Throwable $e) {
            $this->logger->warning('NativeImageContextPreparer: could not resolve vision driver — ' . $e->getMessage());
            return null;
        }
    }
}
