<?php

namespace App\Services\Agent\Code;

use App\Contracts\Agent\Code\CodeServiceInterface;
use App\Contracts\Sandbox\SandboxManagerInterface;
use App\Services\Agent\Code\DTO\EditResult;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Sandbox filesystem operations.
 *
 * I/O rules:
 *   - Files are READ as base64 and decoded in PHP, so content is byte-exact
 *     (the old `cat` + trim() dropped the trailing newline on every edit).
 *   - Files are WRITTEN by staging base64 in chunks into a temp file, then
 *     decoding it in place. One shell argument is limited to 128 KiB
 *     (MAX_ARG_STRLEN), so a single `echo <base64>` failed for files > ~96 KiB.
 *   - The target is overwritten with `cat tmp > path`, which keeps its mode
 *     (executable scripts stay executable).
 *   - Success of patch / diff is decided by exit codes, not by grepping the
 *     output for "error".
 */
class CodeService implements CodeServiceInterface
{
    private const TIMEOUT = 15;

    /** Base64 characters per shell command — well under MAX_ARG_STRLEN. */
    private const CHUNK = 60000;

    private const MAX_EDIT_BYTES = 1048576; // 1 MiB

    public function __construct(
        protected SandboxManagerInterface $sandboxManager,
        protected LoggerInterface $logger,
    ) {
    }

    // -------------------------------------------------------------------------
    // Navigation & reading
    // -------------------------------------------------------------------------

    public function pathType(string $sandboxId, string $user, string $path): string
    {
        $cmd = sprintf(
            '[ -f %1$s ] && echo FILE || ([ -d %1$s ] && echo DIR || echo NO)',
            escapeshellarg($path)
        );

        return $this->text($this->run($sandboxId, $user, $cmd));
    }

    public function tree(string $sandboxId, string $user, string $path, int $depth): string
    {
        $cmd = sprintf(
            'find %s -maxdepth %d | sort | sed "s|[^/]*/|  |g"',
            escapeshellarg($path),
            $depth
        );

        return $this->text($this->run($sandboxId, $user, $cmd));
    }

    public function info(string $sandboxId, string $user, string $path): string
    {
        $cmd = sprintf(
            'stat %1$s 2>&1 && echo "---" && (file %1$s 2>/dev/null || true) && echo "---" && (wc -l %1$s 2>/dev/null || true)',
            escapeshellarg($path)
        );

        return $this->text($this->run($sandboxId, $user, $cmd));
    }

    public function readFile(string $sandboxId, string $user, string $path): ?string
    {
        // GNU base64 has -w0; fall back to stripping newlines for busybox.
        $cmd = sprintf(
            'base64 -w0 -- %1$s 2>/dev/null || base64 -- %1$s | tr -d "\n"',
            escapeshellarg($path)
        );

        $r = $this->run($sandboxId, $user, $cmd);
        if ($r['exit'] !== 0) {
            return null;
        }

        $decoded = base64_decode(trim($r['out']), true);

        return $decoded === false ? null : $decoded;
    }

    public function readHead(string $sandboxId, string $user, string $path, int $maxLines): array
    {
        $text  = $this->text($this->run($sandboxId, $user, sprintf('head -n %d -- %s 2>&1', $maxLines, escapeshellarg($path))));
        $count = $this->run($sandboxId, $user, sprintf('wc -l < %s 2>/dev/null', escapeshellarg($path)));

        return ['text' => $text, 'total' => (int) trim($count['out'])];
    }

    public function readLines(string $sandboxId, string $user, string $path, int $from, int $to): string
    {
        $cmd = sprintf('sed -n "%d,%dp" %s 2>&1', $from, $to, escapeshellarg($path));

        return $this->text($this->run($sandboxId, $user, $cmd));
    }

    public function readAround(string $sandboxId, string $user, string $path, string $symbol, int $contextLines): string
    {
        // grep -F --: a symbol is a literal name, not a regex, and must not be
        // read as an option if it starts with "-". The not-found message is
        // escaped too, so quotes or $(...) in the symbol cannot break out.
        $cmd = sprintf(
            'line=$(grep -n -F -- %1$s %2$s 2>/dev/null | head -1 | cut -d: -f1); '
            . 'if [ -n "$line" ]; then '
            . 'from=$((line > %3$d ? line - %3$d : 1)); '
            . 'to=$((line + %3$d)); '
            . 'echo "Context around line $line:"; '
            . 'sed -n "${from},${to}p" %2$s; '
            . 'else echo %4$s; fi',
            escapeshellarg($symbol),
            escapeshellarg($path),
            $contextLines,
            escapeshellarg("Symbol not found: {$symbol}")
        );

        return $this->text($this->run($sandboxId, $user, $cmd));
    }

