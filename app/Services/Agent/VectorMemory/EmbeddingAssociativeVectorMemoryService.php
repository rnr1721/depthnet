<?php

namespace App\Services\Agent\VectorMemory;

use App\Models\AiPreset;
use App\Models\VectorMemory;
use App\Services\Agent\Capabilities\Embedding\EmbeddingCompat;
use Carbon\Carbon;

/**
 * Embedding-based associative vector memory service.
 *
 * Combines dense embedding cosine search with graph-based chain traversal.
 * At 1000+ records this significantly outperforms TF-IDF associative search
 * because hops follow semantic similarity rather than keyword overlap.
 *
 * Algorithm:
 *  1. Resolve domain/time/pulse filters (config wins; otherwise parse inline prefixes)
 *  2. Embed the cleaned query via EmbeddingService
 *  3. Stream the stored embeddings in the filter window (constant memory,
 *     see ScansEmbeddingsTopK) and keep the CANDIDATE_POOL_SIZE records
 *     closest to the query
 *  4. Seeds = top candidates above the similarity threshold; each seed's own
 *     nearest neighbours are streamed over the WHOLE window too, so the first
 *     associative hop can reach memories far from the query
 *  5. Walk from the seeds over a lazily computed similarity graph (edges only
 *     for expanded nodes), expanding the WALK_BEAM_WIDTH strongest nodes per hop
 *  6. Score every visited node: cosine_sim * access_weight * time_decay
 *  7. Return top-K by composite score, update access stats
 *
 * Candidates are chosen by relevance, never by popularity: with a cap applied
 * by importance * access_count, rarely recalled memories became invisible.
 *
 * Falls back to EmbeddingVectorMemoryService (no graph) when the preset
 * has no embedding capability configured, and further to TF-IDF when
 * embeddings are fully unavailable.
 *
 * Filter scoping:
 *   Filtering by domain/time/pulse happens in the scan, before the walk —
 *   the chain stays scoped to whatever the caller asked for.
 */
class EmbeddingAssociativeVectorMemoryService extends EmbeddingVectorMemoryService
{
    // ── Graph parameters ──────────────────────────────────────────────────────

    /**
     * How many records closest to the query enter the local graph.
     *
     * Candidates are chosen by RELEVANCE (streamed top-K by query cosine),
     * plus the global neighbourhoods of the seeds — never by popularity.
     * Selecting by importance * access_count (the previous approach) made
     * rarely-recalled memories invisible to search once a preset grew past
     * the cap. The graph stays O(K²) with K ≈ pool + seeds * neighbours.
     */
    protected const CANDIDATE_POOL_SIZE = 150;

    /**
     * Minimum cosine similarity to create an edge in the local graph.
     * Lower values = denser graph = more hops, but slower and noisier.
     * Used until the embedding capability has a link floor of its own: models
     * differ, and where two random notes already score 50%, this links everything.
     */
    protected const GRAPH_EDGE_THRESHOLD = 0.45;

    /**
     * Maximum number of neighbours kept per node.
     * Keeps memory and traversal time bounded at large corpus sizes.
     */
    protected const MAX_NEIGHBOURS_PER_NODE = 20;

    /**
     * How many of the strongest frontier nodes are expanded on each hop.
     * Bounds the walk to ~(seeds + hops * beam) * K cosine products.
     */
    protected const WALK_BEAM_WIDTH = 12;

    // ── Composite scoring (mirrors VectorMemoryAssociativeService) ────────────

    protected const TIME_DECAY_HALF_LIFE_DAYS = 30;
    protected const TIME_WEIGHT_FLOOR         = 0.7;
    protected const CHAIN_IMPORTANCE_BOOST    = 0.05;
    protected const MAX_IMPORTANCE            = 5.0;
    protected const SATURATION_PENALTY_FACTOR = 0.5;

