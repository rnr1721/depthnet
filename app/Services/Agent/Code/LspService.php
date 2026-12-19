<?php

namespace App\Services\Agent\Code;

use App\Contracts\Agent\Code\LspServiceInterface;
use App\Contracts\Sandbox\SandboxManagerInterface;
use App\Services\Agent\Code\DTO\LspDiagnostic;
use App\Services\Agent\Code\DTO\LspLocation;
use App\Services\Agent\Code\DTO\LspStartResult;
use App\Services\Agent\Code\DTO\LspStatus;
use Psr\Log\LoggerInterface;

/**
 * LspService manages the lifecycle and interactions with a Language Server Protocol (LSP) runner inside a sandbox.
 * It provides methods to start/stop the LSP server, check its status, and perform code intelligence operations like
 * finding references, definitions, hover info, symbols, and diagnostics.
 *
 * The service relies on a command-line LSP runner in the sandbox: `lsp-runner` on PATH (templates put it in
 * /usr/local/bin), or ~/.local/bin/lsp-runner under the home the sandbox backend reports.
 * This runner is expected to handle commands for starting/stopping the server and processing LSP requests via stdin.
 */
class LspService implements LspServiceInterface
{
    private const RUNNER_RELATIVE = '.local/bin/lsp-runner';

    public function __construct(
        protected SandboxManagerInterface $sandboxManager,
        protected LoggerInterface $logger,
    ) {
    }

    /**
     * @inheritDoc
     */
    public function start(string $sandboxId, string $user, int $timeout, ?string $workingDir = null): LspStartResult
    {
        $workingDir ??= $this->home($sandboxId);

        $check = trim($this->exec($sandboxId, "test -x " . $this->runner($sandboxId) . " && echo ok || echo missing", $user, 3));
        if ($check !== 'ok') {
            return new LspStartResult(false, 'LSP runner not found in sandbox (neither lsp-runner on PATH nor ~/.local/bin/lsp-runner). Rebuild the sandbox image and reset the sandbox.');
        }

        $output = trim($this->exec(
            $sandboxId,
            "cd " . escapeshellarg($workingDir) . " && " . $this->runner($sandboxId)
                . " start --root " . escapeshellarg($workingDir) . " 2>&1",
            $user,
            10
        ));

        if (str_starts_with($output, 'ERROR:')) {
            return new LspStartResult(false, $output);
        }

        $language = trim($this->exec($sandboxId, $this->runner($sandboxId) . " language 2>/dev/null || echo unknown", $user, 3));
        $pidOutput = trim($this->exec($sandboxId, $this->runner($sandboxId) . " status 2>/dev/null", $user, 3));

        $pid = 0;
        if (preg_match('/PID:\s*(\d+)/', $pidOutput, $m)) {
            $pid = (int) $m[1];
        }

        return new LspStartResult(true, $output, $language, $pid);
    }

    /**
     * @inheritDoc
     */
    public function stop(string $sandboxId, string $user, int $timeout): bool
    {
        $this->exec($sandboxId, $this->runner($sandboxId) . " stop 2>/dev/null || true", $user, 3);
        return true;
    }

    /**
     * @inheritDoc
     */
    public function status(string $sandboxId, string $user, int $timeout): LspStatus
    {
        $output = trim($this->exec($sandboxId, "test -S /tmp/lsp.sock && echo running || echo stopped", $user, 3));

        if ($output !== 'running') {
            return new LspStatus(false);
        }

        $language = trim($this->exec($sandboxId, "cat /tmp/lsp-language 2>/dev/null || echo unknown", $user, 3));

        return new LspStatus(true, $language);
    }

    /**
     * @inheritDoc
     */
    public function runningRoot(string $sandboxId, string $user, int $timeout): ?string
    {
        $out = trim($this->exec($sandboxId, $this->runner($sandboxId) . ' status 2>/dev/null', $user, $timeout));

        if (!str_starts_with($out, 'running')) {
            return null;
        }

        return preg_match('/root:\s*([^)]+)\)/', $out, $m) && trim($m[1]) !== 'unknown' ? trim($m[1]) : '';
    }

    /**
     * @inheritDoc
     */
    public function isRunning(string $sandboxId, string $user, int $timeout): bool
    {
        $output = trim($this->exec($sandboxId, "test -S /tmp/lsp.sock && echo running || echo stopped", $user, 3));
        return $output === 'running';
    }

