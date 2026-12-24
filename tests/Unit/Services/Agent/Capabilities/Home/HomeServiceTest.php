<?php

namespace Tests\Unit\Services\Agent\Capabilities\Home;

use App\Models\AiPreset;
use App\Services\Agent\Capabilities\Home\Alerts\Alert;
use App\Services\Agent\Capabilities\Home\Alerts\BatteryDetector;
use App\Services\Agent\Capabilities\Home\Alerts\DoubtDetector;
use App\Services\Agent\Capabilities\Home\Alerts\MissingEntityDetector;
use App\Services\Agent\Capabilities\Home\Alerts\OpenTooLongDetector;
use App\Services\Agent\Capabilities\Home\Alerts\UnavailableDetector;
use App\Services\Agent\Capabilities\Home\Camera\SettleWaiter;
use App\Services\Agent\Capabilities\Home\DTO\Doubt;
use App\Services\Agent\Capabilities\Home\DTO\TurnCommand;
use App\Services\Agent\Capabilities\Home\History\HistoryAnalyzer;
use App\Services\Agent\Capabilities\Home\HomeException;
use App\Services\Agent\Capabilities\Home\HomeRegistry;
use App\Services\Agent\Capabilities\Home\HomeService;
use App\Services\Agent\Capabilities\Home\Memory\AckStore;
use App\Services\Agent\Capabilities\Home\Memory\DoubtEvaluator;
use App\Services\Agent\Capabilities\Home\Memory\ValueMemory;
use App\Services\Agent\Capabilities\Home\Ptz\ReolinkPtzResolver;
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
 * HomeService against an in-memory hub. Built by hand, without the
 * container: every collaborator is injected.
 */
class HomeServiceTest extends TestCase
{
    private const NOW = '2026-12-12T10:00:00+00:00';

    private FakeHub $hub;
    private Repository $cache;
    private ClockSleeper $sleeper;
    private AiPreset $preset;

    protected function setUp(): void
    {
        CarbonImmutable::setTestNow(self::NOW);
        $this->cache   = new Repository(new ArrayStore());
        $this->sleeper = new ClockSleeper();
        $this->preset  = new AiPreset();
        $this->preset->forceFill(['id' => 3, 'name' => 'Ada']);
        $this->hub = new FakeHub([
            'cameras'          => 'hall=camera.hall_fluent | covers=the door',
            'sensors'          => "temp=sensor.temp\ndoor=binary_sensor.door | closed/open\nmotion=binary_sensor.motion",
            'batteries'        => 'temp_battery=sensor.temp_battery',
            'stale_hours'      => 6,
            'open_alert_hours' => 1,
        ]);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        Mockery::close();
    }

    // ── Alerts ───────────────────────────────────────────────────────────────

    public function test_quiet_house(): void
    {
        $this->healthy();

        $r = $this->service()->alerts($this->preset);

        $this->assertTrue($r->isQuiet(), json_encode(array_map(fn ($a) => $a->kind, $r->active)));
    }

    public function test_each_kind_of_problem(): void
    {
        $this->healthy();
        unset($this->hub->states['binary_sensor.motion']);                                      // renamed in HA
        $this->hub->set('binary_sensor.door', 'on', [], '2026-12-12T07:00:00+00:00');          // open 3h
        $this->hub->set('sensor.temp_battery', '9', ['device_class' => 'battery'], reported: '2026-12-12T09:00:00+00:00');

        $kinds = $this->kinds($this->service()->alerts($this->preset)->active);

        $this->assertSame(['door' => Alert::OPEN, 'motion' => Alert::MISSING, 'temp_battery' => Alert::BATTERY_LOW], $kinds);
    }

    public function test_door_open_less_than_the_limit_is_fine(): void
    {
        $this->healthy();
        $this->hub->set('binary_sensor.door', 'on', [], '2026-12-12T09:30:00+00:00');

        $this->assertArrayNotHasKey('door', $this->kinds($this->service()->alerts($this->preset)->active));
    }

    public function test_motion_detected_for_hours_is_not_an_open_door(): void
    {
        $this->healthy();
        $this->hub->set('binary_sensor.motion', 'on', ['device_class' => 'motion'], '2026-12-11T10:00:00+00:00');

        $this->assertArrayNotHasKey('motion', $this->kinds($this->service()->alerts($this->preset)->active));
    }

