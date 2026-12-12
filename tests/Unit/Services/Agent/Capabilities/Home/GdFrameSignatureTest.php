<?php

namespace Tests\Unit\Services\Agent\Capabilities\Home;

use App\Services\Agent\Capabilities\Home\Frames\GdFrameSignature;
use PHPUnit\Framework\TestCase;

class GdFrameSignatureTest extends TestCase
{
    protected function setUp(): void
    {
        if (!function_exists('imagejpeg') || !(gd_info()['JPEG Support'] ?? false)) {
            $this->markTestSkipped('GD without JPEG support — exactly the case the tester reports.');
        }
    }

    public function test_same_picture_is_same_different_is_different(): void
    {
        $sig  = new GdFrameSignature();
        $dark = $sig->signature($this->jpeg(20));
        $lite = $sig->signature($this->jpeg(220));

        $this->assertCount(32 * 32, $dark);
        $this->assertLessThan(3.0, $sig->diff($dark, $sig->signature($this->jpeg(20))));
        $this->assertGreaterThan(100.0, $sig->diff($dark, $lite));
    }

    public function test_garbage_is_null_not_blank(): void
    {
        $this->assertNull((new GdFrameSignature())->signature('definitely not a jpeg'));
        $this->assertNull((new GdFrameSignature())->signature(''));
    }

    private function jpeg(int $gray): string
    {
        $im = imagecreatetruecolor(64, 48);
        imagefill($im, 0, 0, imagecolorallocate($im, $gray, $gray, $gray));
        ob_start();
        imagejpeg($im);
        imagedestroy($im);

        return (string) ob_get_clean();
    }
}
