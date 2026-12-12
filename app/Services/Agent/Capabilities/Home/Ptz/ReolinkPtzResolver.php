<?php

namespace App\Services\Agent\Capabilities\Home\Ptz;

use App\Services\Agent\Capabilities\Home\DTO\EntityRef;

/**
 * Reolink in Home Assistant names everything after the camera:
 *
 *   camera.<base>_fluent / _clear          the streams
 *   button.<base>_ptz_left|right|up|down   start CONTINUOUS movement
 *   button.<base>_ptz_stop                 the only thing that ends it
 *   button.<base>_guard_go_to              the guard (home) position
 *   select.<base>_ptz_preset               saved positions
 *   sensor.<base>_ptz_pan_position / _tilt polled every few minutes — history, not now
 */
final class ReolinkPtzResolver implements PtzResolverInterface
{
    private const STREAM_SUFFIX = '/_(fluent|clear|snapshots?(_\w+)?|sub|main|ext)$/';

    public function resolve(EntityRef $camera): ?PtzControls
    {
        if ($camera->domain() !== 'camera') {
            return null;
        }

        $base = (string) preg_replace(self::STREAM_SUFFIX, '', substr($camera->entityId, strlen('camera.')));

        return new PtzControls(
            directions:   array_combine(
                ['left', 'right', 'up', 'down'],
                array_map(fn ($d) => "button.{$base}_ptz_{$d}", ['left', 'right', 'up', 'down']),
            ),
            stop:         "button.{$base}_ptz_stop",
            home:         "button.{$base}_guard_go_to",
            presetSelect: "select.{$base}_ptz_preset",
            pan:          "sensor.{$base}_ptz_pan_position",
            tilt:         "sensor.{$base}_ptz_tilt_position",
        );
    }
}
