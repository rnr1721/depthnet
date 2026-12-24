<?php

namespace App\Services\Agent\Terminal;

use App\Contracts\Agent\Terminal\TerminalServiceInterface;
use App\Contracts\Sandbox\SandboxManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * TerminalService — manages a persistent tmux session inside a sandbox container.
 *
 * All Docker interaction goes through SandboxManagerInterface::executeCommand(),
 * the same path used by SandboxPlugin — no direct shell_exec or proc_open here.
 *
 * Key sending modes (sendKeys):
 *   - Plain text:   wrapped in single quotes + Enter appended automatically
 *   - Special keys: passed as-is to tmux (C-c, Up, F10, Enter, etc.)
 *   - Mixed:        "text | Key1 Key2" — text part quoted, keys appended bare
 *
 * Scrollback buffer is set to 10 000 lines via .tmux.conf in the Dockerfile.
 *
 * Command output (sendCommand) is not a screen snapshot: the service records
 * the absolute row of the cursor before the command (history_size + cursor_y),
 * waits until a prompt appears on a later row, and captures exactly that range
 * from the scrollback with joined lines (-J). So the agent gets the whole
 * output of its command — no tail of the screen, no echo of older commands,
 * no lines broken at the pane width. Long output is cut in the middle with an
 * explicit marker; a command still running after max wait is reported as such.
 *
 * Sessions are prepared once (tmux user option @dn_ready): a wide window and
 * bash history expansion off, so "!" in commands is passed through literally.
 * This also upgrades sessions that were started before this logic existed.
 */
class TerminalService implements TerminalServiceInterface
{
    /** Name of the tmux session inside the container */
    private const TMUX_SESSION = 'agent';

    private const SPECIAL_KEYS = [
        'Up', 'Down', 'Left', 'Right',
        'Home', 'End', 'NPage', 'PPage',
        'Enter', 'Space', 'Tab', 'BSpace',
        'Escape', 'Esc',
    ];

    private const CTRL_META_PATTERN = '/^(C-[a-z\[\]\\\\^_]|M-[a-zA-Z]|\^[A-Z]|F([1-9]|1[0-9]|20))$/i';

    private const DEFAULT_PROMPT_PATTERN = '/(?:^|\n)[^\n]*[$#>]\s*$/';

    /** Pane size for agent sessions — wide, so output is rarely wrapped */
    private const PANE_WIDTH  = 200;
    private const PANE_HEIGHT = 50;

    /** Poll interval while waiting for a command to finish */
    private const POLL_MS = 250;

    /** Hard cap on characters returned for one command */
    private const OUTPUT_CHAR_LIMIT = 30000;

    private const SHELLS = ['bash', 'sh', 'dash', 'zsh'];

    public function __construct(
        protected SandboxManagerInterface $sandboxManager,
        protected LoggerInterface         $logger,
    ) {
    }

    // ── TerminalServiceInterface ──────────────────────────────────────────────

    /** @inheritDoc */
    public function ensureSession(string $sandboxId, string $user, int $timeout): ?string
    {
        $which = $this->exec($sandboxId, 'which tmux 2>/dev/null || echo missing', $user, $timeout);

        if (str_contains(trim($which ?? ''), 'missing')) {
            return 'Error: tmux is not installed in the sandbox. '
                . 'Add "RUN apt-get install -y tmux" to the sandbox Dockerfile.';
        }

        $this->exec(
            $sandboxId,
            'tmux new-session -d -s ' . self::TMUX_SESSION
                . ' -x ' . self::PANE_WIDTH . ' -y ' . self::PANE_HEIGHT . ' 2>/dev/null || true',
            $user,
            $timeout
        );

        if (!$this->sessionExists($sandboxId, $user, $timeout)) {
            return 'Error: Could not start tmux session inside sandbox.';
        }

        $this->logger->info('TerminalService: session ensured', [
            'sandbox_id' => $sandboxId,
            'session'    => self::TMUX_SESSION,
        ]);

        return null;
    }