    // ── Code Intelligence (position-based via symbol lookup) ──────────

    /**
     * Find line/col of a named symbol in a file.
     *
     * documentSymbol gives where the declaration starts, which for most servers
     * (pyright among them) is the `def`/`class` keyword, not the name, and a
     * position request on a keyword answers nothing. So the column is moved
     * onto the name itself. A symbol the file only uses (an import, a call)
     * isn't among its documentSymbols at all; then its first whole-word
     * occurrence in the file is used, which is enough to ask the server for
     * the definition, references or hover.
     *
     * @return array{line:int,character:int}|null
     */
    private function findSymbolPosition(string $sandboxId, string $file, string $symbol, string $user, int $timeout): ?array
    {
        foreach ($this->symbols($sandboxId, $file, $user, $timeout) as $loc) {
            if ($loc->context !== $symbol) {
                continue;
            }

            $path = $loc->file !== '' ? $loc->file : $file;
            $text = $this->lineText($sandboxId, $path, $loc->line, $user, $timeout);
            $col  = $text !== null ? self::wordColumn($text, $symbol, $loc->col) : null;

            return ['line' => $loc->line, 'character' => $col ?? $loc->col];
        }

        $hit = $this->exec(
            $sandboxId,
            'grep -n -m1 -w -F -- ' . escapeshellarg($symbol) . ' ' . escapeshellarg($file) . ' 2>/dev/null',
            $user,
            $timeout
        );

        if (preg_match('/^(\d+):(.*)$/s', $hit, $m)) {
            $col = self::wordColumn($m[2], $symbol, 1);
            if ($col !== null) {
                return ['line' => (int) $m[1], 'character' => $col];
            }
        }

        return null;
    }

    /**
     * One line of a file, indentation intact (exec() trims the output, so the
     * line is prefixed with a marker first).
     */
    private function lineText(string $sandboxId, string $file, int $line, string $user, int $timeout): ?string
    {
        if ($line < 1) {
            return null;
        }

        $out = $this->exec(
            $sandboxId,
            "sed -n '{$line}p' " . escapeshellarg($file) . " 2>/dev/null | sed 's/^/|/'",
            $user,
            $timeout
        );

        return str_starts_with($out, '|') ? substr($out, 1) : null;
    }

    /**
     * 1-based column of $word as a whole identifier in $text, at or after
     * $fromCol (1-based). Counted in characters, not bytes.
     */
    public static function wordColumn(string $text, string $word, int $fromCol = 1): ?int
    {
        if ($word === '') {
            return null;
        }

        $offset  = strlen(mb_substr($text, 0, max(0, $fromCol - 1)));
        $pattern = '/(?<![\p{L}\p{N}_$])' . preg_quote($word, '/') . '(?![\p{L}\p{N}_])/u';

        if (!preg_match($pattern, $text, $m, PREG_OFFSET_CAPTURE, $offset)) {
            return null;
        }

        return mb_strlen(substr($text, 0, $m[0][1])) + 1;
    }

    /**
     * @inheritDoc
     */
    public function references(string $sandboxId, string $file, string $symbol, string $user, int $timeout): array
    {
        $pos = $this->findSymbolPosition($sandboxId, $file, $symbol, $user, $timeout);
        if ($pos === null) {
            return [];
        }

        $result = $this->lspRequest($sandboxId, 'references', $file, $pos, $user, $timeout);
        return $this->parseLocations($result);
    }

    /**
     * @inheritDoc
     */
    public function definition(string $sandboxId, string $file, string $symbol, string $user, int $timeout): ?LspLocation
    {
        $pos = $this->findSymbolPosition($sandboxId, $file, $symbol, $user, $timeout);
        if ($pos === null) {
            return null;
        }

        $result = $this->lspRequest($sandboxId, 'definition', $file, $pos, $user, $timeout);
        $locations = $this->parseLocations($result);
        return $locations[0] ?? null;
    }

    /**
     * @inheritDoc
     */
    public function hover(string $sandboxId, string $file, string $symbol, string $user, int $timeout): string
    {
        $pos = $this->findSymbolPosition($sandboxId, $file, $symbol, $user, $timeout);
        if ($pos === null) {
            return '';
        }

        $result = $this->lspRequest($sandboxId, 'hover', $file, $pos, $user, $timeout);
        return $result['hover'] ?? $result['result'] ?? '';
    }

