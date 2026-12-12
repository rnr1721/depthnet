<?php

namespace App\Services\Agent\Capabilities\Home\DTO;

/**
 * A reason not to trust a number that looks fine.
 *
 *   stale   — no report at all for $hours: the value is the last thing the
 *             sensor said before it went silent.
 *   suspect — reports keep coming, but a continuous measurement (temperature,
 *             humidity) has held the same value for $hours. A very stable
 *             room, or a source re-sending an old value — unknown which.
 *
 * $source tells where "held since" came from: 'observed' (we saw it change)
 * or 'ha' (the hub's last_changed, which resets on reconnects, so the real
 * time may be longer).
 */
final class Doubt
{
    public const STALE   = 'stale';
    public const SUSPECT = 'suspect';

    public function __construct(
        public readonly string $kind,
        public readonly float $hours,
        public readonly ?string $source = null,
    ) {
    }
}
