<?php

declare(strict_types=1);

namespace App\Services\Sandbox\Support;

use App\Exceptions\Sandbox\SandboxException;

/**
 * Local file-tree helpers used when delivering directories into sandboxes.
 */
trait LocalTreeCopy
{
    /** Recursive copy: regular files and dirs only; symlinks and excluded names skipped. */
    private function copyTree(string $from, string $to, array $exclude): void
    {
        if (!@mkdir($to, 0755, true) && !is_dir($to)) {
            throw new SandboxException("Cannot create {$to}");
        }

        foreach (scandir($from) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..' || isset($exclude[$entry])) {
                continue;
            }
            $src = "{$from}/{$entry}";
            $dst = "{$to}/{$entry}";

            if (is_link($src)) {
                continue;
            }
            if (is_dir($src)) {
                $this->copyTree($src, $dst, $exclude);
                continue;
            }
            if (!is_file($src)) {
                continue;
            }
            if (!@copy($src, $dst)) {
                throw new SandboxException("Cannot copy {$src}");
            }
            @chmod($dst, is_executable($src) ? 0755 : 0644);
        }
    }

    /** rm -rf without following symlinks. Silent if the path does not exist. */
    private function removeTree(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);
            return;
        }
        if (!is_dir($path)) {
            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                $this->removeTree("{$path}/{$entry}");
            }
        }
        @rmdir($path);
    }
}
