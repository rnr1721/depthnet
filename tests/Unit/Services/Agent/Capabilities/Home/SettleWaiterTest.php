<?php

namespace Tests\Unit\Services\Agent\Capabilities\Home;

use App\Services\Agent\Capabilities\Home\Camera\SettleWaiter;
use App\Services\Agent\Capabilities\Home\DTO\CameraFrame;
use App\Services\Agent\Capabilities\Home\HomeException;
use Carbon\CarbonImmutable;
use Carbon\FactoryImmutable;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Services\Agent\Capabilities\Home\Support\ClockSleeper;
use Tests\Unit\Services\Agent\Capabilities\Home\Support\FakeHub;
use Tests\Unit\Services\Agent\Capabilities\Home\Support\FakeSignature;

class SettleWaiterTest extends TestCase
{
    protected function setUp(): void
    {
        CarbonImmutable::setTestNow('2026-12-12T10:00:00+00:00');
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
    }

    public function test_no_motion_at_all_settles_after_the_grace_period(): void
    {
        $r = $this->wait(['view:50'], start: 'view:50', max: 15);

        $this->assertTrue($r->settled);
        $this->assertFalse($r->moved);
        $this->assertGreaterThanOrEqual(SettleWaiter::GRACE, $r->elapsed);
        $this->assertLessThan(8.0, $r->elapsed, 'does not wait the full 15s for a camera that is already there');
    }

    public function test_a_repeated_frame_mid_move_is_not_the_end(): void
    {
        $r = $this->wait(['view:40', 'view:40', 'view:40', 'view:90'], start: 'view:0', max: 15);

        $this->assertTrue($r->settled);
        $this->assertSame('view:90', $r->frame->bytes);
    }

    public function test_keeps_moving_until_the_limit(): void
    {
        $frames = [];
        for ($i = 0; $i < 60; $i++) {
            $frames[] = 'view:' . ($i * 10 % 200);
        }

        $r = $this->wait($frames, start: 'view:0', max: 5);

        $this->assertFalse($r->settled);
        $this->assertTrue($r->moved);
        $this->assertFalse($r->blind);
    }

    public function test_no_frames_at_all(): void
    {
        $r = $this->wait([new HomeException(HomeException::UNREACHABLE, 'down')], start: null, max: 3);

        $this->assertFalse($r->settled);
        $this->assertTrue($r->noFrames);
        $this->assertNull($r->frame);
    }

    public function test_a_failed_fetch_is_not_counted_as_still(): void
    {
        $down = new HomeException(HomeException::UNREACHABLE, 'down');
        // Moving, then the hub stops answering: the last good frame must not
        // be compared with itself and taken for "stopped".
        $r = $this->wait(['view:100', $down, $down, $down, $down, $down, $down, $down, $down, $down, $down, $down, $down, $down, $down, $down, $down, $down, $down, $down],
            start: 'view:0', max: 5);

        $this->assertFalse($r->settled);
    }

    private function wait(array $frames, ?string $start, float $max)
    {
        $hub         = new FakeHub();
        $hub->frames = $frames;
        $startFrame  = $start !== null ? new CameraFrame($start, 'image/jpeg', new \DateTimeImmutable()) : null;

        return (new SettleWaiter(new FakeSignature(), new ClockSleeper(), FactoryImmutable::getDefaultInstance()))
            ->wait($hub, 'camera.x', $startFrame, $max);
    }
}
