<?php

namespace Tests\Unit\Services\Agent\Terminal;

use App\Contracts\Sandbox\SandboxManagerInterface;
use App\Services\Agent\Terminal\TerminalService;
use App\Services\Sandbox\DTO\ExecutionResult;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Drives a real tmux on the test machine. The sandbox is replaced by a local
 * bash with its own HOME (tmux.conf like the sandbox templates, plain prompt)
 * and its own tmux socket directory. Skipped where tmux is not installed.
 */
class TerminalServiceTmuxTest extends TestCase
{
    private string $home;
    private TerminalService $service;

    protected function setUp(): void
    {
        if (trim((string) shell_exec('command -v tmux')) === '') {
            $this->markTestSkipped('tmux is not installed');
        }

        $this->home = sys_get_temp_dir() . '/dn-tmux-' . bin2hex(random_bytes(4));
        mkdir($this->home . '/sock', 0700, true);
        file_put_contents($this->home . '/.tmux.conf', "set -g history-limit 10000\nset -g status off\n");
        file_put_contents($this->home . '/.bashrc', "PS1='sandbox-user@box:~\$ '\n");

        $home    = $this->home;
        $sandbox = $this->createMock(SandboxManagerInterface::class);
        $sandbox->method('executeCommand')->willReturnCallback(
            function (string $id, string $command) use ($home) {
                $env = 'HOME=' . escapeshellarg($home)
                    . ' TMUX_TMPDIR=' . escapeshellarg($home . '/sock')
                    . ' SHELL=/bin/bash TERM=xterm';
                $out = (string) shell_exec("env -u TMUX {$env} bash -c " . escapeshellarg($command) . ' 2>&1');
                return new ExecutionResult($out, '', 0, 0.0);
            }
        );

        $this->service = new TerminalService($sandbox, new NullLogger());
    }

    protected function tearDown(): void
    {
        if (isset($this->home)) {
            shell_exec('HOME=' . escapeshellarg($this->home) . ' TMUX_TMPDIR=' . escapeshellarg($this->home . '/sock')
                . ' tmux kill-server 2>/dev/null');
            shell_exec('rm -rf ' . escapeshellarg($this->home));
        }
    }

    private function run_(string $command, int $maxWaitMs = 8000, int $limit = 300): string
    {
        return (string) $this->service->sendCommand('sb', $command, 'u', 5, 300, 50, true, null, $maxWaitMs, $limit);
    }

    private function start(): void
    {
        $this->assertNull($this->service->ensureSession('sb', 'u', 5));
        usleep(500_000); // let bash print its first prompt
    }

    public function test_whole_output_of_a_long_file_not_just_the_last_screen(): void
    {
        $this->start();
        file_put_contents($this->home . '/note.md', implode("\n", array_map(fn ($i) => "line {$i}", range(1, 120))) . "\n");

        $out = $this->run_('cat ~/note.md');

        $this->assertStringContainsString('cat ~/note.md', $out);
        $this->assertStringContainsString("line 1\n", $out);
        $this->assertStringContainsString('line 60', $out);
        $this->assertStringContainsString('line 120', $out);
        $this->assertStringNotContainsString('omitted', $out);
    }

    public function test_previous_command_is_not_echoed_into_the_next_output(): void
    {
        $this->start();
        $this->run_('echo FIRST-OUTPUT');
        $out = $this->run_('echo SECOND-OUTPUT');

        $this->assertStringContainsString('SECOND-OUTPUT', $out);
        $this->assertStringNotContainsString('FIRST-OUTPUT', $out);
    }

    public function test_long_lines_are_not_broken_at_pane_width(): void
    {
        $this->start();
        $long = str_repeat('abcdefghij', 30); // 300 chars, wider than the pane

        $out = $this->run_("echo {$long}");

        $this->assertMatchesRegularExpression('/^' . $long . '$/m', $out);
    }

    public function test_exclamation_mark_is_passed_literally(): void
    {
        $this->start();
        file_put_contents($this->home . '/a.ts', "    if (!test) {\n");

        $out = $this->run_('grep -n "if (!test" ~/a.ts');

        $this->assertStringNotContainsString('event not found', $out);
        $this->assertStringContainsString('1:    if (!test) {', $out);
    }

    public function test_huge_output_keeps_head_and_tail_with_a_marker(): void
    {
        $this->start();
        $out = $this->run_('seq 1 1000', 8000, 100);

        $this->assertStringContainsString('lines omitted of', $out);
        $this->assertMatchesRegularExpression('/^1$/m', $out);
        $this->assertMatchesRegularExpression('/^1000$/m', $out);
        $this->assertDoesNotMatchRegularExpression('/^500$/m', $out);
        $this->assertLessThan(110, count(explode("\n", $out)));
    }

    public function test_slow_command_is_reported_as_still_running(): void
    {
        $this->start();
        $out = $this->run_('echo begin; sleep 4; echo done', 1000);

        $this->assertStringContainsString('begin', $out);
        $this->assertStringNotContainsString("\ndone", $out);
        $this->assertStringContainsString('still running', $out);
    }

    public function test_command_slower_than_old_five_second_cap_is_waited_for(): void
    {
        $this->start();
        $out = $this->run_('sleep 6; echo FINISHED', 10000);

        $this->assertStringContainsString('FINISHED', $out);
        $this->assertStringNotContainsString('still running', $out);
    }

    public function test_full_screen_program_falls_back_to_screen(): void
    {
        $this->start();
        $out = $this->run_('seq 1 300 | less');

        $this->assertStringContainsString('full-screen program', $out);
        $this->service->sendInput('sb', 'q', 'u', 5, 300, 50);
    }

    public function test_session_started_before_the_fix_is_upgraded(): void
    {
        // An old-style session: default 80x24, history expansion on.
        $env = 'HOME=' . escapeshellarg($this->home) . ' TMUX_TMPDIR=' . escapeshellarg($this->home . '/sock') . ' SHELL=/bin/bash';
        shell_exec("env -u TMUX {$env} tmux new-session -d -s agent");
        usleep(500_000);

        $out = $this->run_('grep -c "!x" /dev/null; echo ' . str_repeat('z', 150));

        $this->assertStringNotContainsString('event not found', $out);
        $this->assertMatchesRegularExpression('/^z{150}$/m', $out);
        $this->assertSame('200', trim((string) shell_exec("{$env} tmux display -p -t agent '#{window_width}'")));
    }

    public function test_screen_reaches_scrollback_and_joins_lines(): void
    {
        $this->start();
        $this->run_('seq 1 80');

        $screen = (string) $this->service->captureScreen('sb', 'u', 5, 100);

        $this->assertMatchesRegularExpression('/^1$/m', $screen);
        $this->assertMatchesRegularExpression('/^80$/m', $screen);
    }
}
