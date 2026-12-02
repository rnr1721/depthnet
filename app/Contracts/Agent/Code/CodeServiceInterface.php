<?php

namespace App\Contracts\Agent\Code;

use App\Services\Agent\Code\DTO\EditResult;

/**
 * Filesystem operations inside an agent sandbox.
 *
 * Knows nothing about plugins, presets or command formats:
 * paths arrive already normalized and absolute (or relative to the
 * sandbox user's working directory).
 */
interface CodeServiceInterface
{
    /**
     * @return 'FILE'|'DIR'|'NO'|string  anything else is an error message
     */
    public function pathType(string $sandboxId, string $user, string $path): string;

    public function tree(string $sandboxId, string $user, string $path, int $depth): string;

    public function info(string $sandboxId, string $user, string $path): string;

    /**
     * Exact file bytes (no trimming), or null if the file cannot be read.
     */
    public function readFile(string $sandboxId, string $user, string $path): ?string;

    /**
     * @return array{text: string, total: int}
     */
    public function readHead(string $sandboxId, string $user, string $path, int $maxLines): array;

    public function readLines(string $sandboxId, string $user, string $path, int $from, int $to): string;

    public function readAround(string $sandboxId, string $user, string $path, string $symbol, int $contextLines): string;

    public function search(string $sandboxId, string $user, string $query, string $path, int $limit = 50): string;

    /**
     * Create or overwrite a file with exact content. Parent dirs are created.
     */
    public function writeFile(string $sandboxId, string $user, string $path, string $content): EditResult;

    /**
     * Replace $search with $replace. $search === null overwrites the whole file.
     * $limit === null with several matches returns AMBIGUOUS.
     * $create === true writes $replace as a new file when $path does not exist.
     */
    public function replaceInFile(
        string $sandboxId,
        string $user,
        string $path,
        ?string $search,
        string $replace,
        ?int $limit = null,
        bool $create = false,
    ): EditResult;

    /**
     * Apply a unified diff (-p1) after a dry-run.
     */
    public function applyPatch(string $sandboxId, string $user, string $diff): EditResult;
}
