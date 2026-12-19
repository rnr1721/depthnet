<?php

namespace App\Services\Agent\FileStorage;

use App\Contracts\Agent\FileStorage\FileStorageServiceInterface;
use App\Contracts\Agent\PresetSandboxServiceInterface;
use App\Contracts\Sandbox\SandboxManagerInterface;
use App\Models\AiPreset;
use App\Models\File;
use Illuminate\Http\UploadedFile;
use Psr\Log\LoggerInterface;

/**
 * Sandbox storage driver.
 *
 * Files live in the home of the preset's assigned sandbox, whatever the
 * backend (Docker container, SSH host):
 *
 *   Without project: ~/files/{filename}
 *   With project:    ~/projects/{project_slug}/files/{filename}
 *
 * files.storage_path keeps that home-relative path. Every read and write goes
 * through the sandbox manager, so the driver never assumes the home is
 * mounted here. Where it is (Docker), absolutePath() is the file itself;
 * where it isn't (SSH), it is a local copy fetched for processors and
 * downloads, refreshed when the sandbox file changes size.
 *
 * The agent has full read/write access via TerminalPlugin — it can read,
 * modify, create and delete files as the sandbox user.
 */
class SandboxFileStorageService implements FileStorageServiceInterface
{
    public const DRIVER = 'sandbox';

    public function __construct(
        protected PresetSandboxServiceInterface $sandboxService,
        protected SandboxManagerInterface $sandboxManager,
        protected LoggerInterface $logger,
    ) {
    }

    /** @inheritDoc */
    public function getDriver(): string
    {
        return self::DRIVER;
    }

    /** @inheritDoc */
    public function store(UploadedFile $upload, AiPreset $preset, ?string $projectSlug = null): string
    {
        $sandboxId = $this->resolveSandboxId($preset);
        $directory = $this->relativeDirectory($projectSlug);
        $filename  = $this->uniqueFilename($upload, $sandboxId, $directory);
        $relative  = "{$directory}/{$filename}";

        $this->sandboxManager->putFile($sandboxId, $upload->getRealPath(), $relative);
        @unlink($upload->getRealPath()); // as move() did: the upload is consumed

        $this->logger->info('SandboxFileStorageService: file stored', [
            'preset_id'    => $preset->id,
            'sandbox_id'   => $sandboxId,
            'project_slug' => $projectSlug,
            'path'         => $relative,
        ]);

        return $relative;
    }

    /** @inheritDoc */
    public function absolutePath(File $file): string
    {
        $sandboxId = $this->resolveSandboxIdForFile($file);

        $local = $this->sandboxManager->localPath($sandboxId, $file->storage_path);
        if ($local !== null) {
            return $local;
        }

        return $this->fetchToCache($file, $sandboxId);
    }

    /**
     * Directory inside the sandbox, as the agent sees it (home + relative).
     *
     * @inheritDoc
     */
    public function workspacePath(AiPreset $preset, ?string $projectSlug = null): string
    {
        $sandboxId = $this->resolveSandboxId($preset);

        return rtrim($this->sandboxManager->getHomeDirectory($sandboxId), '/') . '/' . $this->relativeDirectory($projectSlug);
    }

    /** @inheritDoc */
    public function delete(File $file): bool
    {
        $sandboxId = $this->resolveSandboxIdForFile($file);
        $deleted   = $this->sandboxManager->deleteFile($sandboxId, $file->storage_path);

        foreach (glob($this->cacheDir() . "/{$file->id}-*") ?: [] as $copy) {
            @unlink($copy);
        }

        if (!$deleted) {
            $this->logger->warning('SandboxFileStorageService: failed to delete file', [
                'file_id' => $file->id,
                'path'    => $file->storage_path,
            ]);
        }

        return $deleted;
    }

    /** @inheritDoc */
    public function exists(File $file): bool
    {
        return $this->sandboxManager->pathExists($this->resolveSandboxIdForFile($file), $file->storage_path);
    }

