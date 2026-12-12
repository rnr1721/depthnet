<?php

namespace Tests\Unit\Services\Agent\Capabilities\Home;

use App\Services\Agent\Capabilities\Home\DTO\EntityRef;
use App\Services\Agent\Capabilities\Home\DTO\EntityState;
use App\Services\Agent\Capabilities\Home\Format\HomeFormatter;
use App\Services\Agent\Capabilities\Home\History\HistoryAnalyzer;
use App\Services\Agent\Capabilities\Home\History\Verdict;
use Carbon\CarbonImmutable;
use Carbon\FactoryImmutable;
use PHPUnit\Framework\TestCase;

/**
 * Ada's verdicts on synthetic series, and how they read. Window: the 24h up
 * to 2026-12-12 10:00 UTC.
 */
class HistoryTextTest extends TestCase
{
    private int $end;
    private int $start;

    protected function setUp(): void
    {
        CarbonImmutable::setTestNow('2026-12-12T10:00:00+00:00');
        $this->end   = CarbonImmutable::now()->getTimestamp();
        $this->start = $this->end - 86400;
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
    }

    public function test_flat_within_noise(): void
    {
        $s = $this->temp([[-24, '21.0'], [-12, '21.1'], [-6, '21.0']]);

        $this->assertSame(Verdict::FLAT, $s->numeric['verdict']->kind);
        $this->assertStringContainsString('verdict: flat — spread 0.1 °C over 24h, within sensor noise', $this->text($s));
    }

    public function test_heater_switching_on_is_a_step_not_a_trend(): void
    {
        $s = $this->temp([[-24, '20.0'], [-8, '23.5']]);

        $this->assertSame(Verdict::STEP, $s->numeric['verdict']->kind);
        $this->assertStringContainsString('verdict: step +3.5 °C at 02:00', $this->text($s));
    }

    public function test_slow_cooling_is_a_trend(): void
    {
        $points = [];
        for ($h = -24; $h <= 0; $h++) {
            $points[] = [$h, number_format(22 - 0.1 * ($h + 24), 1, '.', '')];
        }
        $s = $this->temp($points);

        $this->assertSame(Verdict::TREND, $s->numeric['verdict']->kind);
        $this->assertEqualsWithDelta(-0.10, $s->numeric['verdict']->get('slope'), 0.01);
        $this->assertStringContainsString('verdict: trend -0.10 °C/h', $this->text($s));
    }

    public function test_frozen_temperature_is_suspect_not_stable(): void
    {
        $s = $this->temp([[-30, '21.5']]);

        $text = $this->text($s);
        $this->assertStringContainsString('the number did not change once in 24h (held at least that long)', $text);
        $this->assertStringContainsString('? SUSPECT', $text);
    }

    public function test_gaps_are_unknown_not_the_neighbouring_value(): void
    {
        $s = $this->temp([[-24, '21'], [-10, 'unavailable'], [-7, '21.2']]);

        $this->assertSame([['unavailable', $this->end - 10 * 3600, $this->end - 7 * 3600]], $s->gaps);
        $this->assertStringContainsString('no data: unavailable 00:00–03:00 (3h) — UNKNOWN for those stretches', $this->text($s));
    }

    public function test_late_start_is_said(): void
    {
        $s = $this->temp([[-5, '21'], [-1, '21.1']]);

        $this->assertStringContainsString('history begins only at 05:00', $this->text($s));
    }

    public function test_less_than_an_hour_is_too_short(): void
    {
        $s = $this->temp([[-0.5, '21'], [-0.2, '22']]);

        $this->assertSame(Verdict::TOO_SHORT, $s->numeric['verdict']->kind);
    }

    public function test_door_openings_count_real_changes_only(): void
    {
        $ref  = new EntityRef('door', 'binary_sensor.door', 'closed', 'open');
        $rows = $this->rows('binary_sensor.door', [
            [-24, 'off'], [-10, 'on'], [-9.5, 'on'] /* attribute-only row */, [-9, 'off'], [-2, 'on'],
        ]);

        $s = (new HistoryAnalyzer())->analyze($ref, $rows, $this->start, $this->end);

        $this->assertCount(2, $s->binary['ons']);
        $text = $this->text($s);
        $this->assertStringContainsString('open 2 times, 3h in total, longest 2h from 08:00', $text);
        $this->assertStringContainsString('00:00 for 1h, 08:00 (still)', $text);
    }

    public function test_no_history_is_unknown(): void
    {
        $s = (new HistoryAnalyzer())->analyze(new EntityRef('t', 'sensor.t'), [], $this->start, $this->end);

        $this->assertStringContainsString('UNKNOWN — no history in this window', $this->text($s));
    }

    // -------------------------------------------------------------------------

    /** @param list<array{0: float, 1: string}> $points [hours relative to the end, state] */
    private function temp(array $points)
    {
        $rows = $this->rows('sensor.t', $points, ['unit_of_measurement' => '°C', 'device_class' => 'temperature']);

        return (new HistoryAnalyzer())->analyze(new EntityRef('t', 'sensor.t'), $rows, $this->start, $this->end);
    }

    private function rows(string $id, array $points, array $attrs = []): array
    {
        $rows = [];
        foreach ($points as $i => [$h, $state]) {
            $t      = (new \DateTimeImmutable())->setTimestamp($this->end + (int) round($h * 3600));
            $rows[] = new EntityState($id, $state, $i === 0 ? $attrs : [], $t);
        }

        return $rows;
    }

    private function text($summary): string
    {
        return (new HomeFormatter(FactoryImmutable::getDefaultInstance(), 'UTC'))->summary($summary);
    }
}
