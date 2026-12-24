<?php

namespace App\Services\Agent\Capabilities\Home\Camera;

use App\Services\Agent\Capabilities\Home\DTO\CameraFrame;

/**
 * How waiting for the picture to stop went.
 *
 *   settled  two still frames in a row after motion, or no motion at all
 *            within the grace period (already there, at its limit, or the
 *            picture lags even more than that)
 *   blind    frames arrived but none could be decoded: "still" and "moving"
 *            could not be told apart at all — NOT a camera that kept moving
 */
final class SettleResult
{
    public function __construct(
        public readonly ?CameraFrame $frame,
        public readonly bool $settled,
        public readonly bool $moved,
        public readonly float $elapsed,
        public readonly bool $blind = false,
        public readonly bool $noFrames = false,
    ) {
    }
}
