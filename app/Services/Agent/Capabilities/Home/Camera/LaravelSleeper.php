<?php

namespace App\Services\Agent\Capabilities\Home\Camera;

use Illuminate\Support\Sleep;

final class LaravelSleeper implements SleeperInterface
{
    public function sleep(float $seconds): void
    {
        if ($seconds > 0) {
            Sleep::usleep((int) round($seconds * 1_000_000));
        }
    }
}
