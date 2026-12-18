<?php

namespace App\Services\Agent\Capabilities\Embedding;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Which stored vectors may be compared with the current model's vectors.
 *
 * Every stored vector carries embedding_model (EmbeddingServiceInterface::
 * modelKey()). Cosine between vectors of two different models is noise —
 * even at the same dimension — so search only compares compatible rows and
 * treats the rest like rows without an embedding (TF-IDF supplement), and
 * backfill re-embeds them.
 *
 * Rows written before the column existed have embedding_model = NULL. They
 * are assumed to belong to the current model (DepthNet used one model until
 * now); `vectormemory:embed --reembed-unknown` re-embeds them to be sure.
 */
final class EmbeddingCompat
{
    /**
     * Rows whose vector can be compared with $model's vectors.
     * With $model = null (no capability) every row with a vector qualifies.
     */
    public static function compatible(EloquentBuilder|QueryBuilder $query, ?string $model): EloquentBuilder|QueryBuilder
    {
        $query->whereNotNull('embedding');

        if ($model !== null) {
            $query->where(fn ($q) => $q->whereNull('embedding_model')->orWhere('embedding_model', $model));
        }

        return $query;
    }

    /**
     * Rows that semantic search can't use: no vector, or another model's.
     */
    public static function incompatible(EloquentBuilder|QueryBuilder $query, ?string $model): EloquentBuilder|QueryBuilder
    {
        if ($model === null) {
            return $query->whereNull('embedding');
        }

        return $query->where(fn ($q) => $q
            ->whereNull('embedding')
            ->orWhere(fn ($q2) => $q2->whereNotNull('embedding_model')->where('embedding_model', '!=', $model)));
    }

    /**
     * Rows backfill should (re)embed for $model.
     * $includeUnknown also takes legacy rows whose model was never recorded.
     */
    public static function needsEmbedding(
        EloquentBuilder|QueryBuilder $query,
        ?string $model,
        bool $includeUnknown = false
    ): EloquentBuilder|QueryBuilder {
        if (!$includeUnknown) {
            return self::incompatible($query, $model);
        }

        return $query->where(fn ($q) => $q
            ->whereNull('embedding')
            ->orWhereNull('embedding_model')
            ->when($model !== null, fn ($q2) => $q2->orWhere('embedding_model', '!=', $model)));
    }

    /**
     * Same test for an already loaded row/model.
     */
    public static function isCompatible(object $row, ?string $model): bool
    {
        if (empty($row->embedding)) {
            return false;
        }

        $rowModel = $row->embedding_model ?? null;

        return $model === null || $rowModel === null || $rowModel === $model;
    }
}
