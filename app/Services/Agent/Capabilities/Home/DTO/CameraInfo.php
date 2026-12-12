<?php

namespace App\Services\Agent\Capabilities\Home\DTO;

final class CameraInfo
{
    /** $ptz null: cannot turn (no controls, turning disabled, or the hub was not reachable). */
    public function __construct(
        public readonly EntityRef $ref,
        public readonly ?PtzState $ptz = null,
    ) {
    }
}
