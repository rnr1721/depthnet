<?php

namespace App\Services\Agent\Capabilities\Home\Format;

use App\Services\Agent\Capabilities\Home\DTO\EntityRef;

/**
 * What on/off means for a binary sensor. Labels from the config win, then the
 * hub's device class, else on/off stays as is. Display only: decisions (is it
 * open?) are made on the raw state.
 */
final class BinaryLabels
{
    public const OPENINGS = ['door', 'window', 'opening', 'garage_door'];

    /** @return array{0: string, 1: string} [off, on] */
    public static function for(EntityRef $ref, ?string $deviceClass): array
    {
        if ($ref->offLabel !== null && $ref->onLabel !== null) {
            return [$ref->offLabel, $ref->onLabel];
        }

        return match ($deviceClass) {
            'door', 'window', 'opening', 'garage_door'                 => ['closed', 'open'],
            'motion', 'occupancy', 'presence', 'smoke', 'gas', 'sound' => ['clear', 'detected'],
            'moisture'                                                 => ['dry', 'wet'],
            'lock'                                                     => ['locked', 'unlocked'],
            default                                                    => ['off', 'on'],
        };
    }

    public static function label(EntityRef $ref, ?string $deviceClass, string $state): string
    {
        if (!in_array($state, ['on', 'off'], true)) {
            return $state;
        }
        [$off, $on] = self::for($ref, $deviceClass);

        return $state === 'on' ? $on : $off;
    }

    /** A door/window-like contact: labels given in the config, or an opening device class. */
    public static function isOpening(EntityRef $ref, ?string $deviceClass): bool
    {
        return $ref->domain() === 'binary_sensor'
            && (($ref->offLabel !== null && $ref->onLabel !== null) || in_array($deviceClass, self::OPENINGS, true));
    }
}
