<?php

namespace App\Services\Agent\Capabilities\Home\DTO;

/**
 * One picture from a camera, and when it was fetched (not when the camera
 * took it — the hub does not say).
 */
final class CameraFrame
{
    public function __construct(
        public readonly string $bytes,
        public readonly string $mimeType,
        public readonly \DateTimeImmutable $fetchedAt,
    ) {
    }

    public function sizeBytes(): int
    {
        return strlen($this->bytes);
    }
}