    /** @inheritDoc */
    public function sendCommand(
        string $sandboxId,
        string $command,
        string $user,
        int    $timeout,
        int    $delayMs,
        int    $captureLines,
        bool   $waitForPrompt = true,
        ?string $promptPattern = null,
        int    $maxWaitMs = 15000,
        int    $outputLimit = 300
    ): ?string {
        $before = $this->prepareAndLocate($sandboxId, $user, $timeout, $promptPattern);

        $sendError = $this->sendKeys($sandboxId, $command, $user, $timeout, true);
        if ($sendError) {
            return null;
        }

        // Unknown position or a full-screen program in front: old behaviour,
        // a snapshot of the screen.
        if ($before === null || $before['alternate'] || !$waitForPrompt) {
            if ($waitForPrompt && $before !== null && !$before['alternate']) {
                $this->waitForPrompt($sandboxId, $user, $timeout, $delayMs, $promptPattern);
            } else {
                usleep($delayMs * 1000);
            }
            return $this->captureScreen($sandboxId, $user, $timeout, $captureLines);
        }

        $pattern  = $promptPattern ?? self::DEFAULT_PROMPT_PATTERN;
        $startAbs = $before['history'] + $before['cursor'];
        $maxWaitMs = max($maxWaitMs, $delayMs);
        $startedAt = microtime(true);
        $finished = false;
        $now      = null;

        while (true) {
            usleep(self::POLL_MS * 1000);

            $now = $this->locate($sandboxId, $user, $timeout);
            if ($now === null) {
                break;
            }
            if ($now['alternate']) {
                // The command opened a full-screen program (less, vim, top…)
                usleep(300 * 1000);
                return $this->captureScreen($sandboxId, $user, $timeout, $captureLines)
                    . "\n[full-screen program is open — read it with screen, leave with q / Escape :q! / C-c]";
            }

            $curAbs = $now['history'] + $now['cursor'];
            if ($curAbs > $startAbs && preg_match($pattern, rtrim($now['line']))) {
                // Give a trailing write a moment, then confirm the cursor stayed.
                usleep(150 * 1000);
                $again = $this->locate($sandboxId, $user, $timeout);
                if ($again !== null && $again['history'] + $again['cursor'] === $curAbs) {
                    $now      = $again;
                    $finished = true;
                    break;
                }
            }

            // Wall clock: each poll also costs a docker exec, not just the sleep
            if ((microtime(true) - $startedAt) * 1000 >= $maxWaitMs) {
                break;
            }
        }

        if ($now === null) {
            return $this->captureScreen($sandboxId, $user, $timeout, $captureLines);
        }

        $output = $this->captureRange($sandboxId, $user, $timeout, $startAbs, $now);
        if ($output === null) {
            return $this->captureScreen($sandboxId, $user, $timeout, $captureLines);
        }

        $output = $this->limitOutput($output, max(20, $outputLimit));

        if (!$finished) {
            $seconds = round(microtime(true) - $startedAt, 1);
            $output .= "\n[still running after {$seconds}s — the command has not finished yet. "
                . 'Look again later with screen (output keeps coming), or send C-c to stop it]';
        }

        return $output;
    }

    /** @inheritDoc */
    public function sendInput(
        string $sandboxId,
        string $input,
        string $user,
        int    $timeout,
        int    $delayMs,
        int    $captureLines
    ): ?string {
        $sendError = $this->sendKeys($sandboxId, $input, $user, $timeout, true);
        if ($sendError) {
            return null;
        }

        usleep($delayMs * 1000);

        return $this->captureScreen($sandboxId, $user, $timeout, $captureLines);
    }

    /** @inheritDoc */
    public function captureScreen(
        string $sandboxId,
        string $user,
        int    $timeout,
        int    $lines
    ): ?string {
        // Always reach into scrollback: the visible pane may be shorter than
        // the requested lines. -J joins lines wrapped at the pane width.
        $lines = max(1, $lines);
        $cmd   = 'tmux capture-pane -t ' . self::TMUX_SESSION . " -p -J -S -{$lines} 2>/dev/null";

        $output = $this->exec($sandboxId, $cmd, $user, $timeout);

        if ($output === null) {
            return null;
        }

        $trimmed = rtrim($output);

        if (empty($trimmed)) {
            return '(terminal screen is empty)';
        }

        $allLines = explode("\n", $trimmed);
        if (count($allLines) > $lines) {
            $allLines = array_slice($allLines, -$lines);
        }

        return implode("\n", $allLines);
    }

