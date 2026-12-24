<?php

namespace App\Services\Agent\Usage;

use App\Contracts\Agent\Status\AgentStatusServiceInterface;
use App\Models\ModelUsage;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;

/**
 * What an agent can know about its own token use, for the rhythm plugin.
 *
 * It is always about the previous cycle: while the prompt is being built, the
 * current one has not happened yet. Only the agent's own thinking counts
 * (answer and reasoning pre-pass) — RAG, voices and compaction are helpers.
 */
class UsageSense
{
    public const MUCH_LIGHTER = 'much lighter';
    public const LIGHTER      = 'lighter';
    public const USUAL        = 'usual';
    public const HEAVIER      = 'heavier';
    public const MUCH_HEAVIER = 'much heavier';

    /** "Usual" is the median of this many cycles before the last one… */
    private const BASELINE = 50;
    /** …and unknown until there are at least this many. */
    private const MIN_BASELINE = 10;
    private const LOOKBACK_DAYS = 14;

    private const OWN_PHASES = ['generate', 'reasoning'];

    public function __construct(private readonly AgentStatusServiceInterface $status)
    {
    }

    /**
     * @return array{input: int, output: int, input_feel: ?string, output_feel: ?string}|null
     *         null = no finished cycle on record; *_feel null = too few cycles to compare
     */
    public function lastCycle(int $presetId): ?array
    {
        $cycles = $this->own($presetId, now()->subDays(self::LOOKBACK_DAYS))
            ->selectRaw('cycle_id, SUM(input) AS input, SUM(output) AS output')
            ->groupBy('cycle_id')
            ->orderByRaw('MAX(id) DESC')
            ->limit(self::BASELINE + 1)
            ->get();

        $last = $cycles->shift();
        if ($last === null) {
            return null;
        }

        $known = $cycles->count() >= self::MIN_BASELINE;

        return [
            'input'       => (int) $last->input,
            'output'      => (int) $last->output,
            'input_feel'  => $known ? $this->feel((int) $last->input, (float) $cycles->median('input')) : null,
            'output_feel' => $known ? $this->feel((int) $last->output, (float) $cycles->median('output')) : null,
        ];
    }

    /** @return array{input: int, output: int} */
    public function since(int $presetId, CarbonInterface $from): array
    {
        // Rows are stored in the app's timezone, the agent may live in another one
        $row = $this->own($presetId, $from->copy()->setTimezone(config('app.timezone')))
            ->selectRaw('COALESCE(SUM(input), 0) AS input, COALESCE(SUM(output), 0) AS output')
            ->first();

        return ['input' => (int) $row->input, 'output' => (int) $row->output];
    }

    private function own(int $presetId, CarbonInterface $from): Builder
    {
        $current = $this->status->currentCycle()['cycle_id'] ?? null;

        return ModelUsage::query()
            ->where('preset_id', $presetId)
            ->where('created_at', '>=', $from)
            ->whereNotNull('cycle_id')
            ->when($current, fn ($q) => $q->where('cycle_id', '!=', $current))
            ->whereIn('phase', self::OWN_PHASES)
            ->toBase();
    }

    private function feel(int $value, float $usual): string
    {
        $ratio = $usual > 0 ? $value / $usual : 1.0;

        return match (true) {
            $ratio < 0.5  => self::MUCH_LIGHTER,
            $ratio < 0.8  => self::LIGHTER,
            $ratio <= 1.25 => self::USUAL,
            $ratio <= 2.0 => self::HEAVIER,
            default       => self::MUCH_HEAVIER,
        };
    }
}
