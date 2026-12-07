<?php

namespace App\Services\Agent\Capabilities\Vision;

use App\Services\Agent\Capabilities\Vision\DTO\ImageData;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Str;
use Psr\Log\LoggerInterface;

/**
 * Files of images that a native-vision model looks at.
 *
 * Unlike documents (FileService → chunks → RAG), these are not knowledge: they
 * are what the agent was SHOWN. The message keeps a small reference in
 * metadata['images']; the bytes live here, already normalized, so the exact
 * picture the model saw is what gets re-sent on later cycles.
 *
 * Layout: vision/preset_{id}/{uuid}.{ext} on the given disk (local, private).
 *
 * Reference shape (what goes into Message::metadata['images'][]):
 *   [
 *     'file'        => '9b2c…e1.jpg',   // name inside the preset folder — never a path
 *     'mime'        => 'image/jpeg',
 *     'name'        => 'cat.jpg',       // original name, for the chip / placeholder
 *     'bytes'       => 183422,
 *     'description' => '…',             // optional, cached when the image ages out
 *   ]
 *
 * The reference is sent to the frontend as-is (ChatController returns the
 * message with metadata), so it must never contain a filesystem path or base64.
 *
 * Deletion follows message deletion: ChatService::clearHistory() drops the
 * preset folder, clearAllHistory() the whole root, deleteMessage() the files
 * referenced by that message. Query-builder deletes don't fire model events,
 * which is why this is explicit instead of an observer.
 */
class VisionImageStore
{
    public const META_KEY = 'images';

    private const ROOT = 'vision';

    /** uuid + known extension — anything else is refused (no path traversal). */
    private const FILE_PATTERN = '/^[a-f0-9\-]{36}\.(jpg|png|webp|gif)$/';

    private const EXTENSIONS = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp',
        'image/gif'  => 'gif',
    ];

    public function __construct(
        protected Filesystem $disk,
        protected LoggerInterface $logger,
    ) {
    }

    /**
     * Store an (already normalized) image and return its reference.
     *
     * @throws \RuntimeException when the image can't be decoded or written
     */
    public function put(int $presetId, ImageData $image, string $originalName): array
    {
        $bytes = base64_decode($image->getBase64(), true);
        if ($bytes === false || $bytes === '') {
            throw new \RuntimeException('Image data is empty or not valid base64.');
        }

        $mime = $image->getMimeType();
        $ext  = self::EXTENSIONS[$mime] ?? null;
        if ($ext === null) {
            throw new \RuntimeException("Unsupported image type for native vision: {$mime}.");
        }

        $file = Str::uuid()->toString() . '.' . $ext;

        if (!$this->disk->put($this->path($presetId, $file), $bytes)) {
            throw new \RuntimeException('Could not write the image to storage.');
        }

        return [
            'file'  => $file,
            'mime'  => $mime,
            'name'  => $this->cleanName($originalName),
            'bytes' => strlen($bytes),
        ];
    }

    /**
     * Load a referenced image, or null if the reference is invalid or the file
     * is gone (deleted by hand, restored DB without files). Callers treat null
     * as "image no longer available" and fall back to text.
     */
    public function read(int $presetId, array $ref): ?ImageData
    {
        $file = $this->validFile($ref);
        if ($file === null) {
            return null;
        }

        $path = $this->path($presetId, $file);

        try {
            if (!$this->disk->exists($path)) {
                return null;
            }

            $bytes = $this->disk->get($path);
        } catch (\Throwable $e) {
            $this->logger->warning('VisionImageStore: read failed — ' . $e->getMessage(), [
                'preset_id' => $presetId,
                'file'      => $file,
            ]);
            return null;
        }

        if ($bytes === null || $bytes === '') {
            return null;
        }

        return ImageData::fromBinary(
            $bytes,
            (string) ($ref['mime'] ?? 'image/jpeg'),
            'native:' . ($ref['name'] ?? $file),
        );
    }

    /**
     * Raw bytes + mime for HTTP delivery (thumbnails in the chat), or null.
     *
     * @return array{bytes: string, mime: string}|null
     */
    public function rawFor(int $presetId, array $ref): ?array
    {
        $image = $this->read($presetId, $ref);
        if ($image === null) {
            return null;
        }

        return [
            'bytes' => (string) base64_decode($image->getBase64()),
            'mime'  => $image->getMimeType(),
        ];
    }

    /**
     * Delete the files behind a list of references (one message).
     *
     * @param array<int, array> $refs
     */
    public function deleteRefs(int $presetId, array $refs): void
    {
        foreach ($refs as $ref) {
            $file = is_array($ref) ? $this->validFile($ref) : null;
            if ($file === null) {
                continue;
            }

            try {
                $this->disk->delete($this->path($presetId, $file));
            } catch (\Throwable $e) {
                $this->logger->warning('VisionImageStore: delete failed — ' . $e->getMessage(), [
                    'preset_id' => $presetId,
                    'file'      => $file,
                ]);
            }
        }
    }

    /** Drop every image of a preset (history cleared). */
    public function deletePreset(int $presetId): void
    {
        try {
            $this->disk->deleteDirectory($this->presetDir($presetId));
        } catch (\Throwable $e) {
            $this->logger->warning('VisionImageStore: preset cleanup failed — ' . $e->getMessage(), [
                'preset_id' => $presetId,
            ]);
        }
    }

    /** Drop all images of all presets (all history cleared). */
    public function deleteAll(): void
    {
        try {
            $this->disk->deleteDirectory(self::ROOT);
        } catch (\Throwable $e) {
            $this->logger->warning('VisionImageStore: full cleanup failed — ' . $e->getMessage());
        }
    }

    /**
     * References stored on a message (metadata['images']), filtered to the
     * well-formed ones.
     *
     * @return array<int, array>
     */
    public static function refsFromMetadata(?array $metadata): array
    {
        $refs = $metadata[self::META_KEY] ?? [];
        if (!is_array($refs)) {
            return [];
        }

        return array_values(array_filter($refs, fn ($r) => is_array($r) && !empty($r['file'])));
    }

    // ── Internals ────────────────────────────────────────────────────────────

    private function validFile(array $ref): ?string
    {
        $file = (string) ($ref['file'] ?? '');

        return preg_match(self::FILE_PATTERN, $file) === 1 ? $file : null;
    }

    private function presetDir(int $presetId): string
    {
        return self::ROOT . '/preset_' . $presetId;
    }

    private function path(int $presetId, string $file): string
    {
        return $this->presetDir($presetId) . '/' . $file;
    }

    /** Original names go to the UI and into the model's context — keep them tame. */
    private function cleanName(string $name): string
    {
        $name = trim(preg_replace('/[\x00-\x1F\x7F\[\]`]/u', '', basename($name)) ?? '');

        return $name !== '' ? mb_substr($name, 0, 120) : 'image';
    }
}