    public function test_silent_sensor_is_stale_even_with_a_fresh_last_changed(): void
    {
        $this->healthy();
        // HA resets last_changed on reconnect; last_reported is the honest signal.
        $this->hub->set('sensor.temp', '21.5', ['unit_of_measurement' => '°C', 'device_class' => 'temperature'],
            changed: '2026-12-12T09:50:00+00:00', reported: '2026-12-11T20:00:00+00:00');

        $alerts = $this->service()->alerts($this->preset)->active;

        $this->assertSame(Alert::STALE, $alerts[0]->kind);
        $this->assertEqualsWithDelta(14.0, $alerts[0]->get('doubt')->hours, 0.01);
    }

    public function test_frozen_temperature_becomes_suspect_from_our_own_memory(): void
    {
        $this->healthy();
        $service = $this->service();

        // First sight seeds the memory from HA's last_changed (1h ago).
        $service->alerts($this->preset);

        // 7 hours later: still 21.5, still reporting.
        CarbonImmutable::setTestNow('2026-12-12T17:00:00+00:00');
        $this->hub->set('sensor.temp', '21.5', ['unit_of_measurement' => '°C', 'device_class' => 'temperature'],
            changed: '2026-12-12T09:00:00+00:00', reported: '2026-12-12T16:59:00+00:00');
        $this->hub->set('sensor.temp_battery', '80', ['device_class' => 'battery'], reported: '2026-12-12T16:59:00+00:00');

        $alerts = $service->alerts($this->preset)->active;

        $this->assertSame(Alert::SUSPECT, $alerts[0]->kind);
        $this->assertSame('ha', $alerts[0]->get('doubt')->source);
    }

    public function test_unavailable_wins_over_everything_else_for_a_sensor(): void
    {
        $this->healthy();
        $this->hub->set('sensor.temp', 'unavailable');

        $this->assertSame(['temp' => Alert::UNAVAILABLE], $this->kinds($this->service()->alerts($this->preset)->active));
    }

    public function test_battery_unknown_is_not_fine(): void
    {
        $this->healthy();
        $this->hub->set('sensor.temp_battery', 'unknown');

        $this->assertSame(['temp_battery' => Alert::BATTERY_UNKNOWN], $this->kinds($this->service()->alerts($this->preset)->active));
    }

    // ── Acknowledgements ─────────────────────────────────────────────────────

    public function test_ack_quiets_then_clears_itself_when_the_problem_is_gone(): void
    {
        $this->healthy();
        $this->hub->set('sensor.temp_battery', '9', ['device_class' => 'battery']);
        $service = $this->service();

        $ack = $service->acknowledge($this->preset, 'TEMP_battery', 2 * 86400, 'Женя поменяет в субботу');
        $this->assertSame('temp_battery', $ack->alias);

        $r = $service->alerts($this->preset);
        $this->assertSame([], $r->active);
        $this->assertSame('temp_battery', $r->acknowledged[0]['ack']->alias);

        // Battery replaced: the problem is gone, so is the ack.
        $this->hub->set('sensor.temp_battery', '100', ['device_class' => 'battery']);
        $this->assertTrue($service->alerts($this->preset)->isQuiet());
        $this->assertSame([], $service->acknowledgements($this->preset));

        // A NEW low battery is loud — not pre-silenced.
        $this->hub->set('sensor.temp_battery', '5', ['device_class' => 'battery']);
        $this->assertCount(1, $service->alerts($this->preset)->active);
    }

    public function test_ack_runs_out(): void
    {
        $this->healthy();
        $this->hub->set('sensor.temp_battery', '9', ['device_class' => 'battery']);
        $service = $this->service();
        $service->acknowledge($this->preset, 'temp_battery', 3600);

        CarbonImmutable::setTestNow('2026-12-12T11:00:01+00:00');

        $this->assertCount(1, $service->alerts($this->preset)->active);
    }

