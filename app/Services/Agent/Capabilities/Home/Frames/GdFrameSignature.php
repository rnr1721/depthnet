<?php

namespace App\Services\Agent\Capabilities\Home\Frames;

use App\Contracts\Agent\Capabilities\FrameSignatureInterface;

/**
 * 32×32 grayscale fingerprint through GD.
 *
 * Returns null — "can't tell" — when GD is missing or cannot read the format.
 * The classic cause: GD built without JPEG support (gd_info()['JPEG Support']),
 * where every camera frame silently fails to decode.
 */
final class GdFrameSignature implements FrameSignatureInterface
{
    public const SIZE = 32;

    public function signature(string $bytes): ?array
    {
        if ($bytes === '' || !function_exists('imagecreatefromstring')) {
            return null;
        }

        $src = @imagecreatefromstring($bytes);
        if ($src === false) {
            return null;
        }

        $small = imagecreatetruecolor(self::SIZE, self::SIZE);
        imagecopyresampled($small, $src, 0, 0, 0, 0, self::SIZE, self::SIZE, imagesx($src), imagesy($src));

        $sig = [];
        for ($y = 0; $y < self::SIZE; $y++) {
            for ($x = 0; $x < self::SIZE; $x++) {
                $c     = imagecolorat($small, $x, $y);
                $sig[] = (int) round(0.299 * (($c >> 16) & 0xFF) + 0.587 * (($c >> 8) & 0xFF) + 0.114 * ($c & 0xFF));
            }
        }

        imagedestroy($src);
        imagedestroy($small);

        return $sig;
    }

    public function diff(array $a, array $b): float
    {
        $n = min(count($a), count($b));
        if ($n === 0) {
            return 0.0;
        }

        $sum = 0;
        for ($i = 0; $i < $n; $i++) {
            $sum += abs($a[$i] - $b[$i]);
        }

        return $sum / $n;
    }
}
