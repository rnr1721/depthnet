<?php

namespace App\Services\Agent\Capabilities\Home\Memory;

use App\Services\Agent\Capabilities\Home\DTO\Doubt;
use App\Services\Agent\Capabilities\Home\DTO\EntityState;
use Psr\Clock\ClockInterface;

/**
 * Can this number be trusted? Only numeric sensor.* entities are judged: a
 * door contact or a motion sensor may legitimately stay unchanged for days.
 */
class DoubtEvaluator
{
    /** Units that mean "a continuous measurement" when the device class is missing. */
    private const CONTINUOUS_UNITS = ['°C', '°F', '%'];

    public function __construct(
        protected ValueMemory $memory,
        protected ClockInterface $clock,
    ) {
    }

    public function evaluate(string $scope, EntityState $state, float $thresholdHours): ?Doubt
    {
        if ($state->domain() !== 'sensor' || $state->numeric() === null) {
            return null;
        }

        // Keep the memory current even when the check is off.
        $held = $this->memory->heldSince($scope, $state);

        if ($thresholdHours <= 0) {
            return null;
        }

        // last_reported (HA 2024.3+) moves even when the value repeats.
        $seen = $state->lastReported ?? $state->lastUpdated;
        if ($seen !== null) {
            $silent = max(0, $this->clock->now()->getTimestamp() - $seen->getTimestamp()) / 3600;
            if ($silent >= $thresholdHours) {
                return new Doubt(Doubt::STALE, $silent);
            }
        }

        $class      = $state->deviceClass();
        $continuous = in_array($class, ['temperature', 'humidity'], true)
            || ($class !== 'battery' && in_array($state->unit(), self::CONTINUOUS_UNITS, true));

        if ($continuous && $held['hours'] >= $thresholdHours) {
            return new Doubt(Doubt::SUSPECT, $held['hours'], $held['source']);
        }

        return null;
    }
}
