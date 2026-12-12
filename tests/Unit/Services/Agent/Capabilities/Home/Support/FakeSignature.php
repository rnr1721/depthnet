<?php

namespace Tests\Unit\Services\Agent\Capabilities\Home\Support;

use App\Contracts\Agent\Capabilities\FrameSignatureInterface;

/**
 * Frames are strings like "view:40": the number is the brightness of a flat
 * picture, so diff = |a - b|. "garbage" does not decode.
 */
final class FakeSignature implements FrameSignatureInterface
{
    public function signature(string $bytes): ?array
    {
        return preg_match('/^view:(\d+)$/', $bytes, $m) ? [(int) $m[1]] : null;
    }

    public function diff(array $a, array $b): float
    {
        return (float) abs($a[0] - $b[0]);
    }
}
