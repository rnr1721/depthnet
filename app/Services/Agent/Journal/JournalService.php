<?php

namespace App\Services\Agent\Journal;

use App\Contracts\Agent\Capabilities\EmbeddingServiceInterface;
use App\Contracts\Agent\Journal\JournalServiceInterface;
use App\Contracts\Agent\Plugins\PluginMetadataServiceInterface;
use App\Contracts\Agent\Plugins\TfIdfServiceInterface;
use App\Contracts\Agent\PulseServiceInterface;
use App\Contracts\Agent\Search\SearchDateParserInterface;
use App\Models\AiPreset;
use App\Models\JournalEntry;
use App\Services\Agent\Capabilities\Embedding\EmbeddingCompat;
use App\Services\Agent\Capabilities\Embedding\Traits\ScansEmbeddingsTopK;
use App\Services\Agent\Plugins\RhythmPlugin;
use App\Services\Agent\Search\Concerns\ParsesPulseRange;
use App\Services\Agent\Search\ParsedSearchQuery;
use Illuminate\Support\Carbon;
use Psr\Log\LoggerInterface;

/**
 * JournalService
 *
 * Episodic memory for AI agents — a chronological, semantically searchable
 * chronicle of events. Unlike VectorMemory (crystallized insights),
 * the journal records *what happened*: actions, decisions, errors,
 * interactions, reflections.
 *
 * Search modes:
 *   - Semantic only:       "worked on database"
 *   - Date only:           "2024-03-15" / "yesterday" / "last week" / "сегодня"
 *   - Date + semantic:     "2024-03-15 | worked on database"
 *   - Pulse + semantic:    "pulse:0-300 | morning reflections"
 *   - Pulse + date:        "pulse:800-200 | yesterday | ..."  (any order of prefixes)
 *
 * Date expression parsing is delegated to SearchDateParserInterface, which
 * is shared with VectorMemory so both services understand the same DSL
 * across the same set of languages.
 *
 * Pulse filtering (circadian position in the day, 0..999) is peeled off the
 * query BEFORE date parsing via ParsesPulseRange, then applied in-memory to
 * the fetched entries (pulse is derived from recorded_at, not a stored
 * column). The range may wrap midnight (pulse:800-200).
 *
 * Similarity engine:
 *   - If the preset has an embedding capability configured → cosine similarity
 *   - Otherwise → TF-IDF keyword similarity (automatic fallback)
 */
class JournalService implements JournalServiceInterface
{
    use ParsesPulseRange;
    use ScansEmbeddingsTopK;

    /**
     * Valid event types.
     */
    public const TYPES = ['action', 'reflection', 'decision', 'error', 'observation', 'interaction'];

    /**
     * Valid outcomes.
     */
    public const OUTCOMES = ['success', 'failure', 'pending'];

    /**
     * Columns read when the embedding is not needed. The embedding JSON is
     * by far the heaviest part of a row — leaving it out keeps listings and
     * the TF-IDF fallback light.
     */
    private const LIST_COLUMNS = [
        'id', 'preset_id', 'recorded_at', 'type', 'summary', 'details',
        'outcome', 'tfidf_vector', 'created_at', 'updated_at',
    ];

    /**
     * TF-IDF fallback (no embedding capability, or embedding search found
     * nothing) looks at this many most recent entries at most.
     */
    private const TFIDF_FALLBACK_WINDOW = 2000;

    /** Lowest recency weight an old entry keeps (see timeDecay). */
    private const TIME_WEIGHT_FLOOR = 0.7;

    public function __construct(
        protected TfIdfServiceInterface          $tfIdfService,
        protected EmbeddingServiceInterface      $embeddingService,
        protected JournalEntry                   $journalModel,
        protected LoggerInterface                $logger,
        protected SearchDateParserInterface      $searchDateParser,
        protected PulseServiceInterface          $pulseService,
        protected PluginMetadataServiceInterface $pluginMetadata,
    ) {
    }

