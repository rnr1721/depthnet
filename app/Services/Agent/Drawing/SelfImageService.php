<?php

namespace App\Services\Agent\Drawing;

use App\Contracts\Agent\Drawing\SelfImageServiceInterface;
use App\Models\AgentDrawing;
use App\Models\PresetSelfImage;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Str;

/**
 * Self-images live under self-images/<preset>/ on the local disk: the
 * original (a copy of the drawing) and square thumbnails made on first
 * request (<name>_128.png). The UI summary is cached per preset and
 * dropped on every change, so the 2-second status poll costs a cache read.
 */
class SelfImageService implements SelfImageServiceInterface
{
    private const CACHE_KEY = 'self_image_summary:';
    private const EXT = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp', 'image/gif' => 'gif'];

    public function __construct(
        protected Filesystem $disk,
        protected Cache $cache,
        protected PresetSelfImage $model,
    ) {
    }

    public function current(int $presetId): ?PresetSelfImage
    {
        return $this->model->newQuery()->forPreset($presetId)->current()->latest('id')->first();
    }

    public function set(int $presetId, AgentDrawing $drawing, ?string $caption): PresetSelfImage
    {
        if ($drawing->preset_id !== $presetId) {
            throw new \RuntimeException('only a picture you drew yourself can be your self-image');
        }
        if (!$this->disk->exists($drawing->file)) {
            throw new \RuntimeException("the file of picture #{$drawing->id} is gone");
        }

        $ext  = self::EXT[$drawing->mime] ?? 'png';
        $file = "self-images/{$presetId}/" . Str::uuid()->toString() . ".{$ext}";
        if (!$this->disk->copy($drawing->file, $file)) {
            throw new \RuntimeException('could not store the picture');
        }

        $caption = $caption !== null ? trim($caption) : null;

        $this->endCurrent($presetId, PresetSelfImage::ENDED_REPLACED);
        $image = $this->model->newQuery()->create([
            'preset_id'  => $presetId,
            'drawing_id' => $drawing->id,
            'file'       => $file,
            'mime'       => $drawing->mime,
            'caption'    => $caption !== '' ? mb_substr((string) $caption, 0, 500) : null,
        ]);
        $this->forget($presetId);

        return $image;
    }

    public function clear(int $presetId, string $by): bool
    {
        $ended = $this->endCurrent($presetId, $by);
        $this->forget($presetId);

        return $ended > 0;
    }

    public function history(int $presetId, int $limit = 20): array
    {
        return $this->model->newQuery()->forPreset($presetId)->orderByDesc('id')->limit(max(1, $limit))->get()->all();
    }

    public function picture(PresetSelfImage $image, ?int $size = null): ?array
    {
        if (!$this->disk->exists($image->file)) {
            return null;
        }

        if ($size === null || !in_array($size, self::SIZES, true)) {
            return ['bytes' => (string) $this->disk->get($image->file), 'mime' => $image->mime];
        }

        $thumb = preg_replace('/\.\w+$/', "_{$size}.png", $image->file);
        if (!$this->disk->exists($thumb)) {
            $bytes = $this->squareThumbnail((string) $this->disk->get($image->file), $size);
            if ($bytes === null) {
                return ['bytes' => (string) $this->disk->get($image->file), 'mime' => $image->mime];
            }
            $this->disk->put($thumb, $bytes);
        }

        return ['bytes' => (string) $this->disk->get($thumb), 'mime' => 'image/png'];
    }

    public function summary(int $presetId): ?array
    {
        // A miss is cached too (as false): most presets have no self-image.
        $value = $this->cache->rememberForever(self::CACHE_KEY . $presetId, function () use ($presetId) {
            $current = $this->current($presetId);

            return $current === null ? false : [
                'id'      => $current->id,
                'caption' => $current->caption,
                'set_at'  => $current->created_at?->toIso8601String(),
            ];
        });

        return $value === false ? null : $value;
    }

    private function endCurrent(int $presetId, string $by): int
    {
        return $this->model->newQuery()->forPreset($presetId)->current()
            ->update(['ended_at' => now(), 'ended_by' => $by]);
    }

    private function forget(int $presetId): void
    {
        $this->cache->forget(self::CACHE_KEY . $presetId);
    }

    /**
     * Centre-crop to a square and scale (GD), as PNG. Null when GD can't read it.
     */
    private function squareThumbnail(string $bytes, int $size): ?string
    {
        if (!function_exists('imagecreatefromstring')) {
            return null;
        }
        $src = @imagecreatefromstring($bytes);
        if ($src === false) {
            return null;
        }

        $w = imagesx($src);
        $h = imagesy($src);
        $side = min($w, $h);
        $dst = imagecreatetruecolor($size, $size);
        imagealphablending($dst, false);
        imagesavealpha($dst, true);
        imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 0, 0, 0, 127));
        imagecopyresampled($dst, $src, 0, 0, (int) (($w - $side) / 2), (int) (($h - $side) / 2), $size, $size, $side, $side);

        ob_start();
        imagepng($dst, null, 6);
        $out = (string) ob_get_clean();
        imagedestroy($src);
        imagedestroy($dst);

        return $out !== '' ? $out : null;
    }
}
