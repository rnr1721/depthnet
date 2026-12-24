<?php

namespace App\Services\Agent\Usage;

use App\Models\AiPreset;
use App\Models\ModelUsage;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;

/**
 * Read side of model_usage for the statistics page.
 *
 * Every group carries "unpriced": how many of its calls have no known cost.
 * While it is not 0, the shown cost is a lower bound, and the page says so.
 */
class UsageStats
{
    /** Only this agent's calls; null = everything. */
    private ?int $presetId = null;

    private const SUMS = 'COUNT(*) AS calls,
        COUNT(DISTINCT cycle_id) AS cycles,
        COALESCE(SUM(input), 0) AS input,
        COALESCE(SUM(output), 0) AS output,
        COALESCE(SUM(reasoning), 0) AS reasoning,
        COALESCE(SUM(cache_read), 0) AS cache_read,
        COALESCE(SUM(CASE WHEN cache_read IS NOT NULL THEN input ELSE 0 END), 0) AS cache_known,
        COALESCE(SUM(cost), 0) AS cost,
        SUM(CASE WHEN cost IS NULL THEN 1 ELSE 0 END) AS unpriced';

    /** @param int|null $presetId one agent (its helpers included), or null for all */
    public function report(Carbon $from, Carbon $to, ?int $presetId = null): array
    {
        $this->presetId = $presetId;

        return [
            'total'     => $this->row($this->calls($from, $to)->selectRaw(self::SUMS)->first()),
            'by_day'    => $this->byDay($from, $to),
            'by_preset' => $presetId === null ? $this->byPreset($from, $to) : [],
            'by_model'  => $this->by(['provider', 'model'], $from, $to),
            'by_phase'  => $this->by(['phase'], $from, $to),
        ];
    }

    /** Every day of the period, empty ones too: a gap should look like a gap. */
    private function byDay(Carbon $from, Carbon $to): array
    {
        $rows = $this->calls($from, $to)
            ->selectRaw('DATE(created_at) AS day, ' . self::SUMS)
            ->groupByRaw('DATE(created_at)')
            ->get()
            ->keyBy('day');

        $days = [];
        for ($day = $to->copy()->startOfDay(); $day >= $from; $day->subDay()) {
            $key    = $day->format('Y-m-d');
            $days[] = ['day' => $key] + $this->row($rows->get($key));
        }

        return $days;
    }

    /** Grouped by id, so a renamed agent stays one row; deleted ones by name. */
    private function byPreset(Carbon $from, Carbon $to): array
    {
        $rows = $this->calls($from, $to)
            ->selectRaw("preset_id, CASE WHEN preset_id IS NULL THEN preset_name END AS gone, " . self::SUMS)
            ->groupByRaw('preset_id, CASE WHEN preset_id IS NULL THEN preset_name END')
            ->get();

        $names = AiPreset::query()->whereKey($rows->pluck('preset_id')->filter()->all())->pluck('name', 'id');

        return $rows
            ->map(fn ($r) => [
                'preset_id' => $r->preset_id !== null ? (int) $r->preset_id : null,
                'name'      => $r->preset_id !== null ? ($names[$r->preset_id] ?? null) : $r->gone,
                'deleted'   => $r->preset_id === null,
            ] + $this->row($r))
            ->sortBy([['cost', 'desc'], ['input', 'desc']])
            ->values()
            ->all();
    }

    private function by(array $columns, Carbon $from, Carbon $to): array
    {
        return $this->calls($from, $to)
            ->selectRaw(implode(', ', $columns) . ', ' . self::SUMS)
            ->groupBy($columns)
            ->get()
            ->map(fn ($r) => array_intersect_key((array) $r, array_flip($columns)) + $this->row($r))
            ->sortBy([['cost', 'desc'], ['input', 'desc']])
            ->values()
            ->all();
    }

    private function calls(Carbon $from, Carbon $to): Builder
    {
        return ModelUsage::query()
            ->whereBetween('created_at', [$from, $to])
            ->when($this->presetId !== null, fn ($q) => $q->where('preset_id', $this->presetId))
            ->toBase();
    }

    private function row(?object $r): array
    {
        $known = (int) ($r->cache_known ?? 0);

        return [
            'calls'       => (int) ($r->calls ?? 0),
            'cycles'      => (int) ($r->cycles ?? 0),
            'input'       => (int) ($r->input ?? 0),
            'output'      => (int) ($r->output ?? 0),
            'reasoning'   => (int) ($r->reasoning ?? 0),
            // null = no provider in this group reports its cache
            'cache_share' => $known > 0 ? round((int) $r->cache_read / $known, 4) : null,
            'cost'        => round((float) ($r->cost ?? 0), 6),
            'unpriced'    => (int) ($r->unpriced ?? 0),
        ];
    }
}
