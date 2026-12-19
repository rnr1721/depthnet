<?php

namespace Tests\Feature\Agent;

use App\Contracts\Agent\AgentJobServiceFactoryInterface;
use App\Contracts\Agent\AgentJobServiceInterface;
use App\Contracts\Chat\ChatStatusServiceInterface;
use App\Contracts\Chat\InputPoolServiceInterface;
use App\Jobs\HandoffAwaitTimeout;
use App\Models\AiPreset;
use App\Models\Message;
use App\Services\Agent\AgentMessageService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\Feature\Memory\Concerns\UsesMemorySandbox;
use Tests\TestCase;

/**
 * A handoff that awaits: the caller sleeps until the first delivery back wakes
 * it, or a timeout wakes it with a note. Nothing blocks a worker, so a target
 * handing off back (or a chain) can't deadlock.
 */
class HandoffAwaitTest extends TestCase
{
    use UsesMemorySandbox;

    private AiPreset $spawn;
    private array $started = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpMemorySandbox();
        Queue::fake();

        $id          = DB::table('ai_presets')->insertGetId(['name' => 'bench_subject']);
        $this->spawn = AiPreset::query()->findOrFail($id);

        $jobs = Mockery::mock(AgentJobServiceInterface::class);
        $jobs->shouldReceive('start')->andReturnUsing(function ($id) {
            $this->started[] = $id;
            return true;
        });
        $factory = Mockery::mock(AgentJobServiceFactoryInterface::class);
        $factory->shouldReceive('make')->andReturn($jobs);
        $this->app->instance(AgentJobServiceFactoryInterface::class, $factory);

        $status = Mockery::mock(ChatStatusServiceInterface::class);
        $status->shouldReceive('getPresetStatus')->andReturn(false);
        $this->app->instance(ChatStatusServiceInterface::class, $status);

        $pool = Mockery::mock(InputPoolServiceInterface::class);
        $pool->shouldReceive('isEnabled')->andReturn(false);
        $pool->shouldReceive('removeItem');
        $this->app->instance(InputPoolServiceInterface::class, $pool);
    }

    private function service(): AgentMessageService
    {
        return $this->app->make(AgentMessageService::class);
    }

    public function test_await_is_recorded_and_its_timeout_is_scheduled(): void
    {
        $this->service()->beginAwait($this->preset, $this->spawn, 300);

        $await = $this->service()->getAwait($this->preset->id);
        $this->assertSame($this->spawn->id, $await['target_id']);
        Queue::assertPushed(HandoffAwaitTimeout::class, fn ($job) => $job->presetId === $this->preset->id
            && $job->token === $await['token']);
    }

    public function test_the_reply_wakes_the_caller_even_when_sent_without_trigger(): void
    {
        $svc = $this->service();
        $svc->beginAwait($this->preset, $this->spawn, 300);

        // Auto reply-to delivers with triggerThinking=false (anti ping-pong).
        $svc->deliver($this->spawn, $this->preset, 'the record carries no date', false, false);

        $this->assertNull($svc->getAwait($this->preset->id));
        $this->assertSame([$this->preset->id], $this->started);
    }

    public function test_reply_without_await_keeps_the_old_quiet_behaviour(): void
    {
        $this->service()->deliver($this->spawn, $this->preset, 'late answer', false, false);

        $this->assertSame([], $this->started);
    }

    public function test_timeout_wakes_the_caller_with_a_note(): void
    {
        $svc = $this->service();
        $svc->beginAwait($this->preset, $this->spawn, 300);
        $token = $svc->getAwait($this->preset->id)['token'];

        $svc->expireAwait($this->preset->id, $token);

        $this->assertNull($svc->getAwait($this->preset->id));
        $this->assertSame([$this->preset->id], $this->started);
        $note = Message::query()->where('preset_id', $this->preset->id)->latest('id')->first();
        $this->assertStringContainsString('handoff to bench_subject: no reply after', $note->content);
    }

    public function test_a_stale_timeout_is_a_no_op(): void
    {
        $svc = $this->service();
        $svc->beginAwait($this->preset, $this->spawn, 300);
        $svc->deliver($this->spawn, $this->preset, 'answered in time', false, false);
        $this->started = [];

        $svc->expireAwait($this->preset->id, 'old-token');

        $this->assertSame([], $this->started);
        $this->assertSame(0, Message::query()->where('content', 'like', '%no reply after%')->count());
    }

    public function test_timeout_is_capped_below_the_reply_to_lifetime(): void
    {
        $this->service()->beginAwait($this->preset, $this->spawn, 99999);

        $await = $this->service()->getAwait($this->preset->id);
        $this->assertLessThanOrEqual(1140, $await['deadline'] - $await['since']);
    }
}