    /** @inheritDoc */
    public function sessionExists(string $sandboxId, string $user, int $timeout): bool
    {
        $result = $this->exec(
            $sandboxId,
            'tmux has-session -t ' . self::TMUX_SESSION . ' 2>/dev/null && echo ok || echo missing',
            $user,
            $timeout
        );

        return trim($result ?? '') === 'ok';
    }

    /** @inheritDoc */
    public function killSession(string $sandboxId, string $user, int $timeout): void
    {
        $this->exec(
            $sandboxId,
            'tmux kill-session -t ' . self::TMUX_SESSION . ' 2>/dev/null || true',
            $user,
            $timeout
        );

        $this->logger->info('TerminalService: session killed', [
            'sandbox_id' => $sandboxId,
        ]);
    }

    // ── Private helpers ───────────────────────────────────────────────────────

    /**
     * Build and send a tmux send-keys command.
     *
     * Supported formats:
     *   1. Pure special keys:  "C-c", "Up Down", "F10"
     *      → tmux send-keys -t agent C-c
     *   2. Mixed: "text | Enter", "q | Enter"
     *      → tmux send-keys -t agent -l 'text' Enter
     *   3. Plain text with Enter: "ls -la", "yes"
     *      → tmux send-keys -t agent -l 'ls -la' Enter
     *   4. Plain text without Enter (appendEnter=false):
     *      → tmux send-keys -t agent -l 'text'
     *
     * Returns null on success, error string on failure.
     */
    private function sendKeys(
        string $sandboxId,
        string $input,
        string $user,
        int    $timeout,
        bool $appendEnter = false
    ): ?string {
        $input = rtrim($input, "\r\n");
        $parts = $this->buildSendKeysParts($input, $appendEnter);
        $session = self::TMUX_SESSION;

        // Separating: literal text and control keys
        $literal = [];
        $controls = [];
        $isLiteral = false;

        foreach ($parts as $part) {
            if ($part === '-l') {
                $isLiteral = true;
                continue;
            }
            if ($isLiteral) {
                $literal[] = $part;
                $isLiteral = false;
            } else {
                $controls[] = $part;
            }
        }

        // 1. Sending literal text
        if (!empty($literal)) {
            $cmd = "tmux send-keys -t {$session} -l " . implode(' ', $literal);
            $result = $this->exec($sandboxId, $cmd, $user, $timeout);
            if ($result === null) {
                return 'Error: Failed to send literal text to terminal.';
            }
            usleep(50 * 1000); // 50ms — даём tmux обработать literal
        }

        // 2. Sending literal text
        if (!empty($controls)) {
            $cmd = "tmux send-keys -t {$session} " . implode(' ', $controls);
            $result = $this->exec($sandboxId, $cmd, $user, $timeout);
            if ($result === null) {
                return 'Error: Failed to send keys to terminal.';
            }
            usleep(50 * 1000); // 50ms — allow the shell to process keypresses
        }

        return null;
    }

    /**
     * Build tmux send-keys arguments.
     * Uses -l (literal) for text to avoid shell escaping edge cases.
     *
     * @return string[]
     */
    private function buildSendKeysParts(string $input, bool $appendEnter = false): array
    {
        if ($input === '') {
            return ['Enter'];
        }

        if (preg_match('/\s\|\s/', $input)) {
            $pipePos  = strrpos($input, '|');
            $textPart = trim(substr($input, 0, $pipePos));
            $keysPart = trim(substr($input, $pipePos + 1));

            $keyTokens = preg_split('/\s+/', $keysPart);
            $allKeys = !empty($keyTokens) && array_reduce(
                $keyTokens,
                fn (bool $carry, string $t) => $carry && $this->isSpecialKey($t),
                true
            );

            if ($allKeys) {
                $parts = [];
                if ($textPart !== '') {
                    // -l — literal mode: не требует shell escaping
                    $parts[] = '-l';
                    $parts[] = $this->quoteText($textPart);
                }
                foreach ($keyTokens as $key) {
                    $parts[] = $key;
                }
                return $parts;
            }
        }

        $tokens = preg_split('/\s+/', $input);
        $allSpecial = !empty($tokens) && array_reduce(
            $tokens,
            fn (bool $carry, string $t) => $carry && $this->isSpecialKey($t),
            true
        );

        if ($allSpecial) {
            return $tokens;
        }

        // Plain text — literal mode
        $parts = ['-l', $this->quoteText($input)];

        if ($appendEnter) {
            $parts[] = 'Enter';
        }

        return $parts;
    }

