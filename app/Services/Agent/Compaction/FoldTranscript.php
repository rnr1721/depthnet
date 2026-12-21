<?php

namespace App\Services\Agent\Compaction;

use App\Contracts\Agent\CommandParserInterface;
use App\Contracts\Agent\ToolCallParserInterface;
use App\Models\Message;
use App\Services\Agent\Capabilities\Vision\ImageTrace;
use App\Services\Agent\Capabilities\Vision\VisionImageStore;
use App\Services\Agent\Plugins\DTO\ParsedCommand;
use Illuminate\Support\Collection;

/**
 * FoldTranscript — the mechanical side of a fold: everything that can be known
 * about the folded stretch WITHOUT asking a model.
 *
 *   compressorText() — what the compressor reads. Tool calls are rendered as
 *                      "plugin.method: content" instead of raw JSON, and each
 *                      call is followed by its RESULT. Results used to be left
 *                      out entirely (they live in role=result rows in tool_calls
 *                      mode and in role=system rows in tag mode, and neither role
 *                      was passed on), so the compressor saw an agent calling
 *                      "cat note.md" again and again and never what the note
 *                      said — and wrote, honestly, that the note was never read.
 *   ledger()         — a list of the actions in the stretch, grouped, with a
 *                      repeat count. Facts about actions do not go through a
 *                      retelling: a recap cannot claim a file was never read
 *                      when the ledger next to it says "read ×6".
 *   lastSteps()      — the last few calls with their results, verbatim, for
 *                      work mode: where the agent's hands were when the fold
 *                      came. Quoted inside the recap rather than left as live
 *                      rows, so nothing can split an assistant/tool pair or
 *                      put the recap after newer rows.
 *
 * Pure: takes rows that are already loaded, touches no DB and no model.
 */
class FoldTranscript
{
    /** Total characters the compressor input aims to stay under */
    public const COMPRESSOR_BUDGET = 100_000;

    /** Cap for a single non-result row in the compressor input */
    private const ROW_CAP = 2000;

    /** Bounds for a single result in the compressor input (budget shared) */
    private const RESULT_MIN = 600;
    private const RESULT_MAX = 4000;

    /** Ledger shape */
    private const LEDGER_MAX_LINES = 30;
    private const LEDGER_TEXT      = 110;

    /** Verbatim last steps */
    private const STEP_COMMAND_CAP = 400;
    private const STEP_RESULT_CAP  = 2500;

    private const AGENT_ROLES  = ['command', 'assistant', 'thinking'];
    private const RESULT_ROLES = ['result', 'system'];

    /** @var array<int, array{row: Message, commands: ParsedCommand[], errors: array<string,bool>, result: ?string}> */
    private array $steps = [];

    /** @var Message[] rows in order (results included) */
    private array $rows;

    public function __construct(
        Collection|array                  $rows,
        protected CommandParserInterface  $commandParser,
        protected ToolCallParserInterface $toolCallParser,
    ) {
        $this->rows = array_values($rows instanceof Collection ? $rows->all() : $rows);
        $this->pairSteps();
    }

    // ── Compressor input ───────────────────────────────────────────────────

    public function compressorText(int $budget = self::COMPRESSOR_BUDGET): string
    {
        $resultCount = 0;
        $fixedChars  = 0;
        foreach ($this->rows as $row) {
            if ($this->isResultRow($row)) {
                $resultCount++;
            } elseif (!$this->isNoise($row)) {
                $fixedChars += min(self::ROW_CAP, mb_strlen((string) $row->content));
            }
        }

        $perResult = $resultCount > 0
            ? max(self::RESULT_MIN, min(self::RESULT_MAX, intdiv(max(0, $budget - $fixedChars), $resultCount)))
            : self::RESULT_MAX;

        $lines = [];
        foreach ($this->rows as $row) {
            if ($this->isNoise($row)) {
                continue;
            }

            if ($this->isResultRow($row)) {
                $text = self::cleanResult((string) $row->content);
                if ($text !== '') {
                    $lines[] = 'RESULT: ' . self::headTail($text, $perResult);
                }
                continue;
            }

            if ($row->role === 'user') {
                $label = $row->isRecap() ? 'PREVIOUS RECAP' : 'USER';
                $lines[] = $label . ': ' . self::headTail($this->withImages($row), self::ROW_CAP);
                continue;
            }

            if (in_array($row->role, self::AGENT_ROLES, true)) {
                $lines[] = $this->renderAgentRow($row);
            }
        }

        return implode("\n", array_filter($lines, fn ($l) => trim($l) !== ''));
    }

