<?php

namespace Tests\Unit\Services\Agent\Capabilities\Home;

use App\Contracts\Agent\Capabilities\HomeServiceInterface;
use App\Contracts\Agent\Plugins\PluginMetadataServiceInterface;
use App\Contracts\Agent\Wake\PresetWakerInterface;
use App\Models\AiPreset;
use App\Services\Agent\Capabilities\Home\DTO\EntityState;
use App\Services\Agent\Capabilities\Home\DTO\HomeSettings;
use App\Services\Agent\Capabilities\Home\Events\EventDetector;
use App\Services\Agent\Capabilities\Home\Events\HomeEventRouter;
use App\Services\Agent\Capabilities\Home\Events\HomePoller;
use App\Services\Agent\Capabilities\Home\Events\RouteReport;
use App\Services\Agent\Capabilities\Home\HomeException;
use Carbon\CarbonImmutable;
use Carbon\FactoryImmutable;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Mockery;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class HomePollerTest extends TestCase
{
    private AiPreset $preset;
    private $home;
    private $router;
    private $waker;
    private array $meta = [];
    private Repository $cache;
    private ?HomeSettings $settings;

    protected function setUp(): void
    {
        CarbonImmutable::setTestNow('2026-12-12T10:00:00+00:00');
        $this->preset = new AiPreset();
        $this->preset->forceFill(['id' => 3]);
        $this->cache    = new Repository(new ArrayStore());
        $this->settings = HomeSettings::fromConfig(['sensors' => 'door=binary_sensor.door']);
        $this->home     = Mockery::mock(HomeServiceInterface::class);
        $this->home->shouldReceive('settings')->andReturnUsing(fn () => $this->settings);
        $this->router = Mockery::mock(HomeEventRouter::class);
        $this->waker  = Mockery::mock(PresetWakerInterface::class);
        $this->waker->shouldReceive('retryPending')->andReturnFalse()->byDefault();
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        Mockery::close();
    }

    public function test_baseline_then_a_change_is_routed(): void
    {
        $this->home->shouldReceive('states')->andReturn(['binary_sensor.door' => $this->door('off', 100)])->once();
        $this->assertSame('baseline', $this->poller()->poll($this->preset)->status);

        $this->home->shouldReceive('states')->andReturn(['binary_sensor.door' => $this->door('on', 200)]);
        $this->router->shouldReceive('route')->once()
            ->withArgs(fn ($p, $s, $events) => count($events) === 1 && $events[0]->to === 'on')
            ->andReturn(new RouteReport(ambient: 1));

        $this->assertSame('routed', $this->poller()->poll($this->preset)->status);
        $this->assertSame(['on', 200], json_decode($this->meta['snapshot'], true)['binary_sensor.door']);
    }

    public function test_events_off_is_skipped_without_asking_the_hub(): void
    {
        $this->settings = HomeSettings::fromConfig(['sensors' => 'door=binary_sensor.door', 'events_mode' => 'off']);
        $this->home->shouldNotReceive('states');

        $this->assertSame('skipped', $this->poller()->poll($this->preset)->status);
    }

    public function test_unreachable_hub_backs_off_and_keeps_the_snapshot(): void
    {
        $this->meta['snapshot'] = json_encode(['binary_sensor.door' => ['off', 100]]);
        $this->home->shouldReceive('states')->once()->andThrow(new HomeException(HomeException::UNREACHABLE, 'down'));

        $this->assertSame('failed', $this->poller()->poll($this->preset)->status);
        $this->assertSame('skipped', $this->poller()->poll($this->preset)->status, 'backing off');
        $this->assertSame(['off', 100], json_decode($this->meta['snapshot'], true)['binary_sensor.door']);
    }

    public function test_a_deferred_wake_is_retried_on_every_pass(): void
    {
        $this->waker->shouldReceive('retryPending')->once()->with(3)->andReturnTrue();
        $this->home->shouldReceive('states')->andReturn([]);

        $this->assertSame('baseline', $this->poller()->poll($this->preset)->status);
    }

    public function test_not_configured(): void
    {
        $this->settings = null;

        $this->assertSame('skipped', $this->poller()->poll($this->preset)->status);
    }

    private function poller(): HomePoller
    {
        $meta = Mockery::mock(PluginMetadataServiceInterface::class);
        $meta->shouldReceive('get')->andReturnUsing(fn ($p, $plugin, $key) => $this->meta[$key] ?? null);
        $meta->shouldReceive('set')->andReturnUsing(function ($p, $plugin, $key, $v) { $this->meta[$key] = $v; return true; });
        $meta->shouldReceive('remove')->andReturnUsing(function ($p, $plugin, $key) { unset($this->meta[$key]); return true; });

        return new HomePoller($this->home, new EventDetector(), $this->router, $this->waker, $meta, $this->cache,
            FactoryImmutable::getDefaultInstance(), new NullLogger());
    }

    private function door(string $state, int $changed): EntityState
    {
        return new EntityState('binary_sensor.door', $state, [], (new \DateTimeImmutable())->setTimestamp($changed));
    }
}
