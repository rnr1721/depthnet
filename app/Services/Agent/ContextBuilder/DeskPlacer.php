<?php

namespace App\Services\Agent\ContextBuilder;

use App\Contracts\Agent\ShortcodeManagerServiceInterface;
use App\Models\AiPreset;
use App\Models\Message;
use Psr\Log\LoggerInterface;

/**
 * The desk: what the agent has before its eyes right now — memo, RAG, clock,
 * sensors — as opposed to who it is, which stays in the system prompt.
 *
 * The operator writes it next to the prompt (preset_prompts.desk), with the same
 * placeholders. It goes to the END of the request, just before the last turn:
 *
 *   system prompt → skills → history → DESK → last turn
 *
 * Providers cache a request as a prefix, up to the first byte that differs from
 * the previous one. Data that changes every cycle, put into the system prompt,
 * makes the whole history a cache miss; put here, it costs only itself.
 *
 * The last turn stays last, so the model answers it and not the data.
 *
 * Called right before a request is sent, not by the context builders: [[reasoning]]
 * does not exist yet when they run, and RAG queries, voices and compaction must
 * not see the desk. Never stored; rebuilt every cycle.
 */
class DeskPlacer
{
    private const OPEN  = '[DESK: my current state and data for this cycle, placed here by the system. Not a message from anyone.]';
    private const CLOSE = '[/DESK]';

    public function __construct(
        protected ShortcodeManagerServiceInterface $shortcodes,
        protected LoggerInterface $logger,
    ) {
    }

    /**
     * @param  array $context the assembled context, last turn included
     * @return array{context: array, desk: ?string} desk is the text that was
     *         placed ('' = nothing to show), null when it could not be rendered —
     *         the request then falls back to the system prompt
     */
    public function place(array $context, AiPreset $preset): array
    {
        $template = trim($preset->getDesk());

        if ($template === '') {
            return ['context' => $context, 'desk' => ''];
        }

        try {
            $text = trim($this->shortcodes->processShortcodes($template, $preset->getId()));
        } catch (\Throwable $e) {
            $this->logger->error('DeskPlacer: could not render the desk', [
                'preset_id' => $preset->getId(),
                'error'     => $e->getMessage(),
            ]);

            return ['context' => $context, 'desk' => null];
        }

        // The focused goal changes with every progress note and shows how long ago
        // the last one was: at the head of the history it would reset the cache.
        [$context, $goals] = $this->takeGoals($context);

        $body = implode("\n\n", array_filter([...$goals, $text], fn ($part) => $part !== ''));

        if ($body === '') {
            return ['context' => $context, 'desk' => ''];
        }

        $desk = self::OPEN . "\n" . $body . "\n" . self::CLOSE;

        return ['context' => $this->insert($context, $desk), 'desk' => $desk];
    }

    /** @return array{0: array, 1: string[]} */
    private function takeGoals(array $context): array
    {
        $goals = [];
        $rest  = [];

        foreach ($context as $entry) {
            if (($entry['metadata']['source'] ?? null) === Message::SOURCE_GOAL) {
                $goals[] = trim((string) ($entry['content'] ?? ''));
            } else {
                $rest[] = $entry;
            }
        }

        return [$rest, $goals];
    }

    private function insert(array $context, string $desk): array
    {
        $message = [
            'role'         => 'user',
            'content'      => $desk,
            'from_user_id' => null,
            'metadata'     => ['source' => Message::SOURCE_DESK],
        ];

        $last = $context === [] ? null : $context[array_key_last($context)];

        // Only before a plain turn: a tool call and its results must stay together.
        $position = ($last['role'] ?? null) === 'user' ? count($context) - 1 : count($context);
        array_splice($context, $position, 0, [$message]);

        return $context;
    }
}
