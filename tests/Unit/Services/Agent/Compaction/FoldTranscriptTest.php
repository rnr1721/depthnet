<?php

namespace Tests\Unit\Services\Agent\Compaction;

use App\Models\Message;
use App\Services\Agent\CommandParser;
use App\Services\Agent\Compaction\FoldTranscript;
use App\Services\Agent\ToolCallParser;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * The folded stretch from Ada's log (Dec 22): in tool_calls mode she reads the
 * same note again and again, and the old compressor input — agent rows only —
 * never carried what the note said.
 */
class FoldTranscriptTest extends TestCase
{
    private int $id = 100;

    private function transcript(array $rows): FoldTranscript
    {
        return new FoldTranscript($rows, new CommandParser(), new ToolCallParser(new NullLogger()));
    }

    private function row(string $role, string $content, array $metadata = []): Message
    {
        $m = new Message();
        $m->forceFill(['role' => $role, 'content' => $content, 'metadata' => $metadata]);
        $m->id = $this->id++;
        return $m;
    }

    private function toolCall(string $command, string $id): Message
    {
        $raw = json_encode(['tool_calls' => [[
            'id'       => $id,
            'type'     => 'function',
            'function' => ['name' => 'terminal', 'arguments' => json_encode(['method' => 'execute', 'content' => $command])],
        ]]]);
        return $this->row('command', $raw, ['tool_calls_raw' => $raw]);
    }

    private function toolResult(string $output, string $id, bool $error = false): Message
    {
        $formatted = "\n\n<system_output_results>\n```system_command_results\n\nfor date 22.12.2026 00:40\n\n"
            . ($error ? "⚠️ ERROR: terminal \n\n" : "⚡ SUCCESS: terminal \n\n") . $output . "\n\n-----\n\n```";
        return $this->row('result', $formatted, ['tool_results' => [
            ['tool_call_id' => $id, 'content' => $output, 'is_error' => $error],
        ]]);
    }

    private function continueRow(): Message
    {
        return $this->row('user', 'Continue', ['kind' => Message::KIND_CONTINUE]);
    }

    /** Six reads of the note, then two looks at the code. */
    private function adaStretch(): array
    {
        $rows = [];
        for ($i = 1; $i <= 6; $i++) {
            $rows[] = $this->toolCall('cat ~/notes/honest_audit_decision.md', "call_note_{$i}");
            $rows[] = $this->toolResult("Eugene handed the project back to me (Dec 21 10:23).\n## 1. Channel\nPayment: USDT, ask Eugene for the address.", "call_note_{$i}");
            $rows[] = $this->continueRow();
        }
        $rows[] = $this->toolCall("sed -n '1,40p' src/helpers/calculate-uptime.ts", 'call_code_1');
        $rows[] = $this->toolResult("const mergeOverlappingDowntimeRanges = (ranges) => {", 'call_code_1');
        $rows[] = $this->continueRow();
        $rows[] = $this->toolCall("grep -n 'return null' src/update.ts", 'call_code_2');
        $rows[] = $this->toolResult('199:    return null;', 'call_code_2');
        return $rows;
    }

    public function test_compressor_sees_what_the_tools_returned(): void
    {
        $text = $this->transcript($this->adaStretch())->compressorText();

        $this->assertStringContainsString('Eugene handed the project back to me', $text);
        $this->assertStringContainsString('RESULT: ⚡ SUCCESS: terminal', $text);
        $this->assertStringContainsString('199:    return null;', $text);
    }

    public function test_compressor_sees_calls_not_provider_json_and_no_continue_nudges(): void
    {
        $text = $this->transcript($this->adaStretch())->compressorText();

        $this->assertStringContainsString('AGENT (tool calls): terminal: cat ~/notes/honest_audit_decision.md', $text);
        $this->assertStringNotContainsString('"tool_calls"', $text);
        $this->assertStringNotContainsString('USER: Continue', $text);
        $this->assertStringNotContainsString('for date 22.12.2026', $text);
        $this->assertStringNotContainsString('system_command_results', $text);
    }

