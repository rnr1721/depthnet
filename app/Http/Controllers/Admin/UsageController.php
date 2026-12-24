<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Usage\ModelPriceRequest;
use App\Models\ModelPrice;
use App\Models\ModelUsage;
use App\Services\Agent\Usage\PriceBook;
use App\Services\Agent\Usage\UsageStats;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Token usage and cost: statistics for a period, and the price table.
 *
 * Saving or removing a price re-prices the last REPRICE_DAYS days right away;
 * older calls are for `php artisan usage:recalculate`.
 */
class UsageController extends Controller
{
    private const PERIODS      = [1, 7, 30, 90];
    private const REPRICE_DAYS = 31;

    public function __construct(
        private readonly UsageStats $stats,
        private readonly PriceBook $prices,
    ) {
    }

    public function index(Request $request): Response
    {
        $days = (int) $request->query('days', 7);
        $days = in_array($days, self::PERIODS, true) ? $days : 7;

        return Inertia::render('Admin/Usage/Index', [
            'days'      => $days,
            'periods'   => self::PERIODS,
            'timezone'  => config('app.timezone'),
            'report'    => $this->stats->report(now()->startOfDay()->subDays($days - 1), now()),
            'prices'    => ModelPrice::query()
                ->orderBy('provider')->orderBy('model')->orderByDesc('effective_from')
                ->get()
                ->map(fn (ModelPrice $p) => $this->present($p)),
            'known'     => ModelUsage::query()->select('provider', 'model')->distinct()
                ->orderBy('provider')->orderBy('model')->get(),
            'templates' => config('model_prices.templates', []),
        ]);
    }

    public function storePrice(ModelPriceRequest $request): RedirectResponse
    {
        ModelPrice::create($request->validated());

        return $this->repriced($request->validated('provider'));
    }

    public function updatePrice(ModelPriceRequest $request, ModelPrice $price): RedirectResponse
    {
        $before = $price->provider;
        $price->update($request->validated() + ['peak' => null, 'cache_read' => null, 'cache_write' => null]);

        if ($before !== $price->provider) {
            $this->reprice($before);
        }

        return $this->repriced($price->provider);
    }

    public function destroyPrice(ModelPrice $price): RedirectResponse
    {
        $price->delete();

        return $this->repriced($price->provider);
    }

    private function repriced(string $provider): RedirectResponse
    {
        return back()->with('success', 'Prices saved. Re-priced calls: ' . $this->reprice($provider));
    }

    private function reprice(string $provider): int
    {
        return $this->prices->recalculate($provider, now()->startOfDay()->subDays(self::REPRICE_DAYS));
    }

    private function present(ModelPrice $p): array
    {
        return $p->only(['id', 'provider', 'model', 'input', 'output', 'cache_read', 'cache_write', 'peak'])
            // Wall-clock time of the app, as the form edits it
            + ['effective_from' => $p->effective_from->format('Y-m-d\TH:i')];
    }
}