    // -------------------------------------------------------------------------
    // Private
    // -------------------------------------------------------------------------

    /**
     * The sandbox assigned to the preset.
     *
     * @throws \RuntimeException if no sandbox is assigned
     */
    private function resolveSandboxId(AiPreset $preset): string
    {
        $assignment = $this->sandboxService->getAssignedSandbox($preset->id);

        if (!$assignment || empty($assignment['sandbox'])) {
            throw new \RuntimeException(
                "SandboxFileStorageService: no sandbox assigned to preset {$preset->id}"
            );
        }

        return $assignment['sandbox']->id;
    }

    /**
     * @throws \RuntimeException if preset or sandbox is unavailable
     */
    private function resolveSandboxIdForFile(File $file): string
    {
        if (!$file->preset) {
            throw new \RuntimeException(
                "SandboxFileStorageService: file {$file->id} has no preset — cannot resolve sandbox"
            );
        }

        return $this->resolveSandboxId($file->preset);
    }

    /**
     * Without project: files            (~/files — shared by every preset on this sandbox)
     * With project:    projects/{project_slug}/files
     */
    private function relativeDirectory(?string $projectSlug): string
    {
        return $projectSlug ? "projects/{$projectSlug}/files" : 'files';
    }

    /**
     * A local copy for code that needs a path (text extraction, vision,
     * downloads). Named after the file id and the sandbox file's size, so an
     * edit by the agent that changes the size fetches again.
     */
    private function fetchToCache(File $file, string $sandboxId): string
    {
        $dir = $this->cacheDir();
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException("SandboxFileStorageService: cannot create {$dir}");
        }

        $ext  = pathinfo($file->storage_path, PATHINFO_EXTENSION);
        $path = "{$dir}/{$file->id}-" . substr(hash('sha256', $sandboxId . '|' . $file->storage_path), 0, 12)
            . ($ext !== '' ? ".{$ext}" : '');

        if (!is_file($path) || $file->size === null || filesize($path) !== (int) $file->size) {
            $tmp = $path . '.part';
            $this->sandboxManager->fetchFile($sandboxId, $file->storage_path, $tmp);
            rename($tmp, $path);
        }

        return $path;
    }

    private function cacheDir(): string
    {
        return storage_path('app/sandbox-file-cache');
    }

    /**
     * A human-readable filename that does not collide with an existing file.
     *
     * Sandbox files are meant to be found and opened by the agent in its
     * terminal, so the original name is kept. On collision a counter is added
     * before the extension — "report.pdf" → "report (2).pdf" — instead of
     * overwriting: two uploads of the same name used to land on ONE physical
     * file, with two DB records pointing at it, so deleting either removed the
     * other's content too.
     */
    private function uniqueFilename(UploadedFile $upload, string $sandboxId, string $directory): string
    {
        $name = $this->sanitizeFilename($upload->getClientOriginalName());

        $ext  = pathinfo($name, PATHINFO_EXTENSION);
        $base = $ext !== '' ? mb_substr($name, 0, -(mb_strlen($ext) + 1)) : $name;
        $dot  = $ext !== '' ? ".{$ext}" : '';

        $candidate = $name;
        for ($i = 2; $this->sandboxManager->pathExists($sandboxId, "{$directory}/{$candidate}"); $i++) {
            $candidate = "{$base} ({$i}){$dot}";
        }

        return $candidate;
    }

    /**
     * Keep only the base name and drop characters that break paths or shells
     * badly: separators, control characters, a leading dot (hidden file / "..").
     */
    private function sanitizeFilename(string $name): string
    {
        $name = basename(str_replace('\\', '/', $name));
        $name = preg_replace('/[\x00-\x1F\x7F\/]/u', '', $name) ?? '';
        $name = ltrim(trim($name), '.');

        return $name !== '' ? $name : 'file_' . uniqid();
    }
}
