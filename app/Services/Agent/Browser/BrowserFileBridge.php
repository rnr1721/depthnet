<?php

namespace App\Services\Agent\Browser;

use App\Contracts\Agent\FileStorage\FileServiceInterface;
use App\Contracts\Agent\PresetSandboxServiceInterface;
use App\Contracts\Sandbox\SandboxManagerInterface;
use App\Models\AiPreset;
use App\Models\File;
use Illuminate\Http\UploadedFile;
use Psr\Log\LoggerInterface;

/**
 * Moves files between the browser and the preset's own places:
 *
 *   - a download goes into the preset's sandbox (~/downloads by default, or a
 *     path the agent names) or into its documents, where the file processors
 *     index it for RAG and the documents tool can read it;
 *   - an upload takes a file from the sandbox or from documents.
 *
 * Everything goes through the existing primitives — SandboxManager putFile /
 * fetchFile (Docker and SSH backends alike) and FileService::store — so a
 * browser file is an ordinary sandbox file or document afterwards.
 */
class BrowserFileBridge
{
    /** Default folder for downloads in the sandbox, relative to its home. */
    public const SANDBOX_DIR = 'downloads';

    public function __construct(
        protected PresetSandboxServiceInterface $presetSandboxes,
        protected SandboxManagerInterface $sandboxes,
        protected FileServiceInterface $files,
        protected File $fileModel,
        protected LoggerInterface $logger,
    ) {
    }

    public function hasSandbox(AiPreset $preset): bool
    {
        return $this->sandboxId($preset) !== null;
    }

    /**
     * Put a downloaded file into the sandbox.
     *
     * @param string|null $path relative to the sandbox home; a trailing "/" means a folder.
     *                          Null = ~/downloads/<name>, numbered when taken.
     * @return string where it went, as "~/downloads/report.pdf"
     */
    public function toSandbox(AiPreset $preset, string $localFile, string $name, ?string $path = null): string
    {
        $sandboxId = $this->sandboxId($preset);
        if ($sandboxId === null) {
            throw new \RuntimeException('this preset has no sandbox');
        }

        if ($path === null || $path === '' || str_ends_with($path, '/')) {
            $dir = $path === null || $path === '' ? self::SANDBOX_DIR : rtrim($this->relativePath($path), '/');
            $relative = $this->freeName($sandboxId, $dir, $name);
        } else {
            $relative = $this->relativePath($path);
        }

        $this->sandboxes->putFile($sandboxId, $localFile, $relative);

        return '~/' . $relative;
    }

    /**
     * Store a downloaded file as a document of the preset (indexed for RAG).
     */
    public function toDocuments(AiPreset $preset, string $localFile, string $name): File
    {
        // FileService consumes the upload (moves the temp file).
        $upload = new UploadedFile($localFile, $name, null, null, true);

        return $this->files->store($upload, $preset, 'laravel', 'private');
    }

    /**
     * Read a file for an upload: "doc:12" (a document the preset can see) or a
     * sandbox path relative to its home ("~/files/x.pdf", "files/x.pdf").
     *
     * @return array{name: string, mime: string, bytes: string}
     */
    public function read(AiPreset $preset, string $ref, int $maxBytes): array
    {
        $ref = trim($ref);

        if (preg_match('/^doc(?:ument)?:/i', $ref) && !preg_match('/^doc(?:ument)?:\s*\d+$/i', $ref)) {
            throw new \RuntimeException('use doc:ID with the document\'s number (documents list shows them)');
        }

        if (preg_match('/^doc(?:ument)?:\s*(\d+)$/i', $ref, $m)) {
            $file = $this->fileModel->newQuery()->forPreset($preset->id)->find((int) $m[1]);
            if (!$file) {
                throw new \RuntimeException("no document #{$m[1]} for this preset");
            }
            $path = $this->files->getDownloadPath($file);
            $this->checkSize((int) @filesize($path), $maxBytes);

            return [
                'name'  => (string) $file->original_name,
                'mime'  => (string) ($file->mime_type ?: 'application/octet-stream'),
                'bytes' => (string) file_get_contents($path),
            ];
        }

        $sandboxId = $this->sandboxId($preset);
        if ($sandboxId === null) {
            throw new \RuntimeException('this preset has no sandbox — upload a document instead (doc:ID)');
        }

        $relative = $this->relativePath($ref);
        if (!$this->sandboxes->pathExists($sandboxId, $relative)) {
            throw new \RuntimeException("no file ~/{$relative} in the sandbox");
        }

        $tmp = tempnam(sys_get_temp_dir(), 'dnup');
        try {
            $this->sandboxes->fetchFile($sandboxId, $relative, $tmp);
            $this->checkSize((int) filesize($tmp), $maxBytes);
            $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($tmp) ?: 'application/octet-stream';

            return ['name' => basename($relative), 'mime' => $mime, 'bytes' => (string) file_get_contents($tmp)];
        } finally {
            @unlink($tmp);
        }
    }

    /**
     * "~/a/b.pdf", "a/b.pdf" → "a/b.pdf". Absolute paths and ".." are refused:
     * sandbox primitives work relative to the home folder.
     */
    public function relativePath(string $path): string
    {
        $p = trim(str_replace('\\', '/', $path));
        $p = (string) preg_replace('#^~/?#', '', $p);

        if ($p === '' || str_starts_with($p, '/')) {
            throw new \RuntimeException('give a path relative to the sandbox home folder, e.g. ~/downloads/report.pdf');
        }
        foreach (explode('/', $p) as $segment) {
            if ($segment === '..') {
                throw new \RuntimeException('".." is not allowed in the path');
            }
        }

        $p = (string) preg_replace('#^(\./)+#', '', $p);

        return (string) preg_replace('#/+#', '/', $p);
    }

    private function freeName(string $sandboxId, string $dir, string $name): string
    {
        $name = $this->cleanName($name);
        $ext  = pathinfo($name, PATHINFO_EXTENSION);
        $base = $ext !== '' ? substr($name, 0, -strlen($ext) - 1) : $name;

        $candidate = "{$dir}/{$name}";
        for ($i = 2; $i < 1000 && $this->sandboxes->pathExists($sandboxId, $candidate); $i++) {
            $candidate = "{$dir}/{$base} ({$i})" . ($ext !== '' ? ".{$ext}" : '');
        }

        return $candidate;
    }

    private function cleanName(string $name): string
    {
        $name = basename(str_replace('\\', '/', $name));
        $name = (string) preg_replace('/[\x00-\x1f<>:"\/\\\\|?*]+/', '_', $name);
        $name = trim($name, " .");

        return $name !== '' ? mb_substr($name, 0, 180) : 'download';
    }

    private function checkSize(int $size, int $maxBytes): void
    {
        if ($size > $maxBytes) {
            throw new \RuntimeException('the file is larger than the ' . (int) round($maxBytes / 1048576) . ' MB upload limit');
        }
    }

    private function sandboxId(AiPreset $preset): ?string
    {
        try {
            $assignment = $this->presetSandboxes->getAssignedSandbox($preset->getId());
        } catch (\Throwable $e) {
            $this->logger->warning('BrowserFileBridge: sandbox lookup failed: ' . $e->getMessage());
            return null;
        }

        return !empty($assignment['sandbox']) ? (string) $assignment['sandbox']->id : null;
    }
}
