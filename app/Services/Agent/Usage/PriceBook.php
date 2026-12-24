<?php

namespace App\Services\Agent\Usage;

use App\Models\ModelPrice;
use App\Models\ModelUsage;
use Illuminate\Support\Collection;

/**
 * Turns tokens into money with the price that was valid at the moment of the
 * call. No price set means cost NULL ("unknown"), never 0: a free local model
 * is a price of 0 entered on purpose.
 */
class PriceBook
{
    /** Whole price table, kept for the time of a recalculation. */
    private ?Collection $table = null;

    /** Price for a call: the exact model first, then the provider's "*". */
    public function find(string $provider, string $model, \DateTimeInterface $at): ?ModelPrice
    {
        foreach ([$model, ModelPrice::ANY_MODEL] as $name) {
            if ($this->table !== null) {
                $price = $this->table->first(fn (ModelPrice $p) => $p->provider === $provider
                    && $p->model === $name && $p->effective_from <= $at);
                if ($price) {
                    return $price;
                }
                continue;
            }

            $price = ModelPrice::query()
                ->where('provider', $provider)
                ->where('model', $name)
                ->where('effective_from', '<=', $at)
                ->orderByDesc('effective_from')
                ->first();

            if ($price) {
                return $price;
            }
        }

        return null;
    }

    /**
     * @param array{input: int, output: int, cache_read?: ?int, cache_write?: ?int} $tokens
     * @return array{cost: ?float, cost_source: ?string, is_peak: bool}
     */
    public function price(string $provider, string $model, array $tokens, \DateTimeInterface $at): array
    {
        return $this->apply($this->find($provider, $model, $at), $tokens, $at);
    }

    /**
     * Re-price recorded calls after the price table changed. Calls whose price
     * came from the provider itself are left alone.
     *
     * @return int how many rows changed
     */
    public function recalculate(?string $provider = null, ?\DateTimeInterface $from = null): int
    {
        $changed     = 0;
        $this->table = ModelPrice::query()->orderByDesc('effective_from')->get();

        try {
            $this->eachPriceable($provider, $from, function (ModelUsage $row) use (&$changed) {
                $row->fill($this->price($row->provider, $row->model, $row->only([
                    'input', 'output', 'cache_read', 'cache_write',
                ]), $row->created_at));

                if ($row->isDirty()) {
                    $row->save();
                    $changed++;
                }
            });
        } finally {
            $this->table = null;
        }

        return $changed;
    }

    private function eachPriceable(?string $provider, ?\DateTimeInterface $from, callable $fn): void
    {
        ModelUsage::query()
            ->where(fn ($q) => $q->whereNull('cost_source')
                ->orWhere('cost_source', '!=', ModelUsage::COST_FROM_PROVIDER))
            ->when($provider, fn ($q) => $q->where('provider', $provider))
            ->when($from, fn ($q) => $q->where('created_at', '>=', $from))
            ->chunkById(1000, function (Collection $rows) use ($fn) {
                foreach ($rows as $row) {
                    $fn($row);
                }
            });
    }

    private function apply(?ModelPrice $price, array $tokens, \DateTimeInterface $at): array
    {
        if ($price === null) {
            return ['cost' => null, 'cost_source' => null, 'is_peak' => false];
        }

        $read  = (int) ($tokens['cache_read'] ?? 0);
        $write = (int) ($tokens['cache_write'] ?? 0);
        $fresh = max(0, (int) $tokens['input'] - $read - $write);

        $cost = $fresh * $price->input
            + $read * ($price->cache_read ?? $price->input)
            + $write * ($price->cache_write ?? $price->input)
            + (int) $tokens['output'] * $price->output;

        $peak   = PeakSchedule::fromArray($price->peak);
        $isPeak = $peak?->isPeak($at) ?? false;

        if ($isPeak) {
            $cost *= $peak->multiplier;
        }

        return [
            'cost'        => round($cost / 1_000_000, 8),
            'cost_source' => ModelUsage::COST_FROM_PRICE,
            'is_peak'     => $isPeak,
        ];
    }
}
