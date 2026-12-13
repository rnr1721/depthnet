<?php

namespace Tests\Unit\Services\Agent\Plugins;

use App\Contracts\Agent\Capabilities\VisionServiceInterface;
use App\Contracts\Agent\PlaceholderServiceInterface;
use App\Contracts\Agent\ShortcodeScopeResolverServiceInterface;
use App\Models\AiPreset;
use App\Services\Agent\Capabilities\Home\Alerts\BatteryDetector;
use App\Services\Agent\Capabilities\Home\Alerts\DoubtDetector;
use App\Services\Agent\Capabilities\Home\Alerts\MissingEntityDetector;
use App\Services\Agent\Capabilities\Home\Alerts\OpenTooLongDetector;
use App\Services\Agent\Capabilities\Home\Alerts\UnavailableDetector;
use App\Services\Agent\Capabilities\Home\Camera\SettleWaiter;
use App\Services\Agent\Capabilities\Home\Format\HomeFormatter;
use App\Services\Agent\Capabilities\Home\History\HistoryAnalyzer;
use App\Services\Agent\Capabilities\Home\HomeException;
use App\Services\Agent\Capabilities\Home\HomeRegistry;
use App\Services\Agent\Capabilities\Home\HomeService;
use App\Services\Agent\Capabilities\Home\Memory\AckStore;
use App\Services\Agent\Capabilities\Home\Memory\DoubtEvaluator;
use App\Services\Agent\Capabilities\Home\Memory\ValueMemory;
use App\Services\Agent\Capabilities\Home\Ptz\ReolinkPtzResolver;
use App\Services\Agent\Capabilities\Vision\DTO\VisionResult;
use App\Services\Agent\Capabilities\Vision\NativeImageIntake;
use App\Services\Agent\Plugins\DTO\PluginExecutionContext;
use App\Services\Agent\Plugins\HomePlugin;
use Carbon\CarbonImmutable;
use Carbon\FactoryImmutable;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Mockery;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Tests\Unit\Services\Agent\Capabilities\Home\Support\ClockSleeper;
use Tests\Unit\Services\Agent\Capabilities\Home\Support\FakeHub;
use Tests\Unit\Services\Agent\Capabilities\Home\Support\FakeSignature;

/**
 * The plugin end to end over the real HomeService and HomeFormatter, with an
 * in-memory hub. Only vision and the native image store are mocked.
 */
class HomePluginTest extends TestCase
{
    private FakeHub $hub;
    private Repository $cache;
    private AiPreset $preset;
    private $native;
    private $vision;
    private bool $available = true;
    private ?\Closure $placeholder = null;

    protected function setUp(): void
    {
        CarbonImmutable::setTestNow('2026-12-12T10:00:00+00:00');
        $this->cache  = new Repository(new ArrayStore());
        $this->preset = new AiPreset();
        $this->preset->forceFill(['id' => 3, 'name' => 'Ada']);
        $this->native = Mockery::mock(NativeImageIntake::class);
        $this->vision = Mockery::mock(VisionServiceInterface::class);

        $this->hub = new FakeHub([
            'cameras'   => 'hall=camera.hall_fluent | covers=the door',
            'sensors'   => "temp=sensor.temp\ndoor=binary_sensor.door | closed/open",
            'batteries' => 'temp_battery=sensor.temp_battery',
        ]);
        $fresh = '2026-12-12T09:55:00+00:00';
        $this->hub->set('camera.hall_fluent', 'idle');
        $this->hub->set('sensor.temp', '21.5', ['unit_of_measurement' => '°C', 'device_class' => 'temperature'], '2026-12-12T09:00:00+00:00', $fresh);
        $this->hub->set('binary_sensor.door', 'off', [], '2026-12-12T08:00:00+00:00', $fresh);
        $this->hub->set('sensor.temp_battery', '80', ['device_class' => 'battery'], reported: $fresh);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        Mockery::close();
    }

    public function test_commands_are_the_same_as_the_local_plugin(): void
    {
        $methods = $this->plugin()->getAvailableMethods();
        sort($methods);

        $this->assertSame(['ack', 'alerts', 'events', 'history', 'list', 'look', 'state', 'turn'], $methods);
    }

