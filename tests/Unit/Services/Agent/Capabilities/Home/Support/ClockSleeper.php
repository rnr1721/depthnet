<?php

namespace Tests\Unit\Services\Agent\Capabilities\Home\Support;

use App\Services\Agent\Capabilities\Home\Camera\SleeperInterface;
use Carbon\CarbonImmutable;

/** Sleeping moves the test clock instead of waiting. */
final class ClockSleeper implements SleeperInterface
{
    public float $slept = 0.0;

    public function sleep(float $seconds): void
    {
        $this->slept += $seconds;
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addMicroseconds((int) round($seconds * 1_000_000)));
    }
}