    public function search(string $sandboxId, string $user, string $query, string $path, int $limit = 50): string
    {
        $cmd = sprintf(
            'tmp=$(mktemp) && '
            // "--" so a query starting with "-" is searched for, not read as an option
            . 'grep -rn --binary-files=without-match -- %s %s 2>/dev/null | tee "$tmp" | head -%d; '
            . 'echo "---"; echo "Total matches: $(wc -l < "$tmp")"; '
            . 'rm -f "$tmp"',
            escapeshellarg($query),
            escapeshellarg($path),
            $limit
        );

        return $this->text($this->run($sandboxId, $user, $cmd));
    }

    // -------------------------------------------------------------------------
    // Writing
    // -------------------------------------------------------------------------

    public function writeFile(string $sandboxId, string $user, string $path, string $content): EditResult
    {
        $type = $this->pathType($sandboxId, $user, $path);
        if ($type === 'DIR') {
            return EditResult::error("{$path} is a directory, not a file.");
        }

        try {
            $this->mustRun($sandboxId, $user, sprintf('mkdir -p -- %s', escapeshellarg(dirname($path))));
            $staged = $this->stage($sandboxId, $user, $content);
            $this->commit($sandboxId, $user, $staged, $path);
        } catch (RuntimeException $e) {
            return EditResult::error("writing {$path}: {$e->getMessage()}");
        }

        return $type === 'NO'
            ? EditResult::created("Written: {$path}")
            : EditResult::updated("Written: {$path}");
    }

    public function replaceInFile(
        string $sandboxId,
        string $user,
        string $path,
        ?string $search,
        string $replace,
        ?int $limit = null,
        bool $create = false,
    ): EditResult {
        if ($search === '') {
            $search = null;
        }

        $type = $this->pathType($sandboxId, $user, $path);

        if ($type === 'DIR') {
            return EditResult::error("{$path} is a directory, not a file.");
        }

        if ($type === 'NO') {
            if ($create) {
                return $this->writeFile($sandboxId, $user, $path, $replace);
            }

            return EditResult::error(implode("\n", [
                "file not found: {$path}",
                "To create a new file use the 'write' method with path and content,",
                "or use 'edit' method with 'create:true' parameter.",
            ]));
        }

        if ($type !== 'FILE') {
            return EditResult::error("cannot inspect {$path}: {$type}");
        }

        $size = (int) trim($this->run($sandboxId, $user, sprintf('stat -c%%s -- %s 2>/dev/null || echo 0', escapeshellarg($path)))['out']);
        if ($size > self::MAX_EDIT_BYTES) {
            return EditResult::error("file too large ({$size} bytes). Edit it from the terminal instead (sed, a script).");
        }

        $current = $this->readFile($sandboxId, $user, $path);
        if ($current === null) {
            return EditResult::error("cannot read {$path}");
        }

        if ($search === null) {
            $updated = $replace;
        } else {
            $count = substr_count($current, $search);

            if ($count === 0) {
                return EditResult::error(implode("\n", [
                    "search string not found in {$path}",
                    "To create or overwrite the file use the 'write' method,",
                    "or use 'edit' with 'create:true' and no search field.",
                ]));
            }

            if ($limit === null && $count > 1) {
                return EditResult::ambiguous("{$count} matches found. Add 'limit: 1' or be more specific.");
            }

            if ($limit !== null && $limit > 0) {
                $updated = $this->replaceFirst($current, $search, $replace, $limit);
            } else {
                $updated = str_replace($search, $replace, $current);
            }
        }

        if ($current === $updated) {
            return EditResult::noChange();
        }

        try {
            $staged = $this->stage($sandboxId, $user, $updated);
            $diff   = $this->diffAgainst($sandboxId, $user, $path, $staged);
            $this->commit($sandboxId, $user, $staged, $path);
        } catch (RuntimeException $e) {
            return EditResult::error("writing {$path}: {$e->getMessage()}");
        }

        return EditResult::updated("Updated {$path}.", $diff);
    }

    public function applyPatch(string $sandboxId, string $user, string $diff): EditResult
    {
        $diff = trim(str_replace("\r\n", "\n", $diff)) . "\n";
        if (trim($diff) === '') {
            return EditResult::error('patch content is empty.');
        }

        try {
            $tmp = $this->stage($sandboxId, $user, $diff);
        } catch (RuntimeException $e) {
            return EditResult::error("staging patch: {$e->getMessage()}");
        }

        $q = escapeshellarg($tmp);

        $dry = $this->run($sandboxId, $user, "patch --dry-run -p1 < {$q} 2>&1");
        if ($dry['exit'] !== 0) {
            $this->run($sandboxId, $user, "rm -f {$q}");

            return EditResult::error("Patch failed (dry-run):\n" . trim($dry['out'] . "\n" . $dry['err']));
        }

        $apply = $this->run(
            $sandboxId,
            $user,
            // target files from "+++ b/path<TAB>timestamp"
            "files=\$(grep '^+++ ' {$q} | sed -e 's/^+++ b\\///' -e 's/\\t.*\$//'); "
            . 'for f in $files; do cp -- "$f" "$f.before" 2>/dev/null || true; done; '
            . "patch -p1 < {$q} 2>&1; rc=\$?; "
            . 'echo "--- Diff ---"; '
            . 'for f in $files; do diff -u -- "$f.before" "$f" 2>/dev/null; rm -f -- "$f.before"; done; '
            . "rm -f {$q}; exit \$rc"
        );

        $output = trim($apply['out']);

        return $apply['exit'] === 0
            ? EditResult::updated('Patch applied.', $output)
            : EditResult::error("Patch failed:\n{$output}");
    }