    // -------------------------------------------------------------------------
    // Write
    // -------------------------------------------------------------------------

    /**
     * Add a new journal entry.
     *
     * TF-IDF vector is always computed.
     * Embedding is computed when the preset has an embedding capability configured.
     *
     * Format: "type | summary" or "type | summary | details"
     * Outcome can be appended: "type | summary | details | outcome:success"
     */
    public function addEntry(AiPreset $preset, string $content): array
    {
        try {
            $content = trim($content);
            if (empty($content)) {
                return ['success' => false, 'message' => 'Journal entry cannot be empty.'];
            }

            $parsed = $this->parseEntryContent($content);

            $text   = $parsed['summary'] . ' ' . ($parsed['details'] ?? '');
            $vector = $this->tfIdfService->vectorize($text);

            $entry = $this->journalModel->create([
                'preset_id'    => $preset->id,
                'recorded_at'  => now(),
                'type'         => $parsed['type'],
                'summary'      => $parsed['summary'],
                'details'      => $parsed['details'],
                'outcome'      => $parsed['outcome'],
                'tfidf_vector' => $vector,
            ]);

            // Attach embedding asynchronously after record is created.
            // Fire-and-forget: failure doesn't break journal write.
            $this->attachEmbedding($entry, $text, $preset);

            $outcomeStr = $entry->outcome ? " [{$entry->outcome}]" : '';
            return [
                'success' => true,
                'message' => "Journal entry #{$entry->id} recorded [{$entry->type}]{$outcomeStr}: {$entry->summary}",
                'entry'   => $entry,
            ];

        } catch (\Throwable $e) {
            $this->logger->error('JournalService::addEntry error: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Error recording journal entry: ' . $e->getMessage()];
        }
    }

    // -------------------------------------------------------------------------
    // Read
    // -------------------------------------------------------------------------

    /**
     * Get recent entries.
     */
    public function recent(AiPreset $preset, int $limit = 10): array
    {
        try {
            $limit   = max(1, min(50, $limit));
            $entries = $this->journalModel
                ->forPreset($preset->id)
                ->recent($limit)
                ->get();

            if ($entries->isEmpty()) {
                return ['success' => true, 'message' => 'Journal is empty.'];
            }

            return ['success' => true, 'message' => $this->formatEntries($entries->all(), "Recent {$limit} journal entries", $preset)];

        } catch (\Throwable $e) {
            $this->logger->error('JournalService::recent error: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Error reading journal: ' . $e->getMessage()];
        }
    }

    /**
     * Show full details of a single entry.
     */
    public function show(AiPreset $preset, int $id): array
    {
        try {
            $entry = $this->journalModel->forPreset($preset->id)->find($id);

            if (!$entry) {
                return ['success' => false, 'message' => "Journal entry #{$id} not found."];
            }

            return ['success' => true, 'message' => $this->formatEntryFull($entry)];

        } catch (\Throwable $e) {
            $this->logger->error('JournalService::show error: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Error reading entry: ' . $e->getMessage()];
        }
    }

