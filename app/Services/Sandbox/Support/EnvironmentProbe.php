<?php

declare(strict_types=1);

namespace App\Services\Sandbox\Support;

use App\Exceptions\Sandbox\SandboxException;

/**
 * Sandbox-side bits shared by every backend: the read-only environment probe
 * and the rule for home-relative paths.
 */
final class EnvironmentProbe
{
    /** Read-only. Every line is key=value; anything missing stays ''. */
    public static function script(): string
    {
        return <<<'SH'
. /etc/os-release 2>/dev/null; echo "os=${PRETTY_NAME:-}"
echo "python=$(python3 -c 'import sys;print("%d.%d"%sys.version_info[:2])' 2>/dev/null)"
if command -v pip3 >/dev/null 2>&1; then echo pip=pip3; elif python3 -m pip --version >/dev/null 2>&1; then echo pip=module; else echo pip=none; fi
echo "node=$(node --version 2>/dev/null)"
if sudo -n true >/dev/null 2>&1; then echo sudo=1; else echo sudo=0; fi
echo "venv=${VIRTUAL_ENV:-}"
if [ -n "${VIRTUAL_ENV:-}" ]; then if [ -w "$VIRTUAL_ENV" ]; then echo venv_writable=1; else echo venv_writable=0; fi; fi
if grep -qs ' /tmp .*noexec' /proc/mounts; then echo tmp_noexec=1; else echo tmp_noexec=0; fi
echo "mem_limit=$(cat /sys/fs/cgroup/memory.max 2>/dev/null || cat /sys/fs/cgroup/memory/memory.limit_in_bytes 2>/dev/null)"
echo "home=$HOME"
if [ -f "$HOME/.bashrc" ]; then echo bashrc=1; else echo bashrc=0; fi
SH;
    }

    /** @return array<string,string> */
    public static function parse(string $output): array
    {
        $out = [];
        foreach (preg_split('/\R/', $output) ?: [] as $line) {
            if (preg_match('/^([a-z][a-z0-9_]*)=(.*)$/', trim($line), $m)) {
                $out[$m[1]] = trim($m[2]);
            }
        }

        return $out;
    }

    /**
     * A path relative to the sandbox home, cleaned: no leading "/", no "..",
     * no NUL, not empty.
     */
    public static function relativePath(string $remotePath, ?string $sandboxId = null): string
    {
        $rel = str_replace('\\', '/', $remotePath);
        if (str_starts_with($rel, '/')) {
            throw new SandboxException("Sandbox path must be relative to home: {$remotePath}", 0, null, $sandboxId);
        }

        $rel = trim($rel, '/');
        if ($rel === '' || str_contains($rel, "\0") || preg_match('#(^|/)\.\.(/|$)#', $rel)) {
            throw new SandboxException("Invalid sandbox path: {$remotePath}", 0, null, $sandboxId);
        }

        return $rel;
    }
}