    // ── Ledger ─────────────────────────────────────────────────────────────

    public function ledger(): string
    {
        $groups = [];
        $total  = 0;

        foreach ($this->steps as $step) {
            foreach ($step['commands'] as $cmd) {
                $total++;
                $text = self::oneLine($cmd->content, self::LEDGER_TEXT);
                $key  = $cmd->plugin . '|' . $cmd->method . '|' . $text;

                if (!isset($groups[$key])) {
                    $groups[$key] = ['label' => $this->label($cmd), 'text' => $text, 'count' => 0, 'errors' => 0];
                }
                $groups[$key]['count']++;
                if ($cmd->toolCallId !== null && ($step['errors'][$cmd->toolCallId] ?? false)) {
                    $groups[$key]['errors']++;
                }
            }
        }

        if ($total === 0) {
            return '';
        }

        $lines = [];
        foreach (array_slice($groups, 0, self::LEDGER_MAX_LINES) as $g) {
            $line = '- ' . $g['label'] . ($g['text'] !== '' ? ': ' . $g['text'] : '');
            if ($g['count'] > 1) {
                $line .= ' ×' . $g['count'];
            }
            if ($g['errors'] > 0) {
                $line .= $g['errors'] === $g['count'] ? ' (failed)' : " ({$g['errors']} failed)";
            }
            $lines[] = $line;
        }

        $more = count($groups) - self::LEDGER_MAX_LINES;
        if ($more > 0) {
            $lines[] = "- … and {$more} more different action(s)";
        }

        $distinct = count($groups);
        $repeated = $total - $distinct;
        $header   = "[Recorded by the system, not remembered — my actions in this stretch: {$total}"
            . ($repeated > 0 ? ", {$distinct} different; ×N = the same action repeated N times" : '')
            . ']';

        return $header . "\n" . implode("\n", $lines);
    }

    // ── Last steps ─────────────────────────────────────────────────────────

    public function lastSteps(int $count = 2): string
    {
        $withCommands = array_values(array_filter($this->steps, fn ($s) => $s['commands'] !== []));
        $taken        = array_slice($withCommands, -max(1, $count));

        if ($taken === []) {
            return '';
        }

        $blocks = [];
        foreach ($taken as $step) {
            $calls = array_map(
                fn (ParsedCommand $c) => '→ ' . $this->label($c)
                    . ($c->content !== '' ? ': ' . self::headTail(trim($c->content), self::STEP_COMMAND_CAP) : ''),
                $step['commands']
            );
            $block = implode("\n", $calls);

            $result = $step['result'] !== null ? self::cleanResult($step['result']) : '';
            $block .= "\n" . ($result !== '' ? self::headTail($result, self::STEP_RESULT_CAP) : '(no result recorded)');

            $blocks[] = $block;
        }

        return '[My last ' . count($blocks) . ' step(s) before the fold, verbatim — already executed, '
            . 'the results are below; continue from here rather than repeating them]'
            . "\n" . implode("\n\n", $blocks);
    }

    // ── Assembly ───────────────────────────────────────────────────────────

    /**
     * The recap body as the agent will read it: the retold part first, then
     * the recorded parts, each block labelled with what kind of memory it is.
     */
    public static function assemble(string $recap, string $ledger = '', string $lastSteps = ''): string
    {
        $parts = array_filter([trim($recap), trim($ledger), trim($lastSteps)], fn ($p) => $p !== '');

        return implode("\n\n", $parts);
    }

    // ── Internals ──────────────────────────────────────────────────────────