    public function test_ack_validates_alias_and_span(): void
    {
        $this->assertSame(HomeException::USAGE, $this->catch(fn () => $this->service()->acknowledge($this->preset, 'hall', 3600))->reason);
        $this->assertSame(HomeException::USAGE, $this->catch(fn () => $this->service()->acknowledge($this->preset, 'temp', 15 * 86400))->reason);
        $this->assertFalse($this->service()->unacknowledge($this->preset, 'temp'));
    }

    public function test_acks_use_the_local_plugin_cache_key(): void
    {
        $this->service()->acknowledge($this->preset, 'temp', 3600);

        $this->assertArrayHasKey('temp', $this->cache->get('home_acks_3'));
    }

    // ── Readings & history ───────────────────────────────────────────────────

    public function test_readings_keep_order_and_list_unknown_aliases(): void
    {
        $this->healthy();

        $r = $this->service()->readings($this->preset, ['door', 'nope', 'temp', 'temp']);

        $this->assertSame(['door', 'temp'], array_map(fn ($x) => $x->ref->alias, $r->readings));
        $this->assertSame(['nope'], $r->unknown);
    }

    public function test_readings_default_to_all_sensors_not_batteries(): void
    {
        $this->healthy();

        $this->assertSame(['temp', 'door', 'motion'], array_map(fn ($x) => $x->ref->alias, $this->service()->readings($this->preset)->readings));
    }

    public function test_history_validates_the_request(): void
    {
        $s = $this->service();

        $this->assertStringContainsString('say which', $this->catch(fn () => $s->history($this->preset, [], 24))->getMessage());
        $this->assertStringContainsString('unknown sensor "x"', $this->catch(fn () => $s->history($this->preset, ['x'], 24))->getMessage());
        $this->assertStringContainsString('window', $this->catch(fn () => $s->history($this->preset, ['temp'], 0.5))->getMessage());
        $this->assertStringContainsString('at most 5', $this->catch(fn () => $s->history($this->preset, ['a', 'b', 'c', 'd', 'e', 'f'], 24))->getMessage());
    }

    public function test_history_summarises_each_alias_and_adds_now(): void
    {
        $this->healthy();
        $this->hub->history['sensor.temp'] = [
            new \App\Services\Agent\Capabilities\Home\DTO\EntityState('sensor.temp', '20', ['unit_of_measurement' => '°C'], new \DateTimeImmutable('2026-12-11T10:00:00+00:00')),
            new \App\Services\Agent\Capabilities\Home\DTO\EntityState('sensor.temp', '23.5', [], new \DateTimeImmutable('2026-12-12T02:00:00+00:00')),
        ];

        $r = $this->service()->history($this->preset, ['temp', 'door'], 24);

        $this->assertSame('step', $r->summaries[0]->numeric['verdict']->kind);
        $this->assertSame('empty', $r->summaries[1]->status);
        $this->assertSame(['temp', 'door'], array_map(fn ($x) => $x->ref->alias, $r->now->readings));
    }

    // ── Cameras ──────────────────────────────────────────────────────────────

    public function test_cameras_list_ptz_presets_and_position_age(): void
    {
        $this->ptz();

        $cam = $this->service()->cameras($this->preset)->cameras[0];

        $this->assertSame('the door', $cam->ref->covers);
        $this->assertSame(['door', 'window'], $cam->ptz->presets);
        $this->assertSame(120, $cam->ptz->pan);
        $this->assertEqualsWithDelta(30.0, $cam->ptz->panAge, 0.01);
    }

    public function test_position_age_is_the_last_report_not_the_last_change(): void
    {
        $this->ptz();
        // Not turned for a day, but HA polled it 4 minutes ago.
        $this->hub->set('sensor.hall_ptz_pan_position', '3137', [],
            changed: '2026-12-11T11:00:00+00:00', reported: '2026-12-12T09:56:00+00:00', updated: '2026-12-11T11:00:00+00:00');

        $this->assertEqualsWithDelta(4.0, $this->service()->cameras($this->preset)->cameras[0]->ptz->panAge, 0.01);
    }