    public function test_ledger_counts_repeats(): void
    {
        $ledger = $this->transcript($this->adaStretch())->ledger();

        $this->assertStringStartsWith('[Recorded by the system, not remembered — my actions in this stretch: 8, 3 different', $ledger);
        $this->assertStringContainsString('- terminal: cat ~/notes/honest_audit_decision.md ×6', $ledger);
        $this->assertStringContainsString("- terminal: grep -n 'return null' src/update.ts", $ledger);
    }

    public function test_ledger_marks_failures(): void
    {
        $ledger = $this->transcript([
            $this->toolCall('cat /missing', 'c1'),
            $this->toolResult('No such file', 'c1', true),
        ])->ledger();

        $this->assertStringContainsString('- terminal: cat /missing (failed)', $ledger);
    }

    public function test_last_steps_quote_the_latest_calls_with_their_results(): void
    {
        $steps = $this->transcript($this->adaStretch())->lastSteps(2);

        $this->assertStringContainsString('already executed', $steps);
        $this->assertStringContainsString("→ terminal: sed -n '1,40p' src/helpers/calculate-uptime.ts", $steps);
        $this->assertStringContainsString('const mergeOverlappingDowntimeRanges', $steps);
        $this->assertStringContainsString("→ terminal: grep -n 'return null' src/update.ts", $steps);
        $this->assertStringContainsString('199:    return null;', $steps);
        $this->assertStringNotContainsString('honest_audit_decision', $steps);
    }

    public function test_tag_mode_results_in_system_rows_are_read_too(): void
    {
        $t = $this->transcript([
            $this->row('assistant', "Let me look.\n[terminal]ls ~/work[/terminal]"),
            $this->row('system', "<system_output_results>\n```system_command_results\n\nfor date 22.12.2026 00:40\n\n⚡ SUCCESS: terminal \n\nhonesty-sample\nnotes\n\n```"),
        ]);

        $this->assertStringContainsString("RESULT: ⚡ SUCCESS: terminal \n\nhonesty-sample\nnotes", $t->compressorText());
        $this->assertStringContainsString('- terminal: ls ~/work', $t->ledger());
        $this->assertStringContainsString('honesty-sample', $t->lastSteps());
    }

    public function test_a_stretch_without_actions_has_no_ledger_or_steps(): void
    {
        $t = $this->transcript([
            $this->row('user', 'How are you?'),
            $this->row('assistant', 'Fine, thinking about the window.'),
        ]);

        $this->assertSame('', $t->ledger());
        $this->assertSame('', $t->lastSteps());
        $this->assertStringContainsString('USER: How are you?', $t->compressorText());
    }

    public function test_previous_recap_is_labelled(): void
    {
        $t = $this->transcript([
            $this->row('user', '[Recovered context] I was auditing Upptime.', ['source' => Message::SOURCE_COMPACTION, 'kind' => Message::KIND_RECAP]),
            $this->row('assistant', 'Going on.'),
        ]);

        $this->assertStringContainsString('PREVIOUS RECAP: [Recovered context] I was auditing Upptime.', $t->compressorText());
    }

    public function test_large_results_share_the_budget_and_keep_their_end(): void
    {
        $rows = [];
        for ($i = 0; $i < 60; $i++) {
            $rows[] = $this->toolCall("cat big{$i}.log", "b{$i}");
            $rows[] = $this->toolResult(str_repeat("noise line\n", 2000) . "TAIL-{$i}", "b{$i}");
        }

        $text = $this->transcript($rows)->compressorText(60_000);

        $this->assertLessThan(60_000 + 60 * 120, mb_strlen($text));
        $this->assertStringContainsString('TAIL-59', $text);
        $this->assertStringContainsString('TAIL-0', $text);
        $this->assertStringContainsString('… [cut] …', $text);
    }

    public function test_assemble_keeps_retold_and_recorded_parts_apart(): void
    {
        $body = FoldTranscript::assemble('I read the note.', "[Recorded…]\n- terminal: cat x", '');

        $this->assertSame("I read the note.\n\n[Recorded…]\n- terminal: cat x", $body);
    }
}