    /** Pair every agent row with the result row that follows it. */
    private function pairSteps(): void
    {
        $count = count($this->rows);

        for ($i = 0; $i < $count; $i++) {
            $row = $this->rows[$i];
            if (!in_array($row->role, self::AGENT_ROLES, true)) {
                continue;
            }

            $result = null;
            $errors = [];
            $next   = $this->rows[$i + 1] ?? null;
            if ($next !== null && $this->isResultRow($next)) {
                $result = (string) $next->content;
                foreach ((array) ($next->metadata['tool_results'] ?? []) as $tr) {
                    if (isset($tr['tool_call_id'])) {
                        $errors[(string) $tr['tool_call_id']] = (bool) ($tr['is_error'] ?? false);
                    }
                }
            }

            $this->steps[] = [
                'row'      => $row,
                'commands' => $this->parseCommands($row),
                'errors'   => $errors,
                'result'   => $result,
            ];
        }
    }

    /** @return ParsedCommand[] */
    private function parseCommands(Message $row): array
    {
        try {
            $raw = $row->metadata['tool_calls_raw'] ?? null;
            if (is_string($raw) && $raw !== '') {
                return $this->toolCallParser->parse($raw);
            }

            return $this->commandParser->parse((string) $row->content);
        } catch (\Throwable) {
            return [];
        }
    }

    private function renderAgentRow(Message $row): string
    {
        $prefix = $row->role === 'thinking' ? 'THINKING' : 'AGENT';
        $raw    = $row->metadata['tool_calls_raw'] ?? null;

        // tool_calls: the content is provider JSON — show the calls instead.
        if (is_string($raw) && $raw !== '') {
            $calls = $this->stepFor($row)['commands'] ?? [];
            if ($calls !== []) {
                $rendered = array_map(
                    fn (ParsedCommand $c) => $this->label($c) . ($c->content !== '' ? ': ' . self::oneLine($c->content, 500) : ''),
                    $calls
                );
                return $prefix . ' (tool calls): ' . implode(' ; ', $rendered);
            }
        }

        return $prefix . ': ' . self::headTail($this->withImages($row), self::ROW_CAP);
    }

    private function stepFor(Message $row): ?array
    {
        foreach ($this->steps as $step) {
            if ($step['row'] === $row) {
                return $step;
            }
        }
        return null;
    }

    private function withImages(Message $row): string
    {
        return ImageTrace::withTraces((string) $row->content, VisionImageStore::refsFromMetadata($row->metadata));
    }

    private function label(ParsedCommand $c): string
    {
        return $c->method === '' || $c->method === 'execute' ? $c->plugin : "{$c->plugin} {$c->method}";
    }

    private function isResultRow(Message $row): bool
    {
        return in_array($row->role, self::RESULT_ROLES, true);
    }

    /** Rows that carry nothing for a recap: our own "Continue" nudges. */
    private function isNoise(Message $row): bool
    {
        return $row->role === 'user' && ($row->metadata['kind'] ?? null) === Message::KIND_CONTINUE;
    }

    /** Strip the result envelope (fences, date line, wrapper tags), keep the outputs. */
    public static function cleanResult(string $text): string
    {
        $text = preg_replace('#</?system_output_results>#', '', $text);
        $text = preg_replace('/^```\w*\s*$/m', '', $text);
        $text = preg_replace('/^🤖 Command Results:\s*$/mu', '', $text);
        $text = preg_replace('/^for date \d{2}\.\d{2}\.\d{4} \d{2}:\d{2}\s*$/m', '', $text);
        $text = preg_replace('/^-{3,}\s*$/m', '', $text);
        $text = preg_replace("/\n{3,}/", "\n\n", $text);

        return trim($text);
    }

    /** Keep the start and the end; the end of tool output is often what matters. */
    public static function headTail(string $text, int $cap): string
    {
        if (mb_strlen($text) <= $cap) {
            return $text;
        }

        $marker = "\n… [cut] …\n";
        $room   = max(0, $cap - mb_strlen($marker));
        $head   = (int) floor($room * 0.4);
        $tail   = $room - $head;

        return mb_substr($text, 0, $head) . $marker . mb_substr($text, -$tail);
    }

    private static function oneLine(string $text, int $cap): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', $text));

        return mb_strlen($text) > $cap ? rtrim(mb_substr($text, 0, $cap - 1)) . '…' : $text;
    }
}
