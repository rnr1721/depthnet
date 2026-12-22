<?php

namespace Tests\Unit\Services\Agent\Compaction;

use App\Contracts\Agent\ContextModeResolverInterface;
use App\Contracts\Agent\Plugins\PluginMetadataServiceInterface;
use App\Models\AiPreset;
use App\Services\Agent\Agent;
use App\Services\Agent\ContextBuilder\CycleContextBuilder;
use Mockery;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * "Fold is near": armed once by Agent a few messages before the watchdog (work
 * mode only), shown once by CycleContextBuilder on a continuation turn.
 */
class FoldNoticeTest extends TestCase
{
    public array $meta = [];

    protected function tearDown(): void
    {
        Mockery::close();
    }

    private function metadata(): PluginMetadataServiceInterface
    {
        $m = Mockery::mock(PluginMetadataServiceInterface::class);
        $m->shouldReceive('get')->andReturnUsing(fn ($p, $ns, $k, $d = null) => $this->meta["{$ns}.{$k}"] ?? $d);
        $m->shouldReceive('set')->andReturnUsing(function ($p, $ns, $k, $v) { $this->meta["{$ns}.{$k}"] = $v; return true; });
        $m->shouldReceive('remove')->andReturnUsing(function ($p, $ns, $k) { unset($this->meta["{$ns}.{$k}"]); return true; });
        return $m;
    }

    private function preset(string $mode = 'tool_calls'): AiPreset
    {
        $p = new AiPreset();
        $p->forceFill(['id' => 7, 'agent_result_mode' => $mode]);
        return $p;
    }

    private function arm(bool $extended, int $remaining, string $mode = 'tool_calls'): void
    {
        $resolver = Mockery::mock(ContextModeResolverInterface::class);
        $resolver->shouldReceive('isExtended')->andReturn($extended);

        $ref   = new \ReflectionClass(Agent::class);
        $agent = $ref->newInstanceWithoutConstructor();
        foreach (['pluginMetadataService' => $this->metadata(), 'contextModeResolver' => $resolver, 'logger' => new NullLogger()] as $prop => $value) {
            $p = $ref->getProperty($prop);
            $p->setValue($agent, $value);
        }

        $ref->getMethod('maybeNoticeFold')->invoke($agent, $this->preset($mode), $remaining);
    }

    private function take(): ?string
    {
        $ref     = new \ReflectionClass(CycleContextBuilder::class);
        $builder = $ref->newInstanceWithoutConstructor();
        $ref->getProperty('pluginMetadata')->setValue($builder, $this->metadata());

        return $ref->getMethod('takeFoldNotice')->invoke($builder, $this->preset());
    }

    public function test_armed_in_work_mode_near_the_watchdog_and_shown_once(): void
    {
        $this->arm(true, 6);

        $notice = $this->take();
        $this->assertStringContainsString('folded in about 6 messages', $notice);
        $this->assertStringContainsString('write it to a note now', $notice);
        $this->assertStringContainsString('compact(method="execute", content="what to keep")', $notice);

        $this->assertNull($this->take(), 'shown only once');

        $this->arm(true, 3);
        $this->assertNull($this->take(), 'not re-armed in the same window');
    }

    public function test_tag_mode_hint_uses_tags(): void
    {
        $this->arm(true, 5, 'internal');

        $this->assertStringContainsString('[compact]what to keep[/compact]', $this->take());
    }

    public function test_not_armed_far_from_the_watchdog_or_in_normal_mode(): void
    {
        $this->arm(true, 30);
        $this->assertNull($this->take());

        $this->arm(false, 4);
        $this->assertNull($this->take());
    }

    public function test_after_a_fold_it_can_be_given_again(): void
    {
        $this->arm(true, 6);
        $this->take();

        // what CompactionService::clearFoldNotice does after the fold
        unset($this->meta['compaction.notice_given'], $this->meta['compaction.notice_pending']);

        $this->arm(true, 7);
        $this->assertStringContainsString('about 7 messages', $this->take());
    }
}
