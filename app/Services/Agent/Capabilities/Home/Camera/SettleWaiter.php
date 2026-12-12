<?php

namespace App\Services\Agent\Capabilities\Home\Camera;

use App\Contracts\Agent\Capabilities\FrameSignatureInterface;
use App\Contracts\Agent\Capabilities\HomeProviderInterface;
use App\Services\Agent\Capabilities\Home\DTO\CameraFrame;
use App\Services\Agent\Capabilities\Home\HomeException;
use Psr\Clock\ClockInterface;

/**
 * Polls frames until the view stops changing, instead of a fixed pause: the
 * service call returns as soon as the command is SENT, the trip itself takes
 * as long as it takes.
 *
 * A failed fetch or an undecodable frame is never counted as "still": the
 * same old frame would look perfectly still.
 */
class SettleWaiter
{
    public const START_DELAY = 0.4;  // give the motor time to start
    public const POLL        = 0.3;  // fetching a frame itself takes a few hundred ms
    public const GRACE       = 2.5;  // no motion this long → it is where it should be
    public const STILL_FRAMES = 2;

    public function __construct(
        protected FrameSignatureInterface $frames,
        protected SleeperInterface $sleeper,
        protected ClockInterface $clock,
        protected float $sameThreshold = 3.0,
    ) {
    }

    public function wait(HomeProviderInterface $home, string $entityId, ?CameraFrame $start, float $maxWait): SettleResult
    {
        $t0      = $this->now();
        $prevSig = $start !== null ? $this->frames->signature($start->bytes) : null;
        $frame   = null;
        $moved   = false;
        $still   = 0;
        $decoded = $prevSig !== null;
        $fetched = $start !== null;

        $this->sleeper->sleep(self::START_DELAY);

        while (true) {
            try {
                $fresh = $home->cameraImage($entityId);
            } catch (HomeException) {
                $fresh = null;
            }

            if ($fresh !== null) {
                $frame   = $fresh;
                $fetched = true;
                $sig     = $this->frames->signature($fresh->bytes);

                if ($sig !== null) {
                    $decoded = true;
                    if ($prevSig !== null) {
                        if ($this->frames->diff($prevSig, $sig) >= $this->sameThreshold) {
                            $moved = true;
                            $still = 0;
                        } else {
                            $still++;
                        }
                    }
                    $prevSig = $sig;
                }
            }

            $elapsed = $this->now() - $t0;

            if ($still >= self::STILL_FRAMES && ($moved || $elapsed >= self::GRACE)) {
                return new SettleResult($frame, true, $moved, $elapsed);
            }

            if ($elapsed >= $maxWait) {
                return new SettleResult($frame, false, $moved, $elapsed, blind: $fetched && !$decoded, noFrames: !$fetched);
            }

            $this->sleeper->sleep(self::POLL);
        }
    }

    private function now(): float
    {
        return (float) $this->clock->now()->format('U.u');
    }
}
