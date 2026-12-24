<?php

namespace Tests\Feature\Usage;

use App\Contracts\Agent\Usage\UsageRecorderInterface;
use App\Models\ModelPrice;
use App\Models\ModelUsage;
use App\Services\Agent\Usage\PeakSchedule;
use App\Services\Agent\Usage\PriceBook;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Usage\Concerns\UsesUsageDatabase;
use Tests\TestCase;

class PriceBookTest extends TestCase
{
    use UsesUsageDatabase;

    /** DeepSeek's published schedule. */
    private const PEAK = [
        'timezone'   => 'UTC',
        'days'       => [1, 2, 3, 4, 5],
        'windows'    => [['01:00', '04:00'], ['06:00', '10:00']],
        'except'     => ['2027-01-01'],
        'multiplier' => 2,
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpUsageDatabase();
    }

    private function priceRow(array $extra = []): ModelPrice
    {
        return ModelPrice::create($extra + [
            'provider'       => 'deepseek',
            'model'          => 'deepseek-flash',
            'effective_from' => '2026-01-01',
            'input'          => 0.15,
            'cache_read'     => 0.003,
            'output'         => 0.60,
        ]);
    }

    private function record(array $tokens = [], string $model = 'deepseek-flash'): ModelUsage
    {
        app(UsageRecorderInterface::class)->record('deepseek', $model, $tokens + [
            'input' => 40000, 'output' => 1800, 'reasoning' => 0, 'cache_read' => 30000, 'cache_write' => null,
        ]);

        return ModelUsage::latest('id')->first();
    }

    public static function moments(): array
    {
        return [
            'peak start is included'       => ['2026-12-24 01:00:00', true],
            'inside a window'              => ['2026-12-24 03:59:59', true],
            'peak end is excluded'         => ['2026-12-24 04:00:00', false],
            'between windows'              => ['2026-12-24 05:00:00', false],
            'second window'                => ['2026-12-24 06:00:00', true],
            'weekend'                      => ['2026-12-26 02:00:00', false],
            'holiday'                      => ['2027-01-01 02:00:00', false],
        ];
    }

    #[DataProvider('moments')]
    public function test_peak_hours(string $utc, bool $expected): void
    {
        $at = new \DateTimeImmutable($utc, new \DateTimeZone('UTC'));

        $this->assertSame($expected, PeakSchedule::fromArray(self::PEAK)->isPeak($at));
        // The same instant written in another timezone is the same answer
        $this->assertSame($expected, PeakSchedule::fromArray(self::PEAK)
            ->isPeak($at->setTimezone(new \DateTimeZone('Europe/Kyiv'))));
    }

    public function test_a_window_over_midnight_belongs_to_the_day_it_started(): void
    {
        $peak = PeakSchedule::fromArray(['days' => [5], 'windows' => [['22:00', '02:00']]] + self::PEAK);
        $utc  = new \DateTimeZone('UTC');

        $this->assertTrue($peak->isPeak(new \DateTimeImmutable('2026-12-25 23:00', $utc)));  // Friday
        $this->assertTrue($peak->isPeak(new \DateTimeImmutable('2026-12-26 01:59', $utc)));  // Saturday night
        $this->assertFalse($peak->isPeak(new \DateTimeImmutable('2026-12-25 01:00', $utc))); // Thursday's night
    }

    public function test_cost_counts_cached_and_fresh_input_separately(): void
    {
        $this->priceRow();

        // 10000*0.15 + 30000*0.003 + 1800*0.60 = 2670 per million
        $row = $this->record();
        $this->assertEqualsWithDelta(0.00267, $row->cost, 1e-9);
        $this->assertSame(ModelUsage::COST_FROM_PRICE, $row->cost_source);
    }

    public function test_peak_doubles_the_cost(): void
    {
        $this->priceRow(['peak' => self::PEAK]);
        $this->travelTo(Carbon::parse('2026-12-24 02:00:00', 'UTC'));

        $row = $this->record();
        $this->assertTrue($row->is_peak);
        $this->assertEqualsWithDelta(0.00534, $row->cost, 1e-9);
    }

    public function test_no_price_is_unknown_and_a_zero_price_is_free(): void
    {
        $this->assertNull($this->record()->cost);

        $this->priceRow(['model' => ModelPrice::ANY_MODEL, 'input' => 0, 'cache_read' => 0, 'output' => 0]);
        $this->assertSame(0.0, $this->record()->cost);
    }

    public function test_the_exact_model_wins_over_the_wildcard(): void
    {
        $this->priceRow(['model' => ModelPrice::ANY_MODEL, 'input' => 100, 'output' => 100]);
        $this->priceRow();

        $this->assertEqualsWithDelta(0.00267, $this->record()->cost, 1e-9);
        $this->assertGreaterThan(1, $this->record([], 'something-else')->cost);
    }

    public function test_a_new_price_does_not_rewrite_history(): void
    {
        $this->priceRow();
        $this->travelTo('2026-05-01 12:00:00');
        $old = $this->record();

        $this->priceRow(['effective_from' => '2026-06-01', 'input' => 1.5, 'cache_read' => 0.03, 'output' => 6]);
        $this->travelTo('2026-07-01 12:00:00');
        $new = $this->record();

        $this->assertSame(0, app(PriceBook::class)->recalculate());
        $this->assertEqualsWithDelta(0.00267, $old->fresh()->cost, 1e-9);
        $this->assertEqualsWithDelta(0.0267, $new->fresh()->cost, 1e-9);
    }

    public function test_recalculate_fills_unknown_costs_but_keeps_reported_ones(): void
    {
        $unknown = $this->record();
        app(UsageRecorderInterface::class)->record('deepseek', 'deepseek-flash', [
            'input' => 1, 'output' => 1, 'reasoning' => 0, 'cache_read' => 0, 'cache_write' => null,
        ], null, 0.5);

        $this->priceRow();

        $this->artisan('usage:recalculate')->expectsOutput('Re-priced calls: 1')->assertSuccessful();
        $this->assertEqualsWithDelta(0.00267, $unknown->fresh()->cost, 1e-9);
        $this->assertSame(0.5, ModelUsage::latest('id')->first()->cost);
    }

    public function test_a_broken_price_loses_the_price_but_not_the_tokens(): void
    {
        $this->priceRow(['peak' => ['timezone' => 'Mars/Olympus'] + self::PEAK]);

        $row = $this->record();
        $this->assertNull($row->cost);
        $this->assertSame(40000, $row->input);
    }
}