    /** The most that frequent recall can add to a memory's score. */
    protected const ACCESS_BOOST = 0.15;

    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Semantic associative search over a relevance-selected candidate set.
     *
     * {@inheritDoc}
     */
    public function searchVectorMemories(AiPreset $preset, string $query, array $config = []): array
    {
        try {
            $query = trim($query);
            if ($query === '') {
                return ['success' => false, 'message' => 'Error: Search query cannot be empty.'];
            }

            [$domains, $from, $to, $pulseFrom, $pulseTo, $cleanQuery]
                = $this->peelSearchPrefixes($query, $config);

            $hasTimeFilter  = ($from !== null || $to !== null);
            $hasPulseFilter = ($pulseFrom !== null || $pulseTo !== null);
            $hasAnyFilter   = $hasTimeFilter || $hasPulseFilter || !empty($domains);

            if (empty($cleanQuery) && !$hasAnyFilter) {
                return [
                    'success' => false,
                    'message' => 'Error: Search query cannot be empty after parsing prefixes.'
                ];
            }

            $memQuery = new VectorMemoryQuery(
                domains:   $domains,
                from:      $from,
                to:        $to,
                pulseFrom: $pulseFrom,
                pulseTo:   $pulseTo,
            );
            // Temporal mode — no graph needed
            if (empty($cleanQuery)) {
                $limit = $config['search_limit'] ?? 5;
                // Without a pulse range the window is cut in SQL; pulse is
                // applied in PHP, so then the whole window has to be read.
                $memories = $this->getVectorMemories(
                    $preset,
                    $memQuery->hasPulseFilter() ? $memQuery : $memQuery->withLimit($limit)
                );

                if ($memories->isEmpty()) {
                    return [
                        'success'   => true,
                        'message'   => $this->describeEmptyResult($domains, $from, $to, $pulseFrom, $pulseTo),
                        'results'   => [],
                        'domains'   => $domains,
                        'from'      => $from,
                        'to'        => $to,
                        'pulseFrom' => $pulseFrom,
                        'pulseTo'   => $pulseTo,
                        'temporal'  => true,
                    ];
                }

                $sliced = $memories->take($limit);

                $results = $sliced->map(fn (VectorMemory $m) => [
                    'document'        => $m,
                    'memory'          => $m,
                    'similarity'      => 1.0,
                    'composite_score' => 1.0,
                    'source'          => 'temporal',
                ])->all();

                if ($config['track_access'] ?? true) {
                    $this->updateAccessStats(array_column($results, 'memory'));
                }

                return [
                    'success'        => true,
                    'message'        => 'Found ' . count($results) . ' memories in filter window.',
                    'results'        => $results,
                    'total_searched' => $memories->count(),
                    'domains'        => $domains,
                    'from'           => $from,
                    'to'             => $to,
                    'pulseFrom'      => $pulseFrom,
                    'pulseTo'        => $pulseTo,
                    'temporal'       => true,
                    'embedding_used' => false,
                ];
            }

            $searchLimit = $config['search_limit'] ?? 5;
            $chainDepth  = $config['chain_depth']  ?? 3;
            $threshold   = $this->embeddingService->threshold($preset, $config['similarity_threshold'] ?? 0.2);
            $linkFloor   = $this->embeddingService->linkThreshold($preset, self::GRAPH_EDGE_THRESHOLD);
            $model       = $this->embeddingService->modelKey($preset);

            // ── Step 1: embed the query ──────────────────────────────────────
            $queryEmbedding = $this->embeddingService->embed($cleanQuery, $preset);

            $fallbackConfig = array_merge($config, [
                'domains'    => $domains,
                'from'       => $from,
                'to'         => $to,
                'pulse_from' => $pulseFrom,
                'pulse_to'   => $pulseTo,
            ]);

            if ($queryEmbedding === null) {
                $this->logger->info('EmbeddingAssociativeVectorMemoryService: no embedding — falling back.', [
                    'preset_id' => $preset->id,
                ]);
                return $this->fallbackSearch($preset, $cleanQuery, $fallbackConfig);
            }

            // ── Step 1b: stream the window, keep the query neighbourhood ─────
            // Constant memory: only id + embedding (+ created_at for pulse) are
            // read, chunk by chunk; the best CANDIDATE_POOL_SIZE survive.
            $rowFilter = $this->pulseRowFilter($memQuery);

            $scan = $this->scanEmbeddingTopK(
                query:         EmbeddingCompat::compatible($this->memoryBaseQuery($preset, $memQuery), $model),
                vectors:       ['q' => $queryEmbedding],
                keep:          self::CANDIDATE_POOL_SIZE,
                minSimilarity: -1.0,
                columns:       ['created_at'],
                accept:        $rowFilter,
            );
            $poolScores       = $scan['top']['q'] ?? [];
            $withoutEmbedding = $this->loadWithoutEmbedding($preset, $memQuery, $model);
            $totalSearched    = $scan['scanned'] + $withoutEmbedding->count();

            if ($totalSearched === 0) {
                return [
                    'success'   => true,
                    'message'   => $this->describeEmptyResult($domains, $from, $to, $pulseFrom, $pulseTo),
                    'results'   => [],
                    'domains'   => $domains,
                    'from'      => $from,
                    'to'        => $to,
                    'pulseFrom' => $pulseFrom,
                    'pulseTo'   => $pulseTo,
                    'temporal'  => false,
                ];
            }

            if (empty($poolScores)) {
                return $this->fallbackSearch($preset, $cleanQuery, $fallbackConfig);
            }

            // ── Step 1c: global neighbourhoods of the would-be seeds ─────────
            // The first associative hop must be able to reach memories that
            // are NOT close to the query itself — that is the point of the
            // walk. So each seed gets its own streamed top-K over the whole
            // window, not just over the query pool.
            $seedIds = array_slice(
                array_keys(array_filter($poolScores, fn (float $s) => $s >= $threshold)),
                0,
                $searchLimit
            );

            $neighbourIds = [];
            if (!empty($seedIds)) {
                $seedVectors = [];
                foreach ($this->vectorMemoryModel->newQuery()->whereIn('id', $seedIds)->get(['id', 'embedding']) as $seed) {
                    if (!empty($seed->embedding)) {
                        $seedVectors[$seed->id] = $seed->embedding;
                    }
                }

                $hopScan = $this->scanEmbeddingTopK(
                    query:         EmbeddingCompat::compatible($this->memoryBaseQuery($preset, $memQuery), $model),
                    vectors:       $seedVectors,
                    keep:          self::MAX_NEIGHBOURS_PER_NODE + 1, // +1: the seed finds itself
                    minSimilarity: $linkFloor,
                    columns:       ['created_at'],
                    accept:        $rowFilter,
                );
                foreach ($hopScan['top'] as $scores) {
                    foreach (array_keys($scores) as $id) {
                        $neighbourIds[$id] = true;
                    }
                }
            }

            $candidateIds  = array_values(array_unique(array_merge(
                array_keys($poolScores),
                array_keys($neighbourIds)
            )));
            $withEmbedding = $this->vectorMemoryModel->newQuery()
                ->whereIn('id', $candidateIds)
                ->orderBy('id')
                ->get()
                ->filter(fn ($m) => !empty($m->embedding))
                ->values();

            if ($withEmbedding->isEmpty()) {
                return $this->fallbackSearch($preset, $cleanQuery, $fallbackConfig);
            }

            // ── Step 2: initial cosine retrieval ─────────────────────────────
            $initialScores = $this->computeCosineScores($queryEmbedding, $withEmbedding);
            arsort($initialScores);

            $seedIndices = array_keys(
                array_filter($initialScores, fn ($s) => $s >= $threshold)
            );

            if (empty($seedIndices)) {
                return $this->buildResultWithTfIdfSupplement(
                    [],
                    $withoutEmbedding,
                    $cleanQuery,
                    $searchLimit,
                    $config
                );
            }

            $seedIndices = array_slice($seedIndices, 0, $searchLimit);

            // ── Step 3: lazy adjacency over the candidate set ────────────────
            // Edges are computed only for nodes the walk actually expands, and
            // memoized for this search. Building the full O(K²) graph up front
            // costs seconds in PHP once the candidate set is query-specific.
            $vectors = $withEmbedding->map(fn ($m) => $m->embedding)->all();
            $adj     = [];
            $neighboursOf = function (int $nodeIdx) use (&$adj, $vectors, $linkFloor): array {
                if (isset($adj[$nodeIdx])) {
                    return $adj[$nodeIdx];
                }
                $neighbours = [];
                foreach ($vectors as $j => $vec) {
                    if ($j === $nodeIdx) {
                        continue;
                    }
                    $sim = $this->embeddingService->cosineSimilarity($vectors[$nodeIdx], $vec);
                    if ($sim >= $linkFloor) {
                        $neighbours[] = ['index' => $j, 'weight' => $sim];
                    }
                }
                usort($neighbours, fn ($a, $b) => $b['weight'] <=> $a['weight']);
                return $adj[$nodeIdx] = array_slice($neighbours, 0, self::MAX_NEIGHBOURS_PER_NODE);
            };

            // ── Step 4: graph walk ───────────────────────────────────────────
            // Relevance alone travels along the links. Carrying the composite score
            // instead multiplied the access weight at every hop.
            $relevance = [];
            $visited   = [];
            $frontier  = $seedIndices;

            foreach ($seedIndices as $idx) {
                $memory          = $withEmbedding[$idx];
                $relevance[$idx] = $initialScores[$idx];
                $visited[$idx]   = $this->compositeScore(
                    $initialScores[$idx],
                    $memory->access_count ?? 0,
                    $memory->last_accessed_at,
                    $memory->created_at,
                );
            }

            for ($hop = 0; $hop < $chainDepth; $hop++) {
                $nextFrontier = [];

                foreach ($frontier as $nodeIdx) {
                    foreach ($neighboursOf($nodeIdx) as $edge) {
                        $nIdx   = $edge['index'];
                        $weight = $edge['weight'];

                        if (isset($visited[$nIdx])) {
                            continue;
                        }

                        $memory    = $withEmbedding[$nIdx];
                        $propScore = $relevance[$nodeIdx] * $weight;
                        $score     = $this->compositeScore(
                            $propScore,
                            $memory->access_count ?? 0,
                            $memory->last_accessed_at,
                            $memory->created_at,
                        );

                        $relevance[$nIdx] = $propScore;
                        $visited[$nIdx]   = $score;
                        $nextFrontier[] = $nIdx;
                    }
                }

                if (empty($nextFrontier)) {
                    break;
                }

                // Beam: only the strongest nodes are expanded further. Scores
                // decay multiplicatively per hop, so weak frontier nodes could
                // not reach the top results anyway — they only cost time.
                usort($nextFrontier, fn ($a, $b) => $visited[$b] <=> $visited[$a]);
                $frontier = array_slice($nextFrontier, 0, self::WALK_BEAM_WIDTH);
            }

            // ── Step 5: rank and assemble results ────────────────────────────
            arsort($visited);

            $results = [];
            foreach (array_slice($visited, 0, $searchLimit, true) as $idx => $score) {
                $memory    = $withEmbedding[$idx];
                $results[] = [
                    'document'        => $memory,
                    'memory'          => $memory,
                    'similarity'      => $initialScores[$idx] ?? null,
                    'composite_score' => $score,
                    'source'          => in_array($idx, $seedIndices, true) ? 'embedding_graph' : 'embedding_graph_hop',
                ];
            }

            // ── Step 5.5: cross-domain bridge hop (optional) ─────────────────────
            $crossDomainResults = [];

            if ($config['cross_domain_bridges'] ?? false) {
                // Only makes sense when domain filter is active AND we have results
                if (!empty($domains) && count($results) > 0) {
                    // Build anchor list: for each top result, locate its index inside
                    // $withEmbedding (we need the embedding) AND carry its composite_score
                    // (so bridge scores propagate correctly from the actual anchor).
                    //
                    // Bug fix: previously this code mixed two different index spaces —
                    // position in $results (0..K) vs index in $withEmbedding (0..N).
                    // Now we keep them as named fields and never confuse them.
                    $anchors = [];
                    foreach ($results as $r) {
                        if (count($anchors) >= 3) {
                            break;
                        }
                        $memId  = $r['memory']->id;
                        $weIdx  = $withEmbedding->search(fn ($m) => $m->id === $memId);
                        if ($weIdx === false) {
                            continue;
                        }
                        $anchors[] = [
                            'we_idx'    => $weIdx,
                            'composite' => $r['composite_score'] ?? $r['similarity'] ?? 0,
                        ];
                    }

                    if (!empty($anchors)) {
                        // Stream records from OTHER domains; keep the closest
                        // few per anchor instead of loading them all.
                        $anchorVectors = [];
                        foreach ($anchors as $i => $anchor) {
                            $anchorVectors[$i] = $withEmbedding[$anchor['we_idx']]->embedding;
                        }

                        $bridgeScan = $this->scanEmbeddingTopK(
                            query:         EmbeddingCompat::compatible(
                                $this->vectorMemoryModel->newQuery()
                                    ->where('preset_id', $preset->id)
                                    ->whereNotIn('domain', $domains),
                                $model
                            ),
                            vectors:       $anchorVectors,
                            keep:          4,
                            minSimilarity: $linkFloor,
                        );

                        $bridgeIds = [];
                        foreach ($bridgeScan['top'] as $scores) {
                            foreach (array_keys($scores) as $id) {
                                $bridgeIds[$id] = true;
                            }
                        }

                        $otherMemories = empty($bridgeIds)
                            ? collect()
                            : $this->vectorMemoryModel->newQuery()
                                ->whereIn('id', array_keys($bridgeIds))
                                ->get()
                                ->keyBy('id');

                        if ($otherMemories->isNotEmpty()) {
                            $seenBridgeIds = array_map(fn ($r) => $r['memory']->id, $results);

                            foreach ($anchors as $i => $anchor) {
                                $anchorComposite = $anchor['composite'];

                                foreach ($bridgeScan['top'][$i] ?? [] as $otherId => $sim) {
                                    $other = $otherMemories->get($otherId);
                                    if ($other === null || in_array($other->id, $seenBridgeIds, true)) {
                                        continue;
                                    }

                                    $crossDomainResults[] = [
                                        'document'        => $other,
                                        'memory'          => $other,
                                        'similarity'      => $sim,
                                        // Propagate anchor's composite × bridge strength —
                                        // strong anchor + strong link = strong bridge score.
                                        'composite_score' => $anchorComposite * $sim,
                                        'source'          => 'cross_domain_bridge',
                                    ];
                                    $seenBridgeIds[] = $other->id;
                                }
                            }

                            // Sort by composite score, take top 2 bridges
                            usort($crossDomainResults, fn ($a, $b) => $b['composite_score'] <=> $a['composite_score']);
                            $crossDomainResults = array_slice($crossDomainResults, 0, 2);
                        }
                    }
                }
            }

            // Bridges are an AUGMENTATION, not a search result. We run TF-IDF
            // supplement on the main results first (so the K-budget is spent on
            // the actual semantic core), then append bridges on top.
            $result = $this->buildResultWithTfIdfSupplement(
                $results,
                $withoutEmbedding,
                $cleanQuery,
                $searchLimit,
                $config
            );

            // Append bridges after the main results without competing for the
            // limit budget. Their position in the list signals "extra, related".
            if (!empty($crossDomainResults)) {
                $result['results'] = array_merge($result['results'], $crossDomainResults);
            }

            // ── Step 7: update access stats ──────────────────────────────────
            if ($config['track_access'] ?? true) {
                $this->updateAccessStats(collect($result['results'])->pluck('memory')->all());
            }

            return array_merge($result, [
                'total_searched'     => $totalSearched,
                'embedding_used'     => true,
                'graph_nodes'        => count($visited),
                'graph_candidates'   => $withEmbedding->count(),
                'cross_domain'       => !empty($crossDomainResults),
                'cross_domain_count' => count($crossDomainResults),
                'domains'            => $domains,
                'from'               => $from,
                'to'                 => $to,
                'pulseFrom'          => $pulseFrom,
                'pulseTo'            => $pulseTo,
                'temporal'           => false,
            ]);

        } catch (\Throwable $e) {
            $this->logger->error('EmbeddingAssociativeVectorMemoryService::search error: ' . $e->getMessage(), [
                'preset_id' => $preset->id,
            ]);
            return $this->fallbackSearch($preset, $query, $config);
        }
    }