    /**
     * Semantic search — finds entries by meaning.
     * Optionally filtered to a date or date range, and/or a pulse range.
     *
     * Uses embedding cosine similarity when available, falls back to TF-IDF.
     */
    public function search(AiPreset $preset, string $query, int $limit = 10): array
    {
        try {
            // Peel pulse prefix first — date parser doesn't understand "pulse:".
            [$pulseFrom, $pulseTo, $queryAfterPulse] = $this->extractPulseRange($query);

            $parsed = $this->searchDateParser->parse($queryAfterPulse);

            $dbQuery = $this->journalModel->forPreset($preset->id);

            if ($parsed->hasTimeFilter()) {
                $dbQuery->between($parsed->from, $parsed->to);
            }

            // Cheap emptiness check — never load the whole journal for it.
            if (!(clone $dbQuery)->exists()) {
                $dateStr  = $parsed->hasTimeFilter() ? ' for the specified date' : '';
                $pulseStr = ($pulseFrom !== null || $pulseTo !== null) ? ' in that pulse range' : '';
                return ['success' => true, 'message' => "No journal entries found{$dateStr}{$pulseStr}."];
            }

            if ($parsed->hasSemanticQuery()) {
                $matched = array_column(
                    $this->semanticSearch($dbQuery, $pulseFrom, $pulseTo, $parsed->query, $limit, $preset),
                    'entry'
                );

                if (empty($matched)) {
                    return ['success' => true, 'message' => "No entries matching \"{$parsed->query}\" found."];
                }

                $header = "Journal search: \"{$parsed->query}\""
                    . ($parsed->hasTimeFilter() ? ' (date filtered)' : '')
                    . $this->pulseHeaderNote($pulseFrom, $pulseTo);
                return ['success' => true, 'message' => $this->formatEntries($matched, $header, $preset)];
            }

            $entries = $this->chronological($dbQuery, $pulseFrom, $pulseTo, $limit);

            if ($entries->isEmpty()) {
                return ['success' => true, 'message' => 'No journal entries found in that pulse range.'];
            }

            // Date/pulse-only: return chronological results
            $limited = $entries->all();
            $header  = $this->buildListingHeader($parsed, $pulseFrom, $pulseTo);
            return ['success' => true, 'message' => $this->formatEntries($limited, $header, $preset)];

        } catch (\Throwable $e) {
            $this->logger->error('JournalService::search error: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Error searching journal: ' . $e->getMessage()];
        }
    }

    /**
     * Search and return raw JournalEntry objects — used by RAG enricher.
     *
     * @return \App\Models\JournalEntry[]
     */
    public function searchEntries(AiPreset $preset, string $query, int $limit = 3): array
    {
        return array_column($this->searchEntriesScored($preset, $query, $limit), 'entry');
    }

    /**
     * {@inheritDoc}
     */
    public function searchEntriesScored(AiPreset $preset, string $query, int $limit = 3): array
    {
        try {
            [$pulseFrom, $pulseTo, $queryAfterPulse] = $this->extractPulseRange($query);

            $parsed = $this->searchDateParser->parse($queryAfterPulse);

            $dbQuery = $this->journalModel->forPreset($preset->id);

            if ($parsed->hasTimeFilter()) {
                $dbQuery->between($parsed->from, $parsed->to);
            }

            if ($parsed->hasSemanticQuery()) {
                return $this->semanticSearch($dbQuery, $pulseFrom, $pulseTo, $parsed->query, $limit, $preset);
            }

            return $this->chronological($dbQuery, $pulseFrom, $pulseTo, $limit)
                ->map(fn (JournalEntry $e) => ['entry' => $e, 'similarity' => null])
                ->all();

        } catch (\Throwable $e) {
            $this->logger->error('JournalService::searchEntries error: ' . $e->getMessage());
            return [];
        }
    }

    public function fetchNeighbours(AiPreset $preset, array $entryIds, int $window = 1): array
    {
        if (empty($entryIds) || $window < 1) {
            return [];
        }

        // Load anchors to get their recorded_at timestamps
        $anchors = $this->journalModel
            ->forPreset($preset->id)
            ->whereIn('id', $entryIds)
            ->get(['id', 'recorded_at'])
            ->keyBy('id');

        if ($anchors->isEmpty()) {
            return [];
        }

        $neighbours = [];

        foreach ($anchors as $anchorId => $anchor) {
            $before = $this->journalModel
                ->forPreset($preset->id)
                ->where('recorded_at', '<', $anchor->recorded_at)
                ->whereNotIn('id', $entryIds)
                ->orderBy('recorded_at', 'desc')
                ->limit($window)
                ->get();

            $after = $this->journalModel
                ->forPreset($preset->id)
                ->where('recorded_at', '>', $anchor->recorded_at)
                ->whereNotIn('id', $entryIds)
                ->orderBy('recorded_at', 'asc')
                ->limit($window)
                ->get();

            foreach ([...$before, ...$after] as $entry) {
                if (!isset($neighbours[$entry->id])) {
                    $entry->neighbour_of = [$anchorId];
                    $neighbours[$entry->id] = $entry;
                } else {
                    // Entry is neighbour of multiple anchors — merge
                    $neighbours[$entry->id]->setAttribute(
                        'neighbour_of',
                        array_merge($neighbours[$entry->id]->neighbour_of ?? [], [$anchorId])
                    );
                }
            }
        }

        return $neighbours;
    }