    public function test_instructions_and_schema_name_the_presets_aliases(): void
    {
        $plugin = $this->plugin();

        $this->assertContains('Cameras: hall', $plugin->getInstructionsForContext($this->context()));
        $this->assertStringContainsString('Sensors: temp, door.', $plugin->getToolSchemaForContext($this->context())['description']);
        $this->assertContains('Cameras: see [home list]', $plugin->getInstructions());
    }

    public function test_state(): void
    {
        $text = $this->plugin()->state('door, temp', $this->context());

        $this->assertStringContainsString('door: closed', $text);
        $this->assertStringContainsString('temp: 21.5 °C', $text);
    }

    public function test_look_attaches_the_picture_with_native_vision(): void
    {
        $this->native->shouldReceive('capture')->once()->andReturn(['name' => 'hall 12:00:00.jpg']);
        $plugin = $this->plugin();

        $text = $plugin->look('Hall | is anyone there?', $this->context());

        $this->assertSame('📷 hall at 12:00:00 — attached to your next input as "hall 12:00:00.jpg".', $text);
        $this->assertArrayHasKey(NativeImageIntake::META_KEY, $plugin->getPluginExecutionMeta());
    }

    public function test_look_falls_back_to_a_description_with_the_question(): void
    {
        $this->native->shouldReceive('capture')->andReturnNull();
        $this->vision->shouldReceive('isAvailable')->andReturnTrue();
        $this->vision->shouldReceive('describeResult')->once()
            ->withArgs(fn ($img, $q) => $q === 'is anyone there?')
            ->andReturn(VisionResult::ok('An empty hall.'));

        $this->assertSame('📷 hall at 12:00:00: An empty hall.', $this->plugin()->look('hall | is anyone there?', $this->context()));
    }

    public function test_errors_are_thrown_for_the_executor(): void
    {
        try {
            $this->plugin()->look('kitchen', $this->context());
            $this->fail('expected an error');
        } catch (\RuntimeException $e) {
            $this->assertSame('Unknown camera "kitchen". Cameras: hall.', $e->getMessage());
            $this->assertInstanceOf(HomeException::class, $e->getPrevious());
        }
    }

    public function test_disabled_plugin_refuses(): void
    {
        $this->expectExceptionMessage('Home plugin is disabled.');

        $this->plugin()->state('', $this->context(enabled: false));
    }

    public function test_ack_lifecycle_through_commands(): void
    {
        $this->hub->set('sensor.temp_battery', '9', ['device_class' => 'battery']);
        $plugin = $this->plugin();

        $this->assertStringContainsString('temp_battery: battery 9%', $plugin->alerts('', $this->context()));

        $this->assertStringContainsString('acknowledged — until Mon 14.12 12:00 — "Saturday"', $plugin->ack('temp_battery | 2d | Saturday', $this->context()));
        $this->assertStringStartsWith("Nothing new.\nAcknowledged", $plugin->alerts('', $this->context()));
        $this->assertStringContainsString('temp_battery: until', $plugin->ack('', $this->context()));
        $this->assertStringContainsString('removed', $plugin->ack('temp_battery | off', $this->context()));
    }

    public function test_ack_with_an_unreadable_span(): void
    {
        $this->expectExceptionMessage('Say for how long');

        $this->plugin()->ack('temp | soon', $this->context());
    }

    public function test_history_defaults_to_24h(): void
    {
        $this->assertStringContainsString('temp — last 24h (HA history):', $this->plugin()->history('temp', $this->context()));
    }

    public function test_placeholder_is_a_heartbeat_when_fine_cached_and_loud_when_unchecked(): void
    {
        $plugin = $this->plugin();
        $plugin->registerShortcodes($this->context());

        // 10:00 UTC = 12:00 Kyiv: quiet is said, with when it was checked.
        $this->assertSame('Home: checked 12:00 — all quiet.', ($this->placeholder)());

        // Cached: a problem appearing within the minute is not seen yet…
        $this->hub->set('sensor.temp_battery', '9', ['device_class' => 'battery']);
        $this->assertSame('Home: checked 12:00 — all quiet.', ($this->placeholder)());

        // …but asking for alerts refreshes it.
        $plugin->alerts('', $this->context());
        $this->assertStringContainsString('battery 9%', ($this->placeholder)());

        // Unreachable: said out loud, never empty, never cached.
        $this->cache->flush();
        $this->hub->statesError = new HomeException(HomeException::UNREACHABLE, 'down');
        $this->assertStringContainsString('NOT checked', ($this->placeholder)());
        $this->hub->statesError = null;
        $this->assertStringContainsString('battery 9%', ($this->placeholder)());
    }