    /**
     * @inheritDoc
     */
    public function symbols(string $sandboxId, string $path, string $user, int $timeout): array
    {
        $result = $this->lspRequest($sandboxId, 'symbols', $path, [], $user, $timeout);
        return $this->parseLocations($result);
    }

    /**
     * @inheritDoc
     */
    public function diagnostics(string $sandboxId, string $path, string $user, int $timeout): array
    {
        $result = $this->lspRequest($sandboxId, 'diagnostics', $path, [], $user, $timeout);

        if (empty($result['results'])) {
            return [];
        }

        return array_map(
            fn ($d) => new LspDiagnostic(
                $d['file'] ?? '',
                $d['line'] ?? 0,
                $d['message'] ?? '',
                $d['severity'] ?? 'error',
            ),
            $result['results']
        );
    }

    // ── Private ──────────────────────────────────────────────

    /**
     * Sends a request to the LSP runner in the sandbox and returns the decoded JSON response.
     * Returns null if the response is empty or not valid JSON.
     *
     * @param string $sandboxId
     * @param string $method
     * @param string $file
     * @param array $extra
     * @param string $user
     * @param integer $timeout
     * @return array|null
     */
    private function lspRequest(string $sandboxId, string $method, string $file, array $extra, string $user, int $timeout): ?array
    {
        $request = array_merge([
            'method' => $method,
            'file' => $file,
            'line' => 1,
            'character' => 1,
        ], $extra);

        $json = json_encode($request, JSON_UNESCAPED_SLASHES);

        $output = trim($this->exec(
            $sandboxId,
            "echo " . escapeshellarg($json) . " | " . $this->runner($sandboxId) . " request 2>/dev/null",
            $user,
            $timeout
        ));

        if (empty($output)) {
            return null;
        }

        $result = json_decode($output, true);
        return is_array($result) ? $result : ['result' => $output];
    }

    /**
     * Parses the LSP location results into an array of LspLocation objects.
     *
     * @param array|null $result
     * @return LspLocation[]
     */
    private function parseLocations(?array $result): array
    {
        if (empty($result['results'])) {
            return [];
        }

        return array_map(
            fn ($loc) => new LspLocation(
                $loc['file'] ?? '',
                $loc['line'] ?? 0,
                $loc['col'] ?? 0,
                $loc['context'] ?? '',
                (int) ($loc['kind'] ?? 0),
                (int) ($loc['container_kind'] ?? 0),
            ),
            $result['results']
        );
    }

    private function home(string $sandboxId): string
    {
        try {
            return rtrim($this->sandboxManager->getHomeDirectory($sandboxId), '/') ?: '/home/sandbox-user';
        } catch (\Throwable) {
            return '/home/sandbox-user';
        }
    }

    /** @var array<string, string> resolved runner per sandbox */
    private array $runners = [];

    /**
     * lsp-runner on PATH (templates install it system-wide, outside the home
     * that the sandbox bind mount hides), else the legacy ~/.local/bin copy.
     */
    private function runner(string $sandboxId): string
    {
        if (!isset($this->runners[$sandboxId])) {
            $legacy = $this->home($sandboxId) . '/' . self::RUNNER_RELATIVE;
            $found  = trim($this->exec($sandboxId, 'command -v lsp-runner 2>/dev/null', 'sandbox-user', 3));

            $this->runners[$sandboxId] = $found !== '' && str_starts_with($found, '/') ? $found : $legacy;
        }

        return escapeshellarg($this->runners[$sandboxId]);
    }

    /**
     * Executes a command in the sandbox and returns trimmed output.
     * Logs errors and returns empty string on failure.
     *
     * @param string $sandboxId
     * @param string $cmd
     * @param string $user
     * @param integer $timeout
     * @return string
     */
    private function exec(string $sandboxId, string $cmd, string $user, int $timeout): string
    {
        try {
            $result = $this->sandboxManager->executeCommand($sandboxId, $cmd, $user, $timeout);
            return trim($result->output ?: '');
        } catch (\Throwable $e) {
            $this->logger->error('LspService::exec error', [
                'sandbox_id' => $sandboxId,
                'command' => substr($cmd, 0, 200),
                'error' => $e->getMessage(),
            ]);
            return '';
        }
    }
}