    // -------------------------------------------------------------------------
    // Delete / Clear
    // -------------------------------------------------------------------------

    public function delete(AiPreset $preset, int $id): array
    {
        try {
            $deleted = $this->journalModel->forPreset($preset->id)->where('id', $id)->delete();

            if (!$deleted) {
                return ['success' => false, 'message' => "Journal entry #{$id} not found."];
            }

            return ['success' => true, 'message' => "Journal entry #{$id} deleted."];

        } catch (\Throwable $e) {
            $this->logger->error('JournalService::delete error: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Error deleting entry: ' . $e->getMessage()];
        }
    }

    public function clear(AiPreset $preset): array
    {
        try {
            $count = $this->journalModel->forPreset($preset->id)->count();
            $this->journalModel->forPreset($preset->id)->delete();

            return ['success' => true, 'message' => "Journal cleared. {$count} entries removed."];

        } catch (\Throwable $e) {
            $this->logger->error('JournalService::clear error: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Error clearing journal: ' . $e->getMessage()];
        }
    }

    // -------------------------------------------------------------------------
    // Pulse filtering
    // -------------------------------------------------------------------------

    /**
     * Apply the circadian pulse filter to a fetched entry collection.
     * No-op when neither bound is set. Filtering is in-memory because pulse
     * position is derived from recorded_at, not stored.
     *
     * @param  \Illuminate\Support\Collection  $entries
     * @return \Illuminate\Support\Collection
     */
    private function applyPulseFilter(\Illuminate\Support\Collection $entries, ?int $pulseFrom, ?int $pulseTo): \Illuminate\Support\Collection
    {
        if ($pulseFrom === null && $pulseTo === null) {
            return $entries;
        }

        return $entries->filter(
            fn (JournalEntry $e) => $this->momentMatchesPulseRange(
                $e->recorded_at,
                $pulseFrom,
                $pulseTo,
                $this->pulseService,
            )
        )->values();
    }

    /**
     * Short " (pulse N-M)" note for search headers, or '' when no pulse filter.
     */
    private function pulseHeaderNote(?int $pulseFrom, ?int $pulseTo): string
    {
        if ($pulseFrom === null && $pulseTo === null) {
            return '';
        }

        if ($pulseFrom !== null && $pulseTo !== null) {
            $cross = ($pulseFrom > $pulseTo) ? ', across midnight' : '';
            return " (pulse {$pulseFrom}-{$pulseTo}{$cross})";
        }

        if ($pulseFrom !== null) {
            return " (pulse from {$pulseFrom})";
        }

        return " (pulse up to {$pulseTo})";
    }

    /**
     * Build the header line for a date/pulse-only listing (no semantic query).
     */
    private function buildListingHeader(ParsedSearchQuery $parsed, ?int $pulseFrom, ?int $pulseTo): string
    {
        if ($parsed->hasTimeFilter()) {
            return 'Journal entries for ' . $parsed->describeTimeFilter() . $this->pulseHeaderNote($pulseFrom, $pulseTo);
        }

        if ($pulseFrom !== null || $pulseTo !== null) {
            return 'Journal entries' . $this->pulseHeaderNote($pulseFrom, $pulseTo);
        }

        return 'Journal entries';
    }

