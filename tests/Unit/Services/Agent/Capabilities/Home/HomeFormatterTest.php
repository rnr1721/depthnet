<?php

namespace Tests\Unit\Services\Agent\Capabilities\Home;

use App\Services\Agent\Capabilities\Home\Alerts\Alert;
use App\Services\Agent\Capabilities\Home\Camera\SettleResult;
use App\Services\Agent\Capabilities\Home\DTO\Ack;
use App\Services\Agent\Capabilities\Home\DTO\AlertReport;
use App\Services\Agent\Capabilities\Home\DTO\Doubt;
use App\Services\Agent\Capabilities\Home\DTO\EntityRef;
use App\Services\Agent\Capabilities\Home\DTO\EntityState;
use App\Services\Agent\Capabilities\Home\DTO\FrameCheck;
use App\Services\Agent\Capabilities\Home\DTO\PtzState;
use App\Services\Agent\Capabilities\Home\DTO\Reading;
use App\Services\Agent\Capabilities\Home\Format\HomeFormatter;
use Carbon\CarbonImmutable;
use Carbon\FactoryImmutable;
use PHPUnit\Framework\TestCase;

/**
 * The sentences that carry the honesty rules: age with every value, unknown
 * said out loud, "can't tell" never dressed up as an answer.
 */
class HomeFormatterTest extends TestCase
{
    private HomeFormatter $f;

    protected function setUp(): void
    {
        CarbonImmutable::setTestNow('2026-12-12T10:00:00+00:00');
        $this->f = new HomeFormatter(FactoryImmutable::getDefaultInstance(), 'Europe/Kyiv');
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
    }

    public function test_reading_has_its_age_and_label(): void
    {
        $r = new Reading(
            new EntityRef('door', 'binary_sensor.door', 'закрыто', 'открыто'),
            new EntityState('binary_sensor.door', 'on', ['friendly_name' => 'Front door'], new \DateTimeImmutable('2026-12-12T07:00:00+00:00')),
        );

        $this->assertSame('открыто (Front door, changed 3 hours ago)', $this->f->reading($r));
    }

    public function test_relative_time_is_english_whatever_the_app_locale(): void
    {
        $previous = \Carbon\Carbon::getLocale();
        \Carbon\Carbon::setLocale('ru');
        CarbonImmutable::setLocale('ru');

        try {
            $r = new Reading(new EntityRef('t', 'sensor.t'),
                new EntityState('sensor.t', '14', ['unit_of_measurement' => '°C'], new \DateTimeImmutable('2026-12-12T09:00:00+00:00')));

            $this->assertSame('14 °C, changed 1 hour ago', $this->f->reading($r));
        } finally {
            \Carbon\Carbon::setLocale($previous);
            CarbonImmutable::setLocale($previous);
        }
    }

    public function test_stale_reading_says_it_is_the_last_word(): void
    {
        $r = new Reading(new EntityRef('t', 'sensor.t'), new EntityState('sensor.t', '21.5', ['unit_of_measurement' => '°C']),
            new Doubt(Doubt::STALE, 14));

        $this->assertSame('21.5 °C — ⚠ STALE: no report for 14h — this is the last value before it went silent', $this->f->reading($r));
    }

    public function test_unavailable_and_missing(): void
    {
        $this->assertStringEndsWith('— ⚠ no data', $this->f->reading(new Reading(new EntityRef('t', 'sensor.t'), new EntityState('sensor.t', 'unavailable'))));
        $this->assertSame('not found in Home Assistant', $this->f->reading(new Reading(new EntityRef('t', 'sensor.t'), null)));
    }

    public function test_quiet_alert_block_is_a_heartbeat_not_silence(): void
    {
        // Checked at 10:00 UTC = 12:00 in Kyiv.
        $quiet = new AlertReport([], [], new \DateTimeImmutable('2026-12-12T10:00:00+00:00'));
        $this->assertSame('Home: checked 12:00 — all quiet.', $this->f->alertsBlock($quiet));
    }

    public function test_every_unchecked_state_says_not_checked(): void
    {
        $this->assertStringContainsString('NOT checked', $this->f->alertsUnchecked());
        $this->assertStringContainsString('NOT checked', $this->f->alertsNotConfigured(true));
        $this->assertStringContainsString('NOT checked', $this->f->alertsNotConfigured(false));
        $this->assertNotSame($this->f->alertsNotConfigured(true), $this->f->alertsNotConfigured(false));
    }

    public function test_alert_block_keeps_acknowledged_on_one_quiet_line(): void
    {
        $r = new AlertReport(
            [new Alert('door', Alert::OPEN, ['label' => 'open', 'hours' => 26.2])],
            [['alert' => new Alert('mom_motion', Alert::BATTERY_LOW, ['level' => 9.0]),
              'ack'   => new Ack('mom_motion', new \DateTimeImmutable('2026-12-14T08:00:00+00:00'), 'Женя поменяет в субботу')]],
            new \DateTimeImmutable(),
        );

        $this->assertSame(
            "Home:\n- door: open for 26h (since HA last saw it change)\n"
            . '- acknowledged, quiet for now: mom_motion: battery 9% (until Mon 14.12 10:00 — "Женя поменяет в субботу")',
            $this->f->alertsBlock($r),
        );
    }

    public function test_blind_wait_is_not_called_still_changing(): void
    {
        $text = $this->f->settle(new SettleResult(null, false, false, 15.2, blind: true));

        $this->assertStringContainsString('Could not compare frames', $text);
        $this->assertStringNotContainsString('Still changing', $text);
    }

    public function test_settled_and_still_changing(): void
    {
        $this->assertSame('Settled after 3.5s.', $this->f->settle(new SettleResult(null, true, true, 3.5)));
        $this->assertSame('No motion seen in 2.6s: already there, at its limit, or the picture lags. Look again before turning again.', $this->f->settle(new SettleResult(null, true, false, 2.6)));
        $this->assertStringContainsString('Still changing after 15s', $this->f->settle(new SettleResult(null, false, true, 15.0)));
    }

    public function test_frame_check_and_positions(): void
    {
        $this->assertStringContainsString('the camera moved (difference 40.8/255)', $this->f->frameCheck(new FrameCheck(40.8)));
        $this->assertStringContainsString('could not decode', $this->f->frameCheck(new FrameCheck(null, 'undecodable')));

        $text = $this->f->positions(new PtzState([], 100, 10, 30), new PtzState([], 100, 10, 33));
        $this->assertStringContainsString('pan 100 → 100', $text);
        $this->assertStringContainsString('may not reflect this move yet', $text, 'an unchanged number is not read as "did not move"');
    }

    public function test_times_are_local(): void
    {
        $this->assertSame('📷 hall at 12:00:05', $this->f->shotHeader('hall', new \DateTimeImmutable('2026-12-12T10:00:05+00:00')));
        $this->assertSame('11.12 23:00', $this->f->clock((new \DateTimeImmutable('2026-12-11T21:00:00+00:00'))->getTimestamp()));
    }
}
