<?php

namespace App\Services\Agent\Capabilities\Home\Alerts;

/**
 * A fact that needs attention, as data. Facts only ("open for 26h", "no report
 * for 26h"): connecting them is the agent's job. Wording is HomeFormatter's.
 *
 *   missing          entity not in the hub                 group
 *   unavailable      the hub has no value                  state
 *   stale / suspect  see Doubt                             doubt, value, unit
 *   open             a door/window open too long           label, hours
 *   battery_low      at or below the threshold             level
 *   battery_unknown  battery level is not a number         level
 */
final class Alert
{
    public const MISSING         = 'missing';
    public const UNAVAILABLE     = 'unavailable';
    public const STALE           = 'stale';
    public const SUSPECT         = 'suspect';
    public const OPEN            = 'open';
    public const BATTERY_LOW     = 'battery_low';
    public const BATTERY_UNKNOWN = 'battery_unknown';

    /** @param array<string, mixed> $data */
    public function __construct(
        public readonly string $alias,
        public readonly string $kind,
        public readonly array $data = [],
    ) {
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->data[$key] ?? $default;
    }
}