    // -------------------------------------------------------------------------
    // Semantic search (embedding or TF-IDF)
    // -------------------------------------------------------------------------

    /**
     * Newest entries of the filtered window, pulse applied.
     *
     * Without a pulse range the limit goes to SQL. Pulse derives from
     * recorded_at in PHP, so then entries are read newest-first in chunks
     * until enough match — never the whole journal at once.
     *
     * @param  \Illuminate\Database\Eloquent\Builder $dbQuery
     */
    private function chronological($dbQuery, ?int $pulseFrom, ?int $pulseTo, int $limit): \Illuminate\Support\Collection
    {
        if ($pulseFrom === null && $pulseTo === null) {
            return (clone $dbQuery)->orderBy('recorded_at', 'desc')->limit($limit)->get(self::LIST_COLUMNS);
        }

        $found  = collect();
        $offset = 0;
        $chunk  = 200;

        do {
            $batch = (clone $dbQuery)
                ->orderBy('recorded_at', 'desc')
                ->orderBy('id', 'desc')
                ->offset($offset)
                ->limit($chunk)
                ->get(self::LIST_COLUMNS);

            $found   = $found->merge($this->applyPulseFilter($batch, $pulseFrom, $pulseTo));
            $offset += $chunk;
        } while ($batch->count() === $chunk && $found->count() < $limit);

        return $found->take($limit)->values();
    }

