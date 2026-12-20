<?php

namespace App\Services\Agent\Capabilities\Draw\DTO;

/**
 * What to draw. Providers map width/height onto what their model accepts
 * (and clamp it); seed is passed where the model supports one.
 */
final class DrawRequest
{
    public function __construct(
        public readonly string $prompt,
        public readonly int $width = 1024,
        public readonly int $height = 1024,
        public readonly ?int $seed = null,
    ) {
    }

    /**
     * "square" | "portrait" | "landscape" | "WxH" (e.g. 768x1024) → [w, h].
     * Unknown → square.
     *
     * @return array{0: int, 1: int}
     */
    public static function parseSize(?string $size): array
    {
        $s = strtolower(trim((string) $size));

        return match (true) {
            $s === 'portrait'  => [768, 1024],
            $s === 'landscape' => [1024, 768],
            (bool) preg_match('/^(\d{2,4})\s*[x×*]\s*(\d{2,4})$/u', $s, $m)
                => [max(64, min(2048, (int) $m[1])), max(64, min(2048, (int) $m[2]))],
            default            => [1024, 1024],
        };
    }
}