    public function test_a_stuck_tilt_does_not_hide_a_fresh_pan(): void
    {
        $this->ptz();
        $this->hub->set('sensor.hall_ptz_pan_position', '5183', [], reported: '2026-12-12T09:59:00+00:00');
        $this->hub->set('sensor.hall_ptz_tilt_position', '750', [], reported: '2026-12-10T02:00:00+00:00');

        $ptz = $this->service()->cameras($this->preset)->cameras[0]->ptz;

        $this->assertEqualsWithDelta(1.0, $ptz->panAge, 0.01);
        $this->assertEqualsWithDelta(56 * 60, $ptz->tiltAge, 0.01);
    }

    public function test_a_lagging_picture_belongs_to_the_turn_that_caused_it(): void
    {
        $this->ptz();
        // The old view keeps coming for about four seconds after the stop.
        $this->hub->frames = [...array_fill(0, 14, 'view:100'), 'view:60'];

        $r = $this->service()->turn($this->preset, 'hall', 'right 3');

        $this->assertTrue($r->settle->moved);
        $this->assertTrue($r->settle->settled);
        $this->assertSame('view:60', $r->frame()->bytes);
    }

    public function test_cameras_without_ptz_entities_cannot_turn(): void
    {
        $this->healthy();

        $this->assertNull($this->service()->cameras($this->preset)->cameras[0]->ptz);
    }

    public function test_unreachable_hub_still_lists_cameras(): void
    {
        $this->hub->statesError = new HomeException(HomeException::UNREACHABLE, 'Home Assistant is unreachable');

        $r = $this->service()->cameras($this->preset);

        $this->assertSame('hall', $r->cameras[0]->ref->alias);
        $this->assertSame('Home Assistant is unreachable', $r->error);
    }

    public function test_nudge_always_stops_and_waits_for_the_picture(): void
    {
        $this->ptz();
        $this->hub->frames = ['view:100', 'view:60', 'view:60', 'view:60'];

        $r = $this->service()->turn($this->preset, 'hall', 'left 0.7');

        $this->assertSame(['button.hall_ptz_left', 'button.hall_ptz_stop'], $this->hub->touched());
        $this->assertSame(TurnCommand::NUDGE, $r->command->kind);
        $this->assertSame(0.7, $r->command->seconds);
        $this->assertTrue($r->settle->settled);
        $this->assertTrue($r->settle->moved);
        $this->assertSame(40.0, $r->frames->diff);
        $this->assertNull($r->warning);
    }

    public function test_nudge_is_clamped_to_the_configured_maximum(): void
    {
        $this->ptz();
        $this->hub->config['max_turn_seconds'] = 1;

        $this->assertSame(1.0, $this->service()->turn($this->preset, 'hall', 'right 30')->command->seconds);
    }

    public function test_failed_stop_is_retried_once_then_warned(): void
    {
        $this->ptz();
        $this->hub->failPress = ['button.hall_ptz_stop' => 2];

        $r = $this->service()->turn($this->preset, 'hall', 'up');

        $this->assertSame(['button.hall_ptz_up', 'button.hall_ptz_stop', 'button.hall_ptz_stop'], $this->hub->touched());
        $this->assertStringContainsString('may still be moving', $r->warning);
    }

    public function test_failed_start_still_tries_to_stop(): void
    {
        $this->ptz();
        $this->hub->failPress = ['button.hall_ptz_left' => 1];

        $e = $this->catch(fn () => $this->service()->turn($this->preset, 'hall', 'left'));

        $this->assertStringContainsString('could not turn the camera left', $e->getMessage());
        $this->assertSame(['button.hall_ptz_left', 'button.hall_ptz_stop'], $this->hub->touched());
    }

    public function test_preset_is_matched_case_insensitively(): void
    {
        $this->ptz();

        $r = $this->service()->turn($this->preset, 'hall', 'WINDOW');

        $this->assertSame('window', $r->preset);
        $this->assertSame(['select', 'select_option', ['entity_id' => 'select.hall_ptz_preset', 'option' => 'window']], $this->hub->calls[0]);
    }

    public function test_unknown_preset_lists_the_known_ones(): void
    {
        $this->ptz();

        $e = $this->catch(fn () => $this->service()->turn($this->preset, 'hall', 'kitchen'));

        $this->assertStringContainsString('or: door, window', $e->getMessage());
        $this->assertSame([], $this->hub->calls, 'nothing moved');
    }