    /**
     * Semantic similarity search over the filtered journal window.
     *
     * Strategy:
     *  1. If preset has embedding capability → stream stored embeddings
     *     (constant memory, see ScansEmbeddingsTopK), score cosine × time
     *     decay, keep the top $limit; TF-IDF supplement for entries that have
     *     no embedding (a small set)
     *  2. No embedding capability / nothing found → TF-IDF over the most
     *     recent TFIDF_FALLBACK_WINDOW entries, read without the embedding
     *     column (the heavy part of a row)
     *
     * @param  \Illuminate\Database\Eloquent\Builder $dbQuery  Filtered, unordered
     * @return array<int, array{entry: JournalEntry, similarity: ?float}>
     *         similarity = raw embedding cosine, null for TF-IDF matches
     *         (a different scale — not comparable, not shown as a percentage)
     */
    private function semanticSearch(
        $dbQuery,
        ?int     $pulseFrom,
        ?int     $pulseTo,
        string   $query,
        int      $limit,
        AiPreset $preset,
    ): array {
        $hasPulse  = ($pulseFrom !== null || $pulseTo !== null);
        $rowFilter = $hasPulse
            ? fn (object $row): bool => $this->momentMatchesPulseRange(
                Carbon::parse($row->recorded_at),
                $pulseFrom,
                $pulseTo,
                $this->pulseService,
            )
            : null;

        // ── Try embedding search ──────────────────────────────────────────────
        if ($this->embeddingService->isAvailable($preset)) {
            $queryEmbedding = $this->embeddingService->embed($query, $preset);

            if ($queryEmbedding !== null) {
                $model = $this->embeddingService->modelKey($preset);
                $raw   = []; // id => raw cosine, for display

                $scan = $this->scanEmbeddingTopK(
                    query:         EmbeddingCompat::compatible(clone $dbQuery, $model),
                    vectors:       ['q' => $queryEmbedding],
                    keep:          $limit,
                    minSimilarity: $this->embeddingService->threshold($preset, 0.2),
                    columns:       ['recorded_at'],
                    accept:        $rowFilter,
                    rescore:       function (object $row, float $sim) use (&$raw): float {
                        $raw[(int) $row->id] = $sim;
                        return $sim * $this->timeDecay(Carbon::parse($row->recorded_at));
                    },
                );
                $topScores = $scan['top']['q'] ?? [];

                $results = [];
                if (!empty($topScores)) {
                    $byId = $this->journalModel->newQuery()
                        ->whereIn('id', array_keys($topScores))
                        ->get()
                        ->keyBy('id');
                    foreach ($topScores as $id => $score) {
                        if ($byId->has($id)) {
                            $results[] = [
                                'entry'      => $byId->get($id),
                                'score'      => $score,
                                'similarity' => $raw[$id] ?? null,
                            ];
                        }
                    }
                }

                // TF-IDF supplement for entries without embedding
                if (count($results) < $limit) {
                    $withoutEmbedding = $this->applyPulseFilter(
                        EmbeddingCompat::incompatible(clone $dbQuery, $model)->get(),
                        $pulseFrom,
                        $pulseTo
                    );

                    if ($withoutEmbedding->isNotEmpty()) {
                        $seenIds   = array_map(fn ($r) => $r['entry']->id, $results);
                        $remaining = $limit - count($results);

                        $tfidf = $this->tfIdfService->findSimilar(
                            $query,
                            $withoutEmbedding,
                            $remaining,
                            0.05,
                            false
                        );

                        foreach ($tfidf as $r) {
                            if (!in_array($r['document']->id, $seenIds, true)) {
                                $seenIds[] = $r['document']->id;
                                $results[] = [
                                    'entry'      => $r['document'],
                                    'score'      => $r['similarity'] * $this->timeDecay($r['document']->recorded_at),
                                    'similarity' => null,
                                ];
                            }
                        }
                    }
                }

                if (!empty($results)) {
                    return array_map(fn ($r) => ['entry' => $r['entry'], 'similarity' => $r['similarity']], $results);
                }
            }
        }

        // ── TF-IDF fallback ───────────────────────────────────────────────────
        // Bounded window, embedding column left out: TF-IDF needs neither.
        $entries = $this->applyPulseFilter(
            (clone $dbQuery)
                ->orderBy('recorded_at', 'desc')
                ->limit(self::TFIDF_FALLBACK_WINDOW)
                ->get(self::LIST_COLUMNS),
            $pulseFrom,
            $pulseTo
        );

        $tfidf = $this->tfIdfService->findSimilar($query, $entries, $limit, 0.05, false);

        $scored = array_map(fn ($r) => [
            'entry' => $r['document'],
            'score' => $r['similarity'] * $this->timeDecay($r['document']->recorded_at),
        ], $tfidf);

        usort($scored, fn ($a, $b) => $b['score'] <=> $a['score']);
        return array_map(fn ($r) => ['entry' => $r['entry'], 'similarity' => null], $scored);
    }

    // -------------------------------------------------------------------------
    // Embedding helpers
    // -------------------------------------------------------------------------

    /**
     * Compute and attach embedding to a newly created journal entry.
     * Silent failure — TF-IDF remains the fallback.
     */
    private function attachEmbedding(JournalEntry $entry, string $text, AiPreset $preset): void
    {
        try {
            if (!$this->embeddingService->isAvailable($preset)) {
                return;
            }

            $vector = $this->embeddingService->embed($text, $preset);

            if ($vector === null) {
                return;
            }

            $entry->update([
                'embedding'     => $vector,
                'embedding_dim' => count($vector),
                'embedding_model' => $this->embeddingService->modelKey($preset),
            ]);

        } catch (\Throwable $e) {
            $this->logger->warning('JournalService: failed to attach embedding.', [
                'entry_id' => $entry->id,
                'error'    => $e->getMessage(),
            ]);
        }
    }

    /**
     * Recency weight for ranking: 1.0 for now, sliding to TIME_WEIGHT_FLOOR
     * with a 30-day half-life. A tie-breaker, not a gate — a precise old
     * entry must still beat a vague recent one; "what happened in spring"
     * has the date filter for that.
     */
    private function timeDecay(Carbon $recordedAt): float
    {
        $daysSince = max(0, now()->diffInHours($recordedAt, false) * -1) / 24.0;
        $lambda    = log(2) / 30.0;
        return self::TIME_WEIGHT_FLOOR + (1.0 - self::TIME_WEIGHT_FLOOR) * exp(-$lambda * $daysSince);
    }

