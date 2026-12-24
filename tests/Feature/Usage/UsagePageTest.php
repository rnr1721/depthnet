<?php

namespace Tests\Feature\Usage;

use App\Http\Middleware\AdminMiddleware;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\SetLocale;
use App\Models\ModelPrice;
use App\Models\ModelUsage;
use App\Services\Agent\Usage\UsageStats;
use Illuminate\Auth\Middleware\Authenticate;
use Tests\Feature\Usage\Concerns\UsesUsageDatabase;
use Tests\TestCase;

class UsagePageTest extends TestCase
{
    use UsesUsageDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpUsageDatabase();
        // Only the checks that need the users/options tables are off
        $this->withoutMiddleware([Authenticate::class, AdminMiddleware::class, SetLocale::class, HandleInertiaRequests::class]);
        $this->travelTo('2026-12-24 12:00:00');
    }

    private function usage(array $extra = []): ModelUsage
    {
        return ModelUsage::create($extra + [
            'phase' => 'generate', 'provider' => 'deepseek', 'model' => 'deepseek-flash',
            'input' => 1000, 'output' => 100, 'cache_read' => 500, 'cycle_id' => 'c1', 'created_at' => now(),
        ]);
    }

    private function form(array $extra = []): array
    {
        return $extra + [
            'provider' => 'deepseek', 'model' => 'deepseek-flash', 'effective_from' => '2026-12-01T00:00',
            'input' => 1, 'output' => 2, 'cache_read' => 0.5, 'cache_write' => null, 'peak' => null,
        ];
    }

    public function test_report_groups_and_says_what_it_does_not_know(): void
    {
        $agent = $this->preset('Agent');
        $this->usage(['preset_id' => $agent->id, 'preset_name' => 'Old name', 'cost' => 0.5]);
        $this->usage(['preset_id' => $agent->id, 'preset_name' => 'Agent', 'cost' => 0.25, 'phase' => 'voice']);
        $this->usage(['preset_name' => 'Spawn', 'cache_read' => null, 'cycle_id' => 'c2',
            'created_at' => now()->subDays(2)]);
        $this->usage(['created_at' => now()->subDays(20)]);

        $report = app(UsageStats::class)->report(now()->startOfDay()->subDays(2), now());

        $this->assertSame(3, $report['total']['calls']);
        $this->assertSame(2, $report['total']['cycles']);
        $this->assertSame(1, $report['total']['unpriced']);
        $this->assertSame(0.75, $report['total']['cost']);
        // The call that said nothing about its cache does not dilute the share
        $this->assertSame(0.5, $report['total']['cache_share']);

        $this->assertSame(['Agent', 'Spawn'], array_column($report['by_preset'], 'name'));
        $this->assertSame([false, true], array_column($report['by_preset'], 'deleted'));
        $this->assertNull($report['by_preset'][1]['cache_share']);

        $this->assertSame(['2026-12-24', '2026-12-23', '2026-12-22'], array_column($report['by_day'], 'day'));
        $this->assertSame([2, 0, 1], array_column($report['by_day'], 'calls'));
    }

    public function test_report_for_one_agent(): void
    {
        $a = $this->preset('A');
        $b = $this->preset('B');
        $this->usage(['preset_id' => $a->id, 'input' => 10]);
        $this->usage(['preset_id' => $b->id, 'input' => 700]);
        $this->usage();

        $stats = app(UsageStats::class);
        $one   = $stats->report(now()->startOfDay(), now(), $b->id);

        $this->assertSame(700, $one['total']['input']);
        $this->assertSame([700], array_column($one['by_model'], 'input'));
        $this->assertSame([], $one['by_preset']);
        // The filter does not stick to the next report
        $this->assertSame(3, $stats->report(now()->startOfDay(), now())['total']['calls']);
    }

    public function test_saving_and_deleting_a_price_reprices_recent_calls(): void
    {
        $row = $this->usage();

        $this->post(route('admin.usage.prices.store'), $this->form())->assertSessionHasNoErrors()->assertRedirect();
        // 500*1 + 500*0.5 + 100*2 = 950 per million
        $this->assertEqualsWithDelta(0.00095, $row->fresh()->cost, 1e-9);

        $price = ModelPrice::sole();
        $this->put(route('admin.usage.prices.update', $price->id), $this->form(['input' => 2, 'cache_read' => null]))
            ->assertSessionHasNoErrors();
        $this->assertEqualsWithDelta(0.0022, $row->fresh()->cost, 1e-9);

        $this->delete(route('admin.usage.prices.destroy', $price->id))->assertRedirect();
        $this->assertNull($row->fresh()->cost);
    }

    public function test_bad_prices_are_refused(): void
    {
        $peak = ['timezone' => 'UTC', 'days' => [1], 'windows' => [['01:00', '04:00']], 'except' => [], 'multiplier' => 2];
        $url  = route('admin.usage.prices.store');

        $this->post($url, $this->form())->assertSessionHasNoErrors();
        $this->post($url, $this->form())->assertSessionHasErrors(['effective_from' => 'usage_price_exists']);
        $this->post($url, $this->form(['model' => 'b', 'input' => -1]))->assertSessionHasErrors('input');
        $this->post($url, $this->form(['model' => 'b', 'peak' => ['timezone' => 'Mars/Olympus'] + $peak]))
            ->assertSessionHasErrors('peak.timezone');
        $this->post($url, $this->form(['model' => 'b', 'peak' => ['windows' => [['1:00', '25:00']]] + $peak]))
            ->assertSessionHasErrors(['peak.windows.0.0', 'peak.windows.0.1']);
        $this->post($url, $this->form(['model' => 'b', 'peak' => ['windows' => [['01:00']]] + $peak]))
            ->assertSessionHasErrors('peak.windows.0');

        $this->assertSame(1, ModelPrice::count());
    }
}