    // ── Scoring ───────────────────────────────────────────────────────────────

    /**
     * Compute cosine similarity between query embedding and all memory embeddings.
     *
     * @param  float[]  $queryEmbedding
     * @param  \Illuminate\Support\Collection  $memories
     * @return array<int, float>  index → similarity
     */
    private function computeCosineScores(array $queryEmbedding, \Illuminate\Support\Collection $memories): array
    {
        $scores = [];

        foreach ($memories as $idx => $memory) {
            $scores[$idx] = $this->embeddingService->cosineSimilarity(
                $queryEmbedding,
                $memory->embedding,
            );
        }

        return $scores;
    }

    /**
     * Composite score: base_score * access_weight * time_weight. For ranking only —
     * not a similarity, never shown as one.
     * Mirrors VectorMemoryAssociativeService::computeCompositeScore().
     */
    private function compositeScore(
        float       $baseScore,
        int         $accessCount,
        Carbon|null $lastAccessedAt,
        Carbon|null $createdAt,
    ): float {
        // How often it was recalled is a hint, not a reason: at most +15%, so a
        // popular memory cannot outrank a clearly closer one. Being recalled many
        // times within a few days counts for less, but never pushes it down.
        $ageInDays  = $createdAt ? max(1, $createdAt->diffInDays(now())) : 1;
        $saturation = 1.0 / (1.0 + ($accessCount / $ageInDays) * self::SATURATION_PENALTY_FACTOR);
        $popularity = min(1.0, log(1 + $accessCount) / log(101));
        $accessWeight = 1.0 + self::ACCESS_BOOST * $popularity * $saturation;

        // Freshness of the last touch — last recall, or creation if never
        // recalled. A tie-breaker between TIME_WEIGHT_FLOOR and 1.0, not a
        // gate: a strong old match still beats a weak fresh one.
        $lastTouch = $lastAccessedAt ?? $createdAt;
        if ($lastTouch === null) {
            $timeWeight = 1.0;
        } else {
            $lambda     = log(2) / self::TIME_DECAY_HALF_LIFE_DAYS;
            // Carbon 3: now()->diffInHours($past) is NEGATIVE — measure forward.
            $daysSince  = max(0.0, $lastTouch->diffInHours(now())) / 24.0;
            $timeWeight = self::TIME_WEIGHT_FLOOR + (1.0 - self::TIME_WEIGHT_FLOOR) * exp(-$lambda * $daysSince);
        }

        return $baseScore * $accessWeight * $timeWeight;
    }