    // -------------------------------------------------------------------------
    // Parsing helpers
    // -------------------------------------------------------------------------

    /**
     * Parse entry content into structured parts.
     *
     * Formats:
     *   "summary"
     *   "type | summary"
     *   "type | summary | details"
     *   "type | summary | details | outcome:value"
     */
    protected function parseEntryContent(string $content): array
    {
        $parts = array_map('trim', explode('|', $content));

        $type    = 'observation';
        $summary = '';
        $details = null;
        $outcome = null;

        if (count($parts) === 1) {
            $summary = $parts[0];
        } elseif (in_array(strtolower($parts[0]), self::TYPES)) {
            $type    = strtolower(array_shift($parts));
            $summary = array_shift($parts) ?? '';
            foreach ($parts as $part) {
                if (str_starts_with(strtolower($part), 'outcome:')) {
                    $outcomeVal = strtolower(substr($part, 8));
                    if (in_array($outcomeVal, self::OUTCOMES)) {
                        $outcome = $outcomeVal;
                    }
                } elseif ($details === null) {
                    $details = $part;
                } else {
                    $details .= "\n" . $part;
                }
            }
        } else {
            $summary = array_shift($parts);
            if (!empty($parts)) {
                $details = implode("\n", $parts);
            }
        }

        return compact('type', 'summary', 'details', 'outcome');
    }

    // -------------------------------------------------------------------------
    // Formatting helpers
    // -------------------------------------------------------------------------

    /**
     * Format a list of entries. When the preset has pulse_dates enabled, each
     * row gains a compact "[day N pulse M]" coordinate derived from recorded_at.
     */
    protected function formatEntries(array $entries, string $header, AiPreset $preset): string
    {
        $showPulse = $preset->getPulseDates();
        $birthDate = $showPulse ? $this->resolveBirthDate($preset) : '';

        $lines = ["[JOURNAL: {$header}]", ''];

        foreach ($entries as $entry) {
            $date    = $entry->recorded_at->format('Y-m-d H:i');
            $outcome = $entry->outcome ? " [{$entry->outcome}]" : '';

            $pulsePart = '';
            if ($showPulse && $entry->recorded_at !== null) {
                $coord = $this->formatPulseCoordinate($entry->recorded_at, $birthDate, $this->pulseService);
                $pulsePart = " [{$coord}]";
            }

            $lines[] = "#{$entry->id} [{$date}]{$pulsePart} [{$entry->type}]{$outcome} {$entry->summary}";
        }

        $lines[] = '';
        $lines[] = '[END JOURNAL]';

        return implode("\n", $lines);
    }

    protected function formatEntryFull(JournalEntry $entry): string
    {
        $lines = [
            "Journal Entry #{$entry->id}",
            "Date:    " . $entry->recorded_at->format('Y-m-d H:i:s'),
            "Type:    " . $entry->type,
            "Outcome: " . ($entry->outcome ?? '—'),
            "Summary: " . $entry->summary,
        ];

        if ($entry->details) {
            $lines[] = '';
            $lines[] = 'Details:';
            $lines[] = $entry->details;
        }

        return implode("\n", $lines);
    }

    /**
     * Resolve the agent's birth date from the RhythmPlugin config (same source
     * the RAG renderers use), so pulse coordinates are consistent everywhere.
     * Empty string when not configured — PulseService then omits day-of-life.
     */
    private function resolveBirthDate(AiPreset $preset): string
    {
        $value = $this->pluginMetadata->get(
            $preset,
            RhythmPlugin::PLUGIN_NAME,
            'birth_date',
            ''
        );

        return is_string($value) ? $value : '';
    }
}
