<?php

namespace App\Services\Agent\Capabilities\Home\DTO;

final class CamerasReport
{
    /**
     * @param list<CameraInfo> $cameras
     * @param list<string>     $sensors   aliases
     * @param ?string          $error     why PTZ details are missing, if they are
     */
    public function __construct(
        public readonly array $cameras,
        public readonly array $sensors,
        public readonly ?string $error = null,
    ) {
    }
}