    // ── Access stats ──────────────────────────────────────────────────────────

    /**
     * Increment access_count, update last_accessed_at, and slightly boost importance
     * for memories that acted as graph bridges (long-term potentiation analogy).
     *
     * @param  VectorMemory[]  $memories
     */
    private function updateAccessStats(array $memories): void
    {
        foreach ($memories as $memory) {
            try {
                $memory->update([
                    'access_count'     => ($memory->access_count ?? 0) + 1,
                    'last_accessed_at' => now(),
                    'importance'       => min(
                        self::MAX_IMPORTANCE,
                        ($memory->importance ?? 1.0) + self::CHAIN_IMPORTANCE_BOOST
                    ),
                ]);
            } catch (\Throwable $e) {
                $this->logger->warning(
                    'EmbeddingAssociativeVectorMemoryService: failed to update access stats.',
                    ['memory_id' => $memory->id, 'error' => $e->getMessage()]
                );
            }
        }
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    /**
     * Merge embedding graph results with TF-IDF results for records that
     * have no embedding yet, up to $searchLimit total.
     */
    private function buildResultWithTfIdfSupplement(
        array  $embeddingResults,
        \Illuminate\Support\Collection $withoutEmbedding,
        string $query,
        int    $searchLimit,
        array  $config,
    ): array {
        $results = $embeddingResults;

        if ($withoutEmbedding->isNotEmpty() && count($results) < $searchLimit) {
            $seenIds   = array_map(fn ($r) => $r['memory']->id, $results);
            $remaining = $searchLimit - count($results);

            $tfidf = $this->tfIdfService->findSimilar(
                $query,
                $withoutEmbedding,
                $remaining,
                $config['similarity_threshold'] ?? 0.1,
                $config['boost_recent'] ?? true,
            );

            foreach ($tfidf as $r) {
                if (!in_array($r['document']->id, $seenIds, true)) {
                    $seenIds[] = $r['document']->id; // prevent intra-tfidf dupes
                    $results[] = array_merge($r, [
                        'memory' => $r['document'],
                        'source' => 'tfidf_fallback',
                    ]);
                }
            }
        }

        usort(
            $results,
            fn ($a, $b) =>
            ($b['composite_score'] ?? $b['similarity']) <=> ($a['composite_score'] ?? $a['similarity'])
        );

        return [
            'success' => true,
            'message' => 'Found ' . count($results) . ' memories via embedding-associative search.',
            'results' => array_slice($results, 0, $searchLimit),
        ];
    }

    /**
     * Graceful degradation: try parent (embedding flat search), which itself
     * falls through to TF-IDF if embedding is unavailable.
     *
     * The caller must pass the already-cleaned query — parent will not re-parse
     * inline prefixes (filters travel via $config keys).
     */
    private function fallbackSearch(AiPreset $preset, string $query, array $config): array
    {
        return parent::searchVectorMemories($preset, $query, $config);
    }
}
