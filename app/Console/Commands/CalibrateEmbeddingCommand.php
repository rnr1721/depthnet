<?php

namespace App\Console\Commands;

use App\Contracts\Agent\Capabilities\EmbeddingServiceInterface;
use App\Contracts\Agent\Models\PresetServiceInterface;
use App\Models\VectorMemory;
use App\Services\Agent\Capabilities\Embedding\EmbeddingCompat;
use App\Services\Agent\Capabilities\Embedding\Traits\ScansEmbeddingsTopK;
use Illuminate\Console\Command;

/**
 * Measure where "unrelated" sits for a preset's embedding model, on its real
 * memory — to choose the embedding capability's relevance floor.
 *
 * Two measurements:
 *  1. Random pairs of stored notes: how similar two arbitrary memories are.
 *     In a memory that mostly talks about one life the median runs high, so
 *     this is an upper bound on noise, not the floor itself.
 *  2. Probe queries against the whole vector memory: the top score of a
 *     nonsense probe is noise by definition; the top score of a real
 *     question shows what a genuine hit looks like.
 *
 * The floor belongs between the nonsense top scores and the real ones.
 *
 * Usage:
 *   php artisan embedding:calibrate 1
 *   php artisan embedding:calibrate 1 --probe="что я знаю о Серёге" --probe="как чинили сервер"
 */
class CalibrateEmbeddingCommand extends Command
{
    use ScansEmbeddingsTopK;

    protected $signature = 'embedding:calibrate
        {preset         : Preset ID}
        {--sample=300   : Notes sampled for the random-pair distribution}
        {--probe=*      : Real questions to compare against the nonsense probes}';

    protected $description = 'Measure embedding similarity noise on real memory to choose a relevance floor.';

    /** Queries that cannot match anything a real agent remembers. */
    private const NONSENSE = [
        'квантовый банан в Антарктиде',
        'фиолетовый жираф коллекционирует зелёные шляпы',
        'recipe for borscht for astronauts on Neptune',
        'how many teeth does a submarine have',
    ];

    public function __construct(
        protected EmbeddingServiceInterface $embeddingService,
        protected PresetServiceInterface    $presetService,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $preset = $this->presetService->findById((int) $this->argument('preset'));
        if ($preset === null) {
            $this->error('Preset not found.');
            return self::FAILURE;
        }

        $model = $this->embeddingService->modelKey($preset);
        if ($model === null) {
            $this->error('No embedding capability configured for this preset.');
            return self::FAILURE;
        }

        $this->info("Model: {$model}");
        $base = fn () => EmbeddingCompat::compatible(
            VectorMemory::query()->where('preset_id', $preset->id),
            $model
        );

        $total = $base()->count();
        $this->line("Notes with a usable vector: {$total}");
        if ($total < 2) {
            $this->warn('Too few notes to measure. Calibrate on a preset with real memory.');
            return self::FAILURE;
        }

        // ── 1. Random pairs ─────────────────────────────────────────────────
        $sample  = max(2, min((int) $this->option('sample'), $total));
        $vectors = $base()->inRandomOrder()->limit($sample)->pluck('embedding')
            ->filter(fn ($v) => is_array($v) && $v !== [])
            ->values()
            ->all();

        $pairs = [];
        $n     = count($vectors);
        for ($i = 0; $i < $n; $i++) {
            for ($j = $i + 1; $j < $n; $j++) {
                $pairs[] = $this->embeddingService->cosineSimilarity($vectors[$i], $vectors[$j]);
            }
        }
        sort($pairs);

        $this->newLine();
        $this->line("<comment>Random pairs of notes</comment> ({$n} notes, " . count($pairs) . ' pairs)');
        $this->table(['p50', 'p75', 'p90', 'p95', 'p99'], [[
            $this->pct($this->percentile($pairs, 50)),
            $this->pct($this->percentile($pairs, 75)),
            $this->pct($this->percentile($pairs, 90)),
            $this->pct($this->percentile($pairs, 95)),
            $this->pct($this->percentile($pairs, 99)),
        ]]);

        $link = (int) ceil(($this->percentile($pairs, 95) ?? 0) * 100);
        $this->line("Suggested link floor: <info>{$link}%</info>"
            . ' (same place → Link floor). Two notes closer than that are related, not just written by the same hand.');

        // ── 2. Probes ───────────────────────────────────────────────────────
        $probes = array_merge(
            array_map(fn ($q) => ['nonsense', $q], self::NONSENSE),
            array_map(fn ($q) => ['real', $q], (array) $this->option('probe'))
        );

        $queryVectors = [];
        foreach ($probes as $k => [, $q]) {
            $v = $this->embeddingService->embed($q, $preset);
            if ($v !== null) {
                $queryVectors[$k] = $v;
            }
        }

        $scan = $this->scanEmbeddingTopK(
            query:         $base(),
            vectors:       $queryVectors,
            keep:          3,
            minSimilarity: -1.0,
        );

        $rows         = [];
        $nonsenseTop1 = [];
        foreach ($probes as $k => [$kind, $q]) {
            $top = array_values($scan['top'][$k] ?? []);
            if ($kind === 'nonsense' && isset($top[0])) {
                $nonsenseTop1[] = $top[0];
            }
            $rows[] = [$kind, mb_strimwidth($q, 0, 48, '…'), ...array_map(fn ($s) => $this->pct($s), array_pad($top, 3, null))];
        }

        $this->newLine();
        $this->line('<comment>Probe queries — top 3 matches in vector memory</comment>');
        $this->table(['kind', 'query', '#1', '#2', '#3'], $rows);

        // ── Suggestion ──────────────────────────────────────────────────────
        if ($nonsenseTop1 !== []) {
            $noise = max($nonsenseTop1);
            $this->newLine();
            $this->info('Nonsense reaches ' . $this->pct($noise) . ' — anything at or below that is noise.');
            $this->line('Suggested starting floor: <info>' . (int) ceil($noise * 100 + 3) . '%</info>'
                . ' (Admin → Capabilities → Embedding → Relevance floor).');
            if ((array) $this->option('probe') === []) {
                $this->line('Check it against real questions: re-run with --probe="…" and make sure their #1 stays above it.');
            }
        }

        return self::SUCCESS;
    }

    /** @param float[] $sorted */
    private function percentile(array $sorted, int $p): ?float
    {
        if ($sorted === []) {
            return null;
        }
        $idx = (int) floor(($p / 100) * (count($sorted) - 1));
        return $sorted[$idx];
    }

    private function pct(?float $v): string
    {
        return $v === null ? '—' : round($v * 100, 1) . '%';
    }
}