    public function test_turn_disabled(): void
    {
        $this->ptz();
        $this->hub->config['allow_turn'] = false;

        $this->assertStringContainsString('disabled', $this->catch(fn () => $this->service()->turn($this->preset, 'hall', 'home'))->getMessage());
    }

    public function test_home_waits_up_to_the_settle_limit_and_says_blind_when_frames_do_not_decode(): void
    {
        $this->ptz();
        $this->hub->config['max_settle_seconds'] = 5;
        $this->hub->frames = ['garbage'];

        $r = $this->service()->turn($this->preset, 'hall', 'home');

        $this->assertSame('button.hall_guard_go_to', $this->hub->touched()[0]);
        $this->assertFalse($r->settle->settled);
        $this->assertTrue($r->settle->blind, 'undecodable frames are "cannot tell", not "still moving"');
        $this->assertGreaterThanOrEqual(5.0, $r->settle->elapsed);
        $this->assertSame('undecodable', $r->frames->reason);
    }

    public function test_snapshot_unknown_camera(): void
    {
        $this->assertStringContainsString('Cameras: hall', $this->catch(fn () => $this->service()->snapshot($this->preset, 'kitchen'))->getMessage());
    }

    public function test_not_configured(): void
    {
        $registry = Mockery::mock(HomeRegistry::class);
        $registry->shouldReceive('isAvailableForPreset')->andReturnFalse();

        $e = $this->catch(fn () => $this->service($registry)->readings($this->preset));

        $this->assertSame(HomeException::NOT_CONFIGURED, $e->reason);
    }

    // -------------------------------------------------------------------------

    private function healthy(): void
    {
        $fresh = '2026-12-12T09:55:00+00:00';
        $this->hub->set('camera.hall_fluent', 'idle');
        $this->hub->set('sensor.temp', '21.5', ['unit_of_measurement' => '°C', 'device_class' => 'temperature'],
            changed: '2026-12-12T09:00:00+00:00', reported: $fresh);
        $this->hub->set('binary_sensor.door', 'off', [], '2026-12-12T08:00:00+00:00', $fresh);
        $this->hub->set('binary_sensor.motion', 'off', ['device_class' => 'motion'], '2026-12-12T08:00:00+00:00', $fresh);
        $this->hub->set('sensor.temp_battery', '80', ['device_class' => 'battery', 'unit_of_measurement' => '%'], reported: $fresh);
    }

    private function ptz(): void
    {
        $this->healthy();
        $this->hub->set('button.hall_ptz_stop', 'unknown');
        $this->hub->set('button.hall_guard_go_to', 'unknown');
        $this->hub->set('select.hall_ptz_preset', 'door', ['options' => ['door', 'window', '']]);
        $this->hub->set('sensor.hall_ptz_pan_position', '120', [], updated: '2026-12-12T09:30:00+00:00');
        $this->hub->frames = ['view:50'];
    }

    private function service($registry = null): HomeService
    {
        if ($registry === null) {
            $registry = Mockery::mock(HomeRegistry::class);
            $registry->shouldReceive('isAvailableForPreset')->andReturnTrue();
            $registry->shouldReceive('makeForPreset')->andReturn($this->hub);
        }

        $clock = FactoryImmutable::getDefaultInstance();
        $sig   = new FakeSignature();

        return new HomeService(
            $registry,
            new DoubtEvaluator(new ValueMemory($this->cache, $clock), $clock),
            new AckStore($this->cache, $clock, new NullLogger()),
            new HistoryAnalyzer(),
            new ReolinkPtzResolver(),
            new SettleWaiter($sig, $this->sleeper, $clock),
            $sig,
            $this->sleeper,
            $clock,
            new NullLogger(),
            [new MissingEntityDetector(), new UnavailableDetector(), new BatteryDetector(), new DoubtDetector(), new OpenTooLongDetector()],
        );
    }

    /** @return array<string, string> alias => kind, sorted by alias */
    private function kinds(array $alerts): array
    {
        $out = [];
        foreach ($alerts as $a) {
            $out[$a->alias] = $a->kind;
        }
        ksort($out);

        return $out;
    }

    private function catch(callable $fn): HomeException
    {
        try {
            $fn();
        } catch (HomeException $e) {
            return $e;
        }
        $this->fail('Expected HomeException');
    }
}
