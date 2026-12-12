<?php

namespace Tests\Unit\Services\Agent\Wake;

use App\Contracts\Agent\AgentJobServiceFactoryInterface;
use App\Contracts\Agent\AgentJobServiceInterface;
use App\Contracts\Chat\ChatStatusServiceInterface;
use App\Services\Agent\Wake\PresetWaker;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Mockery;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class PresetWakerTest extends TestCase
{
    private $jobs;
    private $job;
    private $status;
    private Repository $cache;

    protected function setUp(): void
    {
        $this->job    = Mockery::mock(AgentJobServiceInterface::class);
        $this->jobs   = Mockery::mock(AgentJobServiceFactoryInterface::class);
        $this->jobs->shouldReceive('make')->andReturn($this->job);
        $this->status = Mockery::mock(ChatStatusServiceInterface::class);
        $this->cache  = new Repository(new ArrayStore());
    }

    protected function tearDown(): void
    {
        Mockery::close();
    }

    public function test_running_loop_needs_no_wake(): void
    {
        $this->status->shouldReceive('getPresetStatus')->andReturnTrue();
        $this->job->shouldNotReceive('start');

        $this->assertFalse($this->waker()->wake(3));
    }

    public function test_idle_agent_is_started_in_single_mode(): void
    {
        $this->status->shouldReceive('getPresetStatus')->andReturnFalse();
        $this->job->shouldReceive('start')->once()->with(3, true)->andReturnTrue();

        $this->assertTrue($this->waker()->wake(3));
    }

    public function test_busy_agent_gets_the_wake_later(): void
    {
        $this->status->shouldReceive('getPresetStatus')->andReturnFalse();
        $this->job->shouldReceive('start')->once()->andReturnFalse();     // busy
        $waker = $this->waker();
        $this->assertFalse($waker->wake(3));

        $this->job->shouldReceive('isLocked')->andReturn(true, false);
        $this->assertFalse($waker->retryPending(3), 'still busy: keep the flag');

        $this->job->shouldReceive('start')->once()->andReturnTrue();
        $this->assertTrue($waker->retryPending(3));
        $this->assertFalse($waker->retryPending(3), 'done: flag cleared');
    }

    private function waker(): PresetWaker
    {
        return new PresetWaker($this->jobs, $this->status, $this->cache, new NullLogger());
    }
}
