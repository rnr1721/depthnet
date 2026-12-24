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
 *
 * The PICTURE can lag behind the motor by seconds: an unchanged view right
 * after a command does not mean the camera stayed. Hence a generous grace
 * period; cut short, the turn is reported as "no motion" and its real picture
 * surfaces during the next turn, as if that one had caused it.
 */
class SettleWaiter
{
    public const START_DELAY = 0.4;  // give the motor time to start
    public const POLL        = 0.3;  // fetching a frame itself takes a few hundred ms
    public const GRACE       = 6.0;  // no motion this long → probably where it should be
    public const STILL_FRAMES = 2;
    public const STILL_SECONDS = 1.5; // after motion: a snapshot can repeat mid-move

    public function __construct(
        protected FrameSignatureInterface $frames,
        protected SleeperInterface $sleeper,
        protected ClockInterface $clock,
        protected float $sameThreshold = 3.0,
    ) {
    }

    public function wait(HomeProviderInterface $home, string $entityId, ?CameraFrame $start, float $maxWait, float $grace = self::GRACE): SettleResult
    {
        $t0      = $this->now();
        $grace   = min($grace, $maxWait);
        $changed = $t0;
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
                            $moved   = true;
                            $still   = 0;
                            $changed = $this->now();
                        } else {
                            $still++;
                        }
                    }
                    $prevSig = $sig;
                }
            }

            $now     = $this->now();
            $elapsed = $now - $t0;
            $quiet   = $moved ? $now - $changed >= self::STILL_SECONDS : $elapsed >= $grace;

            if ($still >= self::STILL_FRAMES && $quiet) {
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
