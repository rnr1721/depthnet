<?php

namespace App\Services\Agent\Capabilities\Draw\DTO;

use App\Services\Agent\Capabilities\Vision\DTO\ImageData;

/**
 * Result of a draw attempt: a picture with a few facts about how it was
 * made (model, seed, size), or a human-readable reason for failing.
 */
final class DrawResult
{
    /**
     * @param array<string, scalar|null> $meta model, seed, width, height…
     */
    private function __construct(
        public readonly bool $success,
        public readonly ?ImageData $image,
        public readonly array $meta,
        public readonly ?string $error,
    ) {
    }

    public static function ok(ImageData $image, array $meta = []): self
    {
        return new self(true, $image, $meta, null);
    }

    public static function fail(string $error): self
    {
        return new self(false, null, [], $error);
    }
}
