<?php

namespace App\Services\Agent\Drawing;

use App\Contracts\Agent\Drawing\DrawingStoreInterface;
use App\Models\AgentDrawing;
use App\Services\Agent\Capabilities\Vision\DTO\ImageData;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Str;

/**
 * Drawings live on the local disk under drawings/<preset>/ and in
 * agent_drawings. Files go first; a row without a file is never written.
 */
class DrawingStore implements DrawingStoreInterface
{
    private const EXT = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp', 'image/gif' => 'gif'];

    public function __construct(
        protected Filesystem $disk,
        protected AgentDrawing $model,
    ) {
    }

    public function save(int $presetId, ImageData $image, array $meta): AgentDrawing
    {
        $bytes = base64_decode($image->getBase64(), true);
        if ($bytes === false || $bytes === '') {
            throw new \RuntimeException('The picture is empty.');
        }

        $mime = $image->getMimeType();
        $ext  = self::EXT[$mime] ?? throw new \RuntimeException("Unsupported picture type: {$mime}.");
        $file = "drawings/{$presetId}/" . Str::uuid()->toString() . ".{$ext}";

        if (!$this->disk->put($file, $bytes)) {
            throw new \RuntimeException('Could not write the picture to storage.');
        }

        $size = @getimagesizefromstring($bytes) ?: [null, null];

        return $this->model->newQuery()->create([
            'preset_id' => $presetId,
            'source'    => mb_substr((string) ($meta['source'] ?? 'unknown'), 0, 120),
            'prompt'    => isset($meta['prompt']) ? mb_substr((string) $meta['prompt'], 0, 4000) : null,
            'svg'       => $meta['svg'] ?? null,
            'file'      => $file,
            'mime'      => $mime,
            'width'     => $size[0] ?: null,
            'height'    => $size[1] ?: null,
            'bytes'     => strlen($bytes),
        ]);
    }

    public function find(int $presetId, int $id): ?AgentDrawing
    {
        return $this->model->newQuery()->forPreset($presetId)->find($id);
    }

    public function image(AgentDrawing $drawing): ?ImageData
    {
        if (!$this->disk->exists($drawing->file)) {
            return null;
        }
        $bytes = $this->disk->get($drawing->file);

        return $bytes ? ImageData::fromBinary($bytes, $drawing->mime, 'drawing:' . $drawing->id) : null;
    }

    public function recent(int $presetId, int $limit = 20): array
    {
        return $this->model->newQuery()->forPreset($presetId)->orderByDesc('id')->limit(max(1, $limit))->get()->all();
    }

    public function count(int $presetId): int
    {
        return $this->model->newQuery()->forPreset($presetId)->count();
    }
}
