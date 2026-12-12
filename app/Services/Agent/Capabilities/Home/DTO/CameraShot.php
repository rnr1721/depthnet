<?php

namespace App\Services\Agent\Capabilities\Home\DTO;

final class CameraShot
{
    public function __construct(
        public readonly EntityRef $ref,
        public readonly CameraFrame $frame,
    ) {
    }
}
