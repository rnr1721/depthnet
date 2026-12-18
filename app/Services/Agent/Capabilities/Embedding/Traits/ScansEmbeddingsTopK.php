<?php

namespace App\Services\Agent\Capabilities\Embedding\Traits;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Constant-memory top-K similarity scan over a table of stored embeddings.
 *
 * Why: loading every record (Eloquent model + content + JSON embedding decoded
 * into a PHP float array) to score it blows memory_limit as memory grows —
 * a 1024-dim vector costs tens of KB as a PHP array. This scan streams only
 * the id, the embedding and the columns a row filter needs, in id-ordered
 * chunks, scores each row against one or more query vectors and keeps just
 * the best K per vector in a min-heap. Peak memory depends on chunk size and
 * K, not on how much the agent remembers.
 *
 * The caller loads full models only for the ids it gets back.
 *
 * Requires $this->embeddingService with cosineSimilarity(array, array): float.
 */
trait ScansEmbeddingsTopK
{
    /**
     * @param  EloquentBuilder|QueryBuilder $query    Filtered base query. Must not carry an
     *                                                ORDER BY — chunkById orders by id itself.
     * @param  array<array-key, float[]>     $vectors  Query vectors; results are keyed the same way.
     * @param  int                           $keep     How many best rows to keep per vector.
     * @param  float                         $minSimilarity  Raw cosine floor (applied before rescore).
     * @param  string[]                      $columns  Extra columns the callbacks need
     *                                                 (id and the embedding column are always added).
     * @param  callable(object): bool|null   $accept   Row filter that can't be expressed in SQL (e.g. pulse).
     * @param  callable(object, float): float|null $rescore  Turns raw similarity into the ranking score
     *                                                 (e.g. × time decay). Default: identity.
     * @return array{top: array<array-key, array<int, float>>, scanned: int}
     *         top[vectorKey] = [id => score, ...] sorted by score desc;
     *         scanned = rows with an embedding that passed $accept.
     */
    protected function scanEmbeddingTopK(
        EloquentBuilder|QueryBuilder $query,
        array $vectors,
        int $keep,
        float $minSimilarity,
        array $columns = [],
        string $embeddingColumn = 'embedding',
        ?callable $accept = null,
        ?callable $rescore = null,
        int $chunkSize = 250,
    ): array {
        $heaps = [];
        foreach (array_keys($vectors) as $key) {
            $heaps[$key] = new \SplMinHeap();
        }

        $scanned = 0;
        $keep    = max(1, $keep);

        if (empty($vectors)) {
            return ['top' => [], 'scanned' => 0];
        }

        $base = $query instanceof EloquentBuilder ? $query->toBase() : $query;
        $base = (clone $base)
            ->select(array_values(array_unique(array_merge(['id', $embeddingColumn], $columns))))
            ->whereNotNull($embeddingColumn);

        $base->chunkById($chunkSize, function ($rows) use (
            $vectors, $keep, $minSimilarity, $embeddingColumn, $accept, $rescore, &$heaps, &$scanned
        ) {
            foreach ($rows as $row) {
                $raw = $row->{$embeddingColumn};
                $embedding = is_string($raw) ? json_decode($raw, true) : $raw;

                if (!is_array($embedding) || $embedding === []) {
                    continue;
                }
                if ($accept !== null && !$accept($row)) {
                    continue;
                }

                $scanned++;

                foreach ($vectors as $key => $vector) {
                    $similarity = $this->embeddingService->cosineSimilarity($vector, $embedding);
                    if ($similarity < $minSimilarity) {
                        continue;
                    }

                    $score = $rescore !== null ? $rescore($row, $similarity) : $similarity;

                    // SplMinHeap orders arrays element-wise: [score, id].
                    $heap = $heaps[$key];
                    if ($heap->count() < $keep) {
                        $heap->insert([$score, (int) $row->id]);
                    } elseif ($score > $heap->top()[0]) {
                        $heap->extract();
                        $heap->insert([$score, (int) $row->id]);
                    }
                }
            }
        }, 'id');

        $top = [];
        foreach ($heaps as $key => $heap) {
            $scores = [];
            foreach ($heap as [$score, $id]) {
                $scores[$id] = $score;
            }
            arsort($scores);
            $top[$key] = $scores;
        }

        return ['top' => $top, 'scanned' => $scanned];
    }
}
