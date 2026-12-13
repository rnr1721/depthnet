<?php

namespace Tests\Unit\Services\Agent;

use App\Contracts\Agent\AgentInterface;
use App\Contracts\Agent\AgentJobServiceInterface;
use App\Contracts\Agent\Models\PresetServiceInterface;
use App\Contracts\Chat\ChatStatusServiceInterface;
use App\Contracts\Settings\OptionsServiceInterface;
use App\Jobs\ProcessAgentThinking;
use App\Services\Agent\AgentJobService;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Mockery;
use Psr\Log\NullLogger;
use Tests\TestCase;

/**
 * A cycle that finds its preset locked must not be lost.
 *
 * Production case: the agent's own continuation ("Continue" after [agent turn])
 * is dispatched while the current cycle still holds the lock; another worker
 * picked it up first, failed the lock and returned — the agent stalled and the
 * status bar said "queued" forever.
 */
class AgentJobServiceDeferTest extends TestCase
{
    private const PRESET = 3;

    private $chatStatus;
    private $agent;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Bus::fake();

        $this->chatStatus = Mockery::mock(ChatStatusServiceInterface::class);
        $this->agent      = Mockery::mock(AgentInterface::class);
    }

    private function service(): AgentJobService
    {
        return new AgentJobService(
            Mockery::mock(OptionsServiceInterface::class),
            $this->chatStatus,
            Mockery::mock(PresetServiceInterface::class),
            $this->agent,
            Cache::store(),
            new NullLogger(),
        );
    }

    /** Another worker's cycle holds the preset. */
    private function holdLock(): void
    {
        $this->assertTrue(Cache::lock('task_lock_' . self::PRESET, 900)->get());
    }

    public function test_locked_single_mode_cycle_is_deferred_not_dropped(): void
    {
        $this->chatStatus->shouldReceive('getPresetStatus')->andReturnFalse();
        $this->agent->shouldNotReceive('think');
        $this->holdLock();

        $this->service()->processThinkingCycle(self::PRESET);

        Bus::assertDispatchedTimes(ProcessAgentThinking::class, 1);
        Bus::assertDispatched(ProcessAgentThinking::class, function (ProcessAgentThinking $job) {
            return $job->presetId === self::PRESET
                && $job->retryToken === null
                && $job->deferToken === Cache::get(AgentJobService::DEFER_TOKEN_PREFIX . self::PRESET)
                && $job->delay === 15
                && $job->queue === 'ai';
        });
    }

    public function test_only_one_deferred_cycle_per_preset(): void
    {
        $this->chatStatus->shouldReceive('getPresetStatus')->andReturnFalse();
        $this->holdLock();

        $service = $this->service();
        $service->processThinkingCycle(self::PRESET);
        $service->processThinkingCycle(self::PRESET);
        $service->processThinkingCycle(self::PRESET);

        Bus::assertDispatchedTimes(ProcessAgentThinking::class, 1);
    }

    public function test_loop_mode_does_not_defer(): void
    {
        // The running loop cycle schedules its own next cycle; a deferred job
        // would only add a duplicate one.
        $this->chatStatus->shouldReceive('getPresetStatus')->andReturnTrue();
        $this->holdLock();

        $this->service()->processThinkingCycle(self::PRESET);

        Bus::assertNotDispatched(ProcessAgentThinking::class);
    }

    public function test_deferred_job_consumes_its_token_and_runs(): void
    {
        Cache::put(AgentJobService::DEFER_TOKEN_PREFIX . self::PRESET, 'tok', 600);

        $service = Mockery::mock(AgentJobServiceInterface::class);
        $service->shouldReceive('processThinkingCycle')->once()->with(self::PRESET);

        (new ProcessAgentThinking(self::PRESET, null, 'tok'))->handle($service);

        // Consumed: if the preset is still locked, the service can defer again.
        $this->assertNull(Cache::get(AgentJobService::DEFER_TOKEN_PREFIX . self::PRESET));
    }

    public function test_stop_cancels_the_deferred_cycle(): void
    {
        $this->chatStatus->shouldReceive('getPresetStatus')->andReturnFalse();
        $this->holdLock();

        $service = $this->service();
        $service->processThinkingCycle(self::PRESET);

        $token = null;
        Bus::assertDispatched(ProcessAgentThinking::class, function (ProcessAgentThinking $job) use (&$token) {
            $token = $job->deferToken;
            return true;
        });

        $service->stop(self::PRESET);
        $this->assertNull(Cache::get(AgentJobService::DEFER_TOKEN_PREFIX . self::PRESET));

        $inner = Mockery::mock(AgentJobServiceInterface::class);
        $inner->shouldNotReceive('processThinkingCycle');

        (new ProcessAgentThinking(self::PRESET, null, $token))->handle($inner);
        $this->addToAssertionCount(1);
    }
}