    // -------------------------------------------------------------------------
    // Internals
    // -------------------------------------------------------------------------

    /**
     * Upload exact bytes into a temp file in the sandbox and return its path.
     */
    private function stage(string $sandboxId, string $user, string $data): string
    {
        $b64 = trim($this->mustRun($sandboxId, $user, 'mktemp /tmp/depthnet_code_XXXXXX'));
        $raw = trim($this->mustRun($sandboxId, $user, 'mktemp /tmp/depthnet_code_XXXXXX'));

        try {
            foreach (str_split(base64_encode($data), self::CHUNK) as $chunk) {
                $this->mustRun($sandboxId, $user, sprintf('printf %%s %s >> %s', escapeshellarg($chunk), escapeshellarg($b64)));
            }
            $this->mustRun($sandboxId, $user, sprintf('base64 -d %s > %s', escapeshellarg($b64), escapeshellarg($raw)));
        } catch (RuntimeException $e) {
            $this->run($sandboxId, $user, sprintf('rm -f %s %s', escapeshellarg($b64), escapeshellarg($raw)));
            throw $e;
        } finally {
            $this->run($sandboxId, $user, sprintf('rm -f %s', escapeshellarg($b64)));
        }

        return $raw;
    }

    /**
     * Copy staged content over the target (keeps the target's mode) and remove the temp file.
     */
    private function commit(string $sandboxId, string $user, string $staged, string $path): void
    {
        $this->mustRun($sandboxId, $user, sprintf(
            'cat %1$s > %2$s && rm -f %1$s',
            escapeshellarg($staged),
            escapeshellarg($path)
        ));
    }

    private function diffAgainst(string $sandboxId, string $user, string $path, string $staged): string
    {
        $r = $this->run($sandboxId, $user, sprintf(
            'diff -u --label %s --label %s -- %s %s',
            escapeshellarg("a/{$path}"),
            escapeshellarg("b/{$path}"),
            escapeshellarg($path),
            escapeshellarg($staged)
        ));

        // diff: 0 = same, 1 = different, >1 = trouble
        if ($r['exit'] > 1) {
            return '(diff unavailable: ' . trim($r['err'] ?: $r['out']) . ')';
        }

        return trim($r['out']) ?: '(no diff)';
    }

    private function replaceFirst(string $haystack, string $search, string $replace, int $limit): string
    {
        $offset = 0;
        for ($i = 0; $i < $limit; $i++) {
            $pos = strpos($haystack, $search, $offset);
            if ($pos === false) {
                break;
            }
            $haystack = substr($haystack, 0, $pos) . $replace . substr($haystack, $pos + strlen($search));
            $offset   = $pos + strlen($replace);
        }

        return $haystack;
    }

    /**
     * @return array{exit: int, out: string, err: string}
     */
    private function run(string $sandboxId, string $user, string $cmd, int $timeout = self::TIMEOUT): array
    {
        try {
            $result = $this->sandboxManager->executeCommand($sandboxId, $cmd, $user, $timeout);

            return [
                'exit' => (int) $result->exitCode,
                'out'  => (string) $result->output,
                'err'  => (string) $result->error,
            ];
        } catch (\Throwable $e) {
            $this->logger->error('CodeService command failed', [
                'sandbox_id' => $sandboxId,
                'cmd'        => substr($cmd, 0, 200),
                'error'      => $e->getMessage(),
            ]);

            return ['exit' => -1, 'out' => '', 'err' => $e->getMessage()];
        }
    }

    private function mustRun(string $sandboxId, string $user, string $cmd): string
    {
        $r = $this->run($sandboxId, $user, $cmd);

        if ($r['exit'] !== 0) {
            throw new RuntimeException(trim($r['err']) ?: trim($r['out']) ?: "command failed (exit {$r['exit']})");
        }

        return $r['out'];
    }

    /**
     * Human-readable output of a display command (trimming is fine here).
     *
     * @param array{exit: int, out: string, err: string} $r
     */
    private function text(array $r): string
    {
        if ($r['exit'] !== 0) {
            return "[exit={$r['exit']}] " . (trim($r['err']) ?: trim($r['out']) ?: 'Unknown error');
        }

        return trim($r['out']) ?: '(no output)';
    }
}