    public function test_events_since_last_look_then_nothing(): void
    {
        $log  = new \App\Services\Agent\Capabilities\Home\Events\EventLog($this->cache);
        $door = new \App\Services\Agent\Capabilities\Home\DTO\EntityRef('door', 'binary_sensor.door', 'closed', 'open');
        $log->append(3, [new \App\Services\Agent\Capabilities\Home\Events\HomeEvent($door, 'off', 'on', CarbonImmutable::now()->getTimestamp() - 60, route: 'ambient')]);
        $plugin = $this->plugin();

        $this->assertStringContainsString('- door: open at', $plugin->events('', $this->context()));
        $this->assertSame('Nothing happened since you last looked.', $plugin->events('', $this->context()));
        $this->assertStringContainsString('door: open', $plugin->events('6h', $this->context()), 'a window shows it again');
    }

    public function test_placeholder_says_not_checked_without_the_capability(): void
    {
        $this->available = false;
        $this->plugin()->registerShortcodes($this->context());

        $this->assertSame(
            'Home: NOT checked — Home Assistant is not configured (Capabilities → Home).',
            ($this->placeholder)(),
        );
    }

    public function test_placeholder_says_not_checked_when_the_plugin_is_off(): void
    {
        $this->plugin()->registerShortcodes($this->context(enabled: false));

        $this->assertSame('Home: NOT checked — the home plugin is off for this agent.', ($this->placeholder)());
    }

    public function test_turn_reports_and_attaches_the_new_view(): void
    {
        $this->hub->set('button.hall_ptz_stop', 'unknown');
        $this->hub->set('button.hall_guard_go_to', 'unknown');
        $this->hub->set('select.hall_ptz_preset', 'door', ['options' => ['door']]);
        $this->hub->frames = ['view:100', 'view:60', 'view:60', 'view:60'];
        $this->native->shouldReceive('capture')->once()->andReturn(['name' => 'hall.jpg']);

        $text = $this->plugin()->turn('hall | left 0.5', $this->context());

        $this->assertStringStartsWith('↻ hall: turned left for 0.5s.', $text);
        $this->assertStringContainsString('Settled after', $text);
        $this->assertStringContainsString('the camera moved', $text);
        $this->assertStringEndsWith('attached to your next input as "hall.jpg".', $text);
    }

    // -------------------------------------------------------------------------

    private function context(bool $enabled = true): PluginExecutionContext
    {
        return new PluginExecutionContext($this->preset, ['enabled' => $enabled], $enabled);
    }

    private function plugin(): HomePlugin
    {
        $registry = Mockery::mock(HomeRegistry::class);
        $registry->shouldReceive('isAvailableForPreset')->andReturnUsing(fn () => $this->available);
        $registry->shouldReceive('makeForPreset')->andReturn($this->hub);

        $clock   = FactoryImmutable::getDefaultInstance();
        $sig     = new FakeSignature();
        $sleeper = new ClockSleeper();
        $service = new HomeService(
            $registry,
            new DoubtEvaluator(new ValueMemory($this->cache, $clock), $clock),
            new AckStore($this->cache, $clock, new NullLogger()),
            new HistoryAnalyzer(),
            new ReolinkPtzResolver(),
            new SettleWaiter($sig, $sleeper, $clock),
            $sig,
            $sleeper,
            $clock,
            new NullLogger(),
            [new MissingEntityDetector(), new UnavailableDetector(), new BatteryDetector(), new DoubtDetector(), new OpenTooLongDetector()],
        );

        $placeholders = Mockery::mock(PlaceholderServiceInterface::class);
        $placeholders->shouldReceive('registerDynamic')->andReturnUsing(function ($name, $desc, $fn) use ($placeholders) {
            $this->placeholder = \Closure::fromCallable($fn);
            return $placeholders;
        });
        $scopes = Mockery::mock(ShortcodeScopeResolverServiceInterface::class);
        $scopes->shouldReceive('preset')->andReturn('preset:3');

        return new HomePlugin(
            $service,
            new HomeFormatter($clock, 'Europe/Kyiv'),
            $this->vision,
            $this->native,
            $placeholders,
            $scopes,
            $this->cache,
            new NullLogger(),
            new \App\Services\Agent\Capabilities\Home\Events\EventLog($this->cache),
            $clock,
        );
    }
}