    /**
     * Wrap text in single quotes, escaping any internal single quotes.
     */
    private function quoteText(string $text): string
    {
        return "'" . str_replace("'", "'\\''", $text) . "'";
    }

    /**
     * Check if a token is a recognised tmux special key name.
     */
    private function isSpecialKey(string $token): bool
    {
        return in_array($token, self::SPECIAL_KEYS, true)
            || (bool) preg_match(self::CTRL_META_PATTERN, $token);
    }

    /**
     * Execute a command inside the sandbox via SandboxManagerInterface.
     * Returns stdout+stderr as string, or null on exception.
     */
    private function exec(string $sandboxId, string $command, string $user, int $timeout): ?string
    {
        try {
            $result = $this->sandboxManager->executeCommand(
                $sandboxId,
                $command,
                $user,
                $timeout
            );

            return $result->output ?? '';

        } catch (\Throwable $e) {
            $this->logger->warning('TerminalService::exec failed', [
                'sandbox_id' => $sandboxId,
                'command'    => substr($command, 0, 100),
                'error'      => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Wait for the shell prompt to appear on the terminal screen.
     * This is a heuristic that checks the last 2 lines of the screen for a prompt pattern.
     * It polls every 200ms until it sees a prompt or reaches maxWaitMs.
     * If the prompt is detected before delayMs, it waits the remaining time to ensure a consistent delay.
     *
     * @param  string   $sandboxId
     * @param  string   $user
     * @param  int      $timeout
     * @param  int      $delayMs     Total milliseconds to wait (including time until prompt appears)
     */
    private function waitForPrompt(
        string $sandboxId,
        string $user,
        int    $timeout,
        int    $delayMs,
        ?string $promptPattern = null
    ): void {
        $pattern = $promptPattern ?? self::DEFAULT_PROMPT_PATTERN;
        $maxWaitMs = max($delayMs, 5000);
        $pollIntervalMs = 200;
        $elapsed = 0;

        while ($elapsed < $maxWaitMs) {
            usleep($pollIntervalMs * 1000);
            $elapsed += $pollIntervalMs;

            $screen = $this->captureScreenLow($sandboxId, $user, $timeout, 2);

            if ($screen !== null && preg_match($pattern, rtrim($screen, "\r\n"))) {
                usleep(200 * 1000);
                return;
            }
        }

        usleep(max(0, $delayMs * 1000 - $elapsed * 1000));
    }

    /**
     * Capture screen without the extra logging and trimming of captureScreen().
     * Used internally for waitForPrompt to check the last 2 lines of the screen.
     *
     * @param  string   $sandboxId
     * @param  string   $user
     * @param  int      $timeout
     * @param  int      $lines       Lines to capture
     * @return string|null           Screen content, or null if session does not exist
     */
    private function captureScreenLow(
        string $sandboxId,
        string $user,
        int    $timeout,
        int    $lines
    ): ?string {
        $cmd = 'tmux capture-pane -t ' . self::TMUX_SESSION . ' -p 2>/dev/null';
        $output = $this->exec($sandboxId, $cmd, $user, $timeout);

        if ($output === null || $output === '') {
            return null;
        }

        $allLines = explode("\n", rtrim($output));
        $lastLines = array_slice($allLines, -$lines);

        return implode("\n", $lastLines);
    }

    /**
     * One-time session preparation plus the current cursor position.
     *
     * On the first call for a session (no @dn_ready user option): widen the
     * window and, if a shell is in front, turn off bash history expansion so
     * "!" inside commands reaches the program unchanged.
     *
     * @return array{history:int,cursor:int,alternate:bool,limit:int,command:string,line:string}|null
     */
    private function prepareAndLocate(
        string  $sandboxId,
        string  $user,
        int     $timeout,
        ?string $promptPattern
    ): ?array {
        $session = self::TMUX_SESSION;
        $out = $this->exec(
            $sandboxId,
            "tmux show-options -v -t {$session} @dn_ready 2>/dev/null | grep -q 1 && echo READY || {"
                . " tmux resize-window -t {$session} -x " . self::PANE_WIDTH . ' -y ' . self::PANE_HEIGHT . ' 2>/dev/null;'
                . " tmux set-option -t {$session} @dn_ready 1 2>/dev/null; echo NEW; }",
            $user,
            $timeout
        );

        if ($out !== null && str_contains($out, 'NEW')) {
            $pos = $this->locate($sandboxId, $user, $timeout);
            if ($pos !== null && !$pos['alternate'] && in_array($pos['command'], self::SHELLS, true)) {
                // Leading space keeps it out of history (HISTCONTROL=ignorespace).
                $this->sendKeys($sandboxId, ' set +H 2>/dev/null', $user, $timeout, true);
                $this->waitForPrompt($sandboxId, $user, $timeout, 300, $promptPattern);
            }
        }

        $pos = $this->locate($sandboxId, $user, $timeout);

        // At the history limit old lines are dropped as new ones arrive, so an
        // absolute row is not stable — fall back to screen snapshots.
        if ($pos !== null && $pos['limit'] > 0 && $pos['history'] >= $pos['limit'] - self::PANE_HEIGHT) {
            $this->exec($sandboxId, "tmux clear-history -t {$session} 2>/dev/null", $user, $timeout);
            $pos = $this->locate($sandboxId, $user, $timeout);
        }

        return $pos;
    }

    /**
     * Read cursor position, alternate-screen flag and the cursor line in one exec.
     *
     * @return array{history:int,cursor:int,alternate:bool,limit:int,command:string,line:string}|null
     */
    private function locate(string $sandboxId, string $user, int $timeout): ?array
    {
        $session = self::TMUX_SESSION;
        $out = $this->exec(
            $sandboxId,
            "tmux display-message -p -t {$session} '#{history_size} #{cursor_y} #{alternate_on} #{history_limit} #{pane_current_command}' 2>/dev/null"
                . " && tmux capture-pane -p -t {$session} 2>/dev/null",
            $user,
            $timeout
        );

        if ($out === null || $out === '') {
            return null;
        }

        $rows   = explode("\n", $out);
        $header = array_shift($rows);
        if (!preg_match('/^(\d+) (\d+) (\d) (\d+) ?(\S*)/', trim($header), $m)) {
            return null;
        }

        $cursor = (int) $m[2];

        return [
            'history'   => (int) $m[1],
            'cursor'    => $cursor,
            'alternate' => $m[3] === '1',
            'limit'     => (int) $m[4],
            'command'   => $m[5],
            'line'      => $rows[$cursor] ?? '',
        ];
    }

    /**
     * Capture the rows from an absolute start row down to the cursor row.
     * Start is converted to a pane-relative row (negative = scrollback).
     */
    private function captureRange(string $sandboxId, string $user, int $timeout, int $startAbs, array $now): ?string
    {
        $start = $startAbs - $now['history'];
        $end   = $now['cursor'];
        if ($start > $end) {
            return null; // screen was cleared or position lost
        }

        $out = $this->exec(
            $sandboxId,
            'tmux capture-pane -p -J -t ' . self::TMUX_SESSION . " -S {$start} -E {$end} 2>/dev/null",
            $user,
            $timeout
        );

        if ($out === null) {
            return null;
        }

        $out = rtrim($out);

        return $out === '' ? '(no output)' : $out;
    }

    /**
     * Keep the head and the tail of long output, cut the middle with a marker.
     */
    private function limitOutput(string $output, int $maxLines): string
    {
        $lines = explode("\n", $output);
        $total = count($lines);

        if ($total > $maxLines) {
            $head = (int) floor($maxLines * 0.4);
            $tail = $maxLines - $head;
            $cut  = $total - $head - $tail;
            $lines = array_merge(
                array_slice($lines, 0, $head),
                ["… [{$cut} lines omitted of {$total} — narrow it: | grep, sed -n 'A,Bp', | tail, or > file and read in parts] …"],
                array_slice($lines, -$tail)
            );
            $output = implode("\n", $lines);
        }

        if (mb_strlen($output) > self::OUTPUT_CHAR_LIMIT) {
            $half   = intdiv(self::OUTPUT_CHAR_LIMIT, 2);
            $output = mb_substr($output, 0, $half)
                . "\n… [output too long, middle omitted] …\n"
                . mb_substr($output, -$half);
        }

        return $output;
    }
}
