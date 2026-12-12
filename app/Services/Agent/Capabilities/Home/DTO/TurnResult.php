<?php

namespace App\Services\Agent\Capabilities\Home\DTO;

use App\Services\Agent\Capabilities\Home\Camera\SettleResult;

final class TurnResult
{
    public function __construct(
        public readonly EntityRef $ref,
        public readonly TurnCommand $command,
        public readonly ?string $preset,          // the matched saved position
        public readonly SettleResult $settle,
        public readonly FrameCheck $frames,
        public readonly ?PtzState $before,
        public readonly ?PtzState $after,
        public readonly ?string $warning = null,  // e.g. the stop request failed
    ) {
    }

    /** The frame to show after the move, when one was taken. */
    public function frame(): ?CameraFrame
    {
        return $this->settle->frame;
    }
}
