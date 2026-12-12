<?php

namespace App\Services\Agent\Capabilities\Home\DTO;

/**
 * Did the view change between two frames? The picture is the honest witness:
 * the position sensor right after a move says nothing.
 *
 *   diff null + reason 'no_frame'     a frame could not be fetched
 *   diff null + reason 'undecodable'  frames could not be decoded here
 */
final class FrameCheck
{
    public const SAME  = 3.0;   // below: same view
    public const MOVED = 8.0;   // above: the camera moved; between: say so

    public function __construct(
        public readonly ?float $diff,
        public readonly ?string $reason = null,
    ) {
    }
}
