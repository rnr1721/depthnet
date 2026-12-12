<?php

namespace App\Contracts\Agent\Capabilities;

/**
 * A tiny fingerprint of an image, to tell "the picture changed" from "the
 * picture is the same" without looking at it.
 *
 * null means the bytes could not be decoded here — NOT that the frame is
 * blank. Callers must treat it as "can't tell", never as "no motion".
 */
interface FrameSignatureInterface
{
    /**
     * @return int[]|null grayscale values of a fixed small grid, or null if undecodable
     */
    public function signature(string $bytes): ?array;

    /**
     * Mean absolute difference of two signatures, 0..255.
     *
     * @param int[] $a
     * @param int[] $b
     */
    public function diff(array $a, array $b): float;
}
