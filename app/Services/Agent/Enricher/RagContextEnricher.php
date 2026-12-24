<?php

namespace App\Services\Agent\Enricher;

use App\Services\Agent\Providers\Support\ModelCallLimit;
use App\Contracts\Agent\CommandInstructionBuilderInterface;
use App\Contracts\Agent\Enricher\EnricherResponseInterface;
use App\Contracts\Agent\Enricher\PersonContextEnricherInterface;
use App\Contracts\Agent\Enricher\Rag\RagContentFormatterInterface;
use App\Contracts\Agent\Enricher\Rag\RagSectionInterface;
use App\Contracts\Agent\Enricher\Rag\RagSectionType;
use App\Contracts\Agent\Enricher\RagContextEnricherInterface;
use App\Contracts\Agent\FileStorage\FileServiceInterface;
use App\Contracts\Agent\Journal\JournalServiceInterface;
use App\Contracts\Agent\Memory\MemoryServiceInterface;
use App\Contracts\Agent\Models\PresetRegistryInterface;
use App\Contracts\Agent\Models\PresetServiceInterface;
use App\Contracts\Agent\Ontology\OntologyServiceInterface;
use App\Contracts\Agent\Plugins\PluginMetadataServiceInterface;
use App\Contracts\Agent\ShortcodeManagerServiceInterface;
use App\Contracts\Agent\Skills\SkillServiceInterface;
use App\Contracts\Agent\VectorMemory\VectorMemoryFactoryInterface;
use App\Models\AiPreset;
use App\Models\Message;
use App\Models\PresetRagConfig;
use App\Services\Agent\DTO\ModelRequestDTO;
use App\Services\Agent\Enricher\Rag\RagData;
use App\Services\Agent\Enricher\Rag\RagItem;
use App\Services\Agent\Enricher\Rag\RagSection;
use App\Services\Agent\Plugins\RagQueryPlugin;
use App\Services\Agent\Plugins\RhythmPlugin;
use App\Services\Agent\Status\TracksAgentStatus;
use Psr\Log\LoggerInterface;

/**
 * RagContextEnricher — retrieves data from configured sources and packages it
 * as a structured RagData payload plus a text representation.
 *
 * Pipeline:
 *   1. Formulate queries (agent-provided for primary config, otherwise from RAG preset model)
 *   2. Run retrieval per source (vector memory, journal, ontology, skills, files, persons)
 *   3. Convert results into typed RagSection[] objects (no formatting yet)
 *   4. Hand sections to RagContentFormatter for the UI text representation
 *   5. Return EnricherResponse carrying both text (for UI) and RagData (for aggregation)
 *
 * Compared to the previous implementation:
 *   - formatResults() is gone — formatting lives in RagContentFormatter
 *   - Each source produces typed RagSection objects
 *   - Journal neighbours are fetched here (was: in formatter) so items are
 *     fully populated before they leave the enricher
 */
class RagContextEnricher implements RagContextEnricherInterface
{
    use TracksAgentStatus;

    /**
     * Enable verbose debug logging for RAG pipeline.
     */
    private bool $debug = false;

    /**
     * Separators tried in order when splitting a multi-query response from the
     * RAG preset model. First match wins.
     */
    private const QUERY_SEPARATORS = [';', '//', "\n"];

    public function __construct(
        protected PresetServiceInterface             $presetService,
        protected PresetRegistryInterface            $presetRegistry,
        protected VectorMemoryFactoryInterface       $vectorMemoryFactory,
        protected MemoryServiceInterface             $memoryService,
        protected CommandInstructionBuilderInterface $commandInstructionBuilder,
        protected ShortcodeManagerServiceInterface   $shortcodeManagerService,
        protected PluginMetadataServiceInterface     $pluginMetadataService,
        protected SkillServiceInterface              $skillService,
        protected JournalServiceInterface            $journalService,
        protected FileServiceInterface               $fileService,
        protected PersonContextEnricherInterface     $personEnricher,
        protected OntologyServiceInterface           $ontologyService,
        protected RagContentFormatterInterface       $ragFormatter,
        protected Message                            $messageModel,
        protected LoggerInterface                    $logger,
    ) {
    }

    // ── Public API ────────────────────────────────────────────────────────────

    /**
     * Legacy single-pass entry point.
     */
    public function enrich(AiPreset $preset, array $context, ?string $target = null): EnricherResponseInterface
    {
        $config = $preset->ragConfigs()->primary()->first()
            ?? $preset->ragConfigs()->ordered()->first();

        if (!$config) {
            $this->debugLog('skipped — no rag configs', ['preset_id' => $preset->getId()]);
            return $this->emptyResponse($preset);
        }

        $seenIds = [];
        return $this->enrichWithConfig($preset, $context, $config, $seenIds);
    }

    /**
     * Multi-RAG pipeline entry point.
     *
     * @param array<string,true> $seenIds  Accumulated dedup state (passed by ref)
     */
    public function enrichWithConfig(
        AiPreset $preset,
        array $context,
        PresetRagConfig $config,
        array &$seenIds = [],
        ?AiPreset $initiatorPreset = null,
    ): EnricherResponseInterface {
        $ragPreset = null;

        try {
            $ragPreset = $this->presetService->findById($config->rag_preset_id);

            if (!$ragPreset) {
                $this->logger->warning('RAG: preset not found', ['rag_preset_id' => $config->rag_preset_id]);
                return $this->emptyResponse($preset);
            }

            if (!$ragPreset->isActive()) {
                $this->logger->warning('RAG: preset inactive', ['rag_preset_id' => $config->rag_preset_id]);
                return $this->emptyResponse($preset, $ragPreset);
            }

            // What failed or degraded this cycle — shown to the agent at the
            // top of the RAG block, so "nothing found" and "couldn't look"
            // are told apart.
            $notices        = [];
            $formulationErr = null;

            // Agent-provided queries only apply to the primary config
            try {
                $queries = $this->trackStatus('rag_query', $ragPreset->getName(), fn () => $this->formulateQueries(
                    $ragPreset,
                    $initiatorPreset ?? $preset,
                    $context,
                    $config->is_primary
                ));
            } catch (\RuntimeException $e) {
                // The formulator's provider failed. Don't lose the whole RAG
                // for it: search by the latest message itself, and say so.
                $formulationErr = $e;
                $queries        = $this->fallbackQueries($context);
                $notices[]      = sprintf(
                    'query formulation (%s) failed: %s — %s',
                    $ragPreset->getName(),
                    $this->providerMessage($e),
                    $queries !== [] ? 'searched by the latest message instead' : 'no message to search by'
                );
                $this->logger->warning('RAG: query formulation failed, falling back to the latest message', [
                    'rag_preset_id' => $ragPreset->getId(),
                    'error'         => $e->getMessage(),
                ]);
            }

            if (empty($queries)) {
                if ($notices !== []) {
                    return $this->noticeResponse($preset, $ragPreset, $config, $notices, $formulationErr);
                }
                $this->debugLog('empty queries, skipping search');
                return $this->emptyResponse($preset, $ragPreset);
            }

            // ── Retrieve from all sources ────────────────────────────────────
            // Closure (not fn): $seenIds is accumulated by reference across configs.
            $retrieval = $this->trackStatus('rag_search', $ragPreset->getName(), function () use ($preset, $context, $config, $queries, &$seenIds, &$notices) {
                return $this->runRetrieval($preset, $context, $config, $queries, $seenIds, $notices);
            });

            $this->logRetrieval($config, $queries, $retrieval);

            if ($this->isRetrievalEmpty($retrieval)) {
                return $notices !== []
                    ? $this->noticeResponse($preset, $ragPreset, $config, $notices, $formulationErr, $queries)
                    : $this->emptyResponse($preset, $ragPreset);
            }

            // ── Build typed sections ─────────────────────────────────────────
            $sections = $this->buildSections($queries, $config, $retrieval);

            if (empty($sections)) {
                return $notices !== []
                    ? $this->noticeResponse($preset, $ragPreset, $config, $notices, $formulationErr, $queries)
                    : $this->emptyResponse($preset, $ragPreset);
            }

            // ── Package into RagData ─────────────────────────────────────────
            $payload = new RagData(
                queries:        $queries,
                sections:       $sections,
                sourceConfigId: (int) $config->id,
                priority:       (int) ($config->sort_order ?? 0),
                notices:        $notices,
            );

            // ── Format text representation for UI message ────────────────────
            $text = $this->ragFormatter->formatIndividual($payload);

            // NO createMessage here anymore — the pipeline service decides whether
            // to persist this (real cycle: yes; warm-up: no). We only carry it.
            return new EnricherResponse(
                mainPreset:            $preset,
                voicePreset:           $ragPreset,
                response:              $text,
                retrievedIds:          $seenIds,
                responseData:          $payload,
                systemMessage:         $text !== '' ? $text : null,
                systemMessagePresetId: $ragPreset->getId(),
            );

        } catch (\Throwable $e) {
            $errorMessage = null;
            if ($ragPreset) {
                $errorMessage = sprintf(
                    "[RAG ERROR — %s]\n%s",
                    $ragPreset->getName(),
                    $e->getMessage(),
                );
            }
            $this->logger->error('RagContextEnricher::enrichWithConfig error: ' . $e->getMessage(), [
                'main_preset_id' => $preset->getId(),
                'rag_preset_id'  => $ragPreset?->getId(),
                'config_id'      => $config->id ?? null,
                'trace'          => $e->getTraceAsString(),
            ]);

            // Carry the error text for the pipeline to persist (or not, in
            // warm-up) — and a notice for the agent's own RAG block, so a
            // failed layer is never silent.
            return new EnricherResponse(
                mainPreset:            $preset,
                voicePreset:           $ragPreset,
                responseData:          new RagData(
                    queries:        [],
                    sections:       [],
                    sourceConfigId: (int) ($config->id ?? 0),
                    priority:       (int) ($config->sort_order ?? 0),
                    notices:        [sprintf(
                        'RAG layer %s failed: %s — nothing from it this cycle',
                        $ragPreset ? '"' . $ragPreset->getName() . '"' : '#' . ($config->id ?? '?'),
                        $this->providerMessage($e)
                    )],
                ),
                systemMessage:         $errorMessage,
                systemMessagePresetId: $ragPreset?->getId(),
            );
        }
    }

    // ── Retrieval ─────────────────────────────────────────────────────────────

    /**
     * Run all enabled sources and collect their raw results.
     *
     * Returns a structured array keyed by source name. Each value is the raw
     * result data — converted to RagSection objects later in buildSections().
     *
     * @param array<string,true> $seenIds
     */
    private function runRetrieval(
        AiPreset $preset,
        array $context,
        PresetRagConfig $config,
        array $queries,
        array &$seenIds,
        array &$notices = [],
    ): array {
        $ragMode     = $config->getRagMode();
        $ragEngine   = $config->getRagEngine();
        $searchLimit = $config->getRagResults();

        $primaryResults        = [];
        $directResults         = [];
        $supplementResultsOnce = [];
        $allFlatResults        = [];

        // Vector memory
        if ($config->hasVectorMemory()) {
            try {
                [$primaryResults, $directResults, $supplementResultsOnce, $embeddingDown] = $this->runVectorSearch(
                    $preset,
                    $queries[0],
                    $ragMode,
                    $ragEngine,
                    $searchLimit,
                    $seenIds
                );

                if ($embeddingDown) {
                    $notices[] = 'notes: semantic (embedding) search unavailable — keyword search was used instead; '
                        . 'matches by meaning may be missing';
                }

                foreach ($primaryResults as $r) {
                    $seenIds['vm:' . ($r['document'] ?? $r['memory'])->id] = true;
                }
                foreach (array_merge($directResults, $supplementResultsOnce) as $r) {
                    $seenIds['vm:' . ($r['document'] ?? $r['memory'])->id] = true;
                }

                // Flat search per remaining query
                foreach ($queries as $i => $query) {
                    $flatService = $this->vectorMemoryFactory->make(VectorMemoryFactoryInterface::MODE_FLAT, $ragEngine);
                    $flatSearch  = $flatService->searchVectorMemories($preset, $query, [
                        'search_limit' => $searchLimit,
                        'boost_recent' => true,
                        'track_access' => false, // automatic retrieval is not recall — see updateAccessStats
                    ]);

                    if ($flatSearch['success'] ?? false) {
                        foreach ($flatSearch['results'] ?? [] as $r) {
                            $key = 'vm:' . ($r['document'] ?? $r['memory'])->id;
                            if (!isset($seenIds[$key])) {
                                if ($this->isKeywordFallback($r)) {
                                    $supplementResultsOnce[] = $r;
                                } else {
                                    $allFlatResults[] = $r;
                                }
                                $seenIds[$key] = true;
                            }
                        }
                    }
                }
            } catch (\Throwable $e) {
                $notices[] = $this->sourceNotice('notes', $e);
            }
        }

        // Journal — fetch entries plus neighbours
        $journalAnchors    = [];
        $journalNeighbours = [];

        if ($config->hasJournal()) {
            try {
                foreach ($queries as $query) {
                    $hits = $this->journalService->searchEntries($preset, $query, $config->getRagJournalLimit());
                    foreach ($hits as $entry) {
                        $key = 'journal:' . $entry->id;
                        if (!isset($seenIds[$key])) {
                            $journalAnchors[] = $entry;
                            $seenIds[$key]    = true;
                        }
                    }
                }

                $journalWindow = $config->getRagJournalContextWindow();
                if ($journalWindow > 0 && !empty($journalAnchors)) {
                    $anchorIds = array_map(fn ($e) => $e->id, $journalAnchors);
                    $neighbours = $this->journalService->fetchNeighbours($preset, $anchorIds, $journalWindow);

                    foreach ($neighbours as $id => $entry) {
                        // Skip if this neighbour is already an anchor or already seen
                        $key = 'journal:' . $id;
                        if (!isset($seenIds[$key])) {
                            $journalNeighbours[$id] = $entry;
                            $seenIds[$key]          = true;
                        }
                    }
                }
            } catch (\Throwable $e) {
                $notices[] = $this->sourceNotice('journal', $e);
            }
        }

        // Ontology — uses retrieved text from other sources
        $ontologyResults = [];

        if ($config->hasOntology()) {
            try {
                $retrievedText = $this->collectRetrievedText(
                    $primaryResults,
                    array_merge($directResults, $supplementResultsOnce),
                    $allFlatResults,
                    $journalAnchors,
                    $queries,
                );

                if (!empty($retrievedText)) {
                    $mentionedNodes = $this->ontologyService->findMentionedNodes($preset, $retrievedText);

                    foreach ($mentionedNodes as $node) {
                        $key = 'ontology:' . $node->id;
                        if (!isset($seenIds[$key])) {
                            $snapshot = $this->ontologyService->getSnapshot($preset, [
                                'node'  => $node->canonical_name,
                                'depth' => 1,
                            ]);
                            if ($snapshot['success']) {
                                $ontologyResults[] = [
                                    'node_id'  => $node->id,
                                    'snapshot' => $snapshot['message'],
                                ];
                                $seenIds[$key] = true;
                            }
                        }
                    }
                }
            } catch (\Throwable $e) {
                $notices[] = $this->sourceNotice('relations', $e);
            }
        }

        // Skills
        $skillResults = [];

        if ($config->hasSkills()) {
            try {
                // Only experience skills reach RAG. Classic skills (user-made, imported
                // from the library) are brought in deliberately, by loading them.
                $skillResults = $this->skillService->searchItemsData(
                    $preset,
                    $queries[0],
                    $config->getRagSkillsLimit(),
                    includeFileSkills: true,   // a library skill the user marked as experience is allowed
                    experienceOnly: true
                );

                foreach ($skillResults as $item) {
                    $seenIds['skill:' . $item['skill_number'] . '.' . $item['item_number']] = true;
                }
            } catch (\Throwable $e) {
                $notices[] = $this->sourceNotice('skills', $e);
            }
        }

        // Files
        $fileResults = [];

        if ($config->hasFiles()) {
            try {
                foreach ($queries as $query) {
                    $result = $this->fileService->search(
                        preset:    $preset,
                        query:     $query,
                        limit:     $config->getRagResults(),
                        threshold: 0.2,
                    );

                    if ($result['success'] ?? false) {
                        foreach ($result['results'] ?? [] as $r) {
                            $key = 'file_chunk:' . $r['chunk']->id;
                            if (!isset($seenIds[$key])) {
                                $fileResults[] = $r;
                                $seenIds[$key] = true;
                            }
                        }
                    }
                }
            } catch (\Throwable $e) {
                $notices[] = $this->sourceNotice('files', $e);
            }
        }

        // Persons — now returns a RagSection directly
        $personsSection = null;

        if ($config->hasPersons()) {
            try {
                $personsSection = $this->personEnricher->enrichAsSection($preset, $context);
            } catch (\Throwable $e) {
                $notices[] = $this->sourceNotice('persons', $e);
            }
        }

        return [
            'mode'              => $ragMode,
            'engine'            => $ragEngine,
            'primaryResults'    => $primaryResults,
            'directResults'     => $directResults,
            'supplementResults' => $supplementResultsOnce,
            'flatResults'       => $allFlatResults,
            'journalAnchors'    => $journalAnchors,
            'journalNeighbours' => $journalNeighbours,
            'ontologyResults'   => $ontologyResults,
            'skillResults'      => $skillResults,
            'fileResults'       => $fileResults,
            'personsSection'    => $personsSection,
        ];
    }

    private function isRetrievalEmpty(array $retrieval): bool
    {
        return empty($retrieval['primaryResults'])
            && empty($retrieval['directResults'])
            && empty($retrieval['supplementResults'])
            && empty($retrieval['flatResults'])
            && empty($retrieval['journalAnchors'])
            && empty($retrieval['ontologyResults'])
            && empty($retrieval['skillResults'])
            && empty($retrieval['fileResults'])
            && $retrieval['personsSection'] === null;
    }

    // ── Section building ──────────────────────────────────────────────────────

    /**
     * Convert raw retrieval results into typed RagSection objects.
     *
     * @return RagSectionInterface[]
     */
    private function buildSections(
        array $queries,
        PresetRagConfig $config,
        array $retrieval,
    ): array {
        $sections = [];
        $renderOptions = $this->buildRenderOptions($config);

        // ── Memory: primary
        if (!empty($retrieval['primaryResults'])) {
            $sections[] = $this->buildPrimaryMemorySection(
                $retrieval['primaryResults'],
                $retrieval['mode'],
                $retrieval['engine'],
                $renderOptions,
            );
        }

        // ── Memory: direct matches next to the associative ones
        if (!empty($retrieval['directResults'])) {
            $sections[] = $this->buildPrimaryMemorySection(
                $retrieval['directResults'],
                VectorMemoryFactoryInterface::MODE_FLAT,
                $retrieval['engine'],
                $renderOptions,
            );
        }

        // ── Memory: keyword fallback (records without an embedding)
        if (!empty($retrieval['supplementResults'])) {
            $sections[] = new RagSection(
                type:          RagSectionType::MemoryKeywordFallback->value,
                items:         $this->mapMemoryItems($retrieval['supplementResults']),
                renderOptions: $renderOptions,
            );
        }

        // ── Memory: additional / multi-query
        if (!empty($retrieval['flatResults'])) {
            $isMultiQuery = count($queries) > 1;
            $sections[] = new RagSection(
                type:          RagSectionType::MemoryAdditional->value,
                items:         $this->mapMemoryItems($retrieval['flatResults']),
                label:         $isMultiQuery ? '[MULTI-QUERY MEMORY]' : null,
                renderOptions: $renderOptions,
            );
        }

        // ── Skills
        if (!empty($retrieval['skillResults'])) {
            $sections[] = new RagSection(
                type:          RagSectionType::Skills->value,
                items:         $this->mapSkillItems($retrieval['skillResults']),
                renderOptions: $renderOptions,
            );
        }

        // ── Journal
        if (!empty($retrieval['journalAnchors'])) {
            $sections[] = new RagSection(
                type:          RagSectionType::Journal->value,
                items:         $this->mapJournalItems($retrieval['journalAnchors'], $retrieval['journalNeighbours']),
                renderOptions: $renderOptions,
            );
        }

        // ── Ontology
        if (!empty($retrieval['ontologyResults'])) {
            $sections[] = new RagSection(
                type:          RagSectionType::Ontology->value,
                items:         $this->mapOntologyItems($retrieval['ontologyResults']),
                renderOptions: $renderOptions,
            );
        }

        // ── Files
        if (!empty($retrieval['fileResults'])) {
            $sections[] = new RagSection(
                type:          RagSectionType::Files->value,
                items:         $this->mapFileItems($retrieval['fileResults']),
                renderOptions: $renderOptions,
            );
        }

        // ── Persons (already a complete section from PersonContextEnricher)
        if ($retrieval['personsSection'] !== null) {
            $sections[] = $retrieval['personsSection'];
        }

        return $sections;
    }

    /**
     * Pick the right memory section type based on mode + engine.
     */
    private function buildPrimaryMemorySection(
        array $results,
        string $mode,
        string $engine,
        array $renderOptions,
    ): RagSectionInterface {
        $type = match (true) {
            $mode === VectorMemoryFactoryInterface::MODE_ASSOCIATIVE && $engine === VectorMemoryFactoryInterface::ENGINE_EMBEDDING => RagSectionType::MemorySemanticAssociative,
            $mode === VectorMemoryFactoryInterface::MODE_FLAT        && $engine === VectorMemoryFactoryInterface::ENGINE_EMBEDDING => RagSectionType::MemorySemantic,
            $mode === VectorMemoryFactoryInterface::MODE_ASSOCIATIVE                                                                => RagSectionType::MemoryAssociative,
            default                                                                                                                  => RagSectionType::MemoryKeyword,
        };

        return new RagSection(
            type:          $type->value,
            items:         $this->mapMemoryItems($results),
            renderOptions: $renderOptions,
        );
    }

    private function mapMemoryItems(array $results): array
    {
        $items = [];

        foreach ($results as $r) {
            $memory  = $r['document'] ?? $r['memory'];
            $score   = $r['composite_score'] ?? $r['similarity'] ?? null;
            $created = $memory->getCreatedAt();

            $items[] = new RagItem(
                dedupKey: 'vm:' . $memory->id,
                content:  $memory->getTextContent(),
                score:    $score !== null ? (float) $score : null,
                metadata: array_filter([
                    'text'            => $memory->getTextContent(),
                    'created_at_iso'  => $created?->format(\DateTimeInterface::ATOM),
                    'similarity'      => $r['similarity'] ?? null,
                    'linked'          => $this->isLinked($r) ?: null,
                    'source'          => $r['source'] ?? null,
                ], fn ($v) => $v !== null),
            );
        }

        return $items;
    }

    /** Matched by words because the record has no vector yet: another scale than cosine. */
    private function isKeywordFallback(array $result): bool
    {
        return ($result['source'] ?? '') === 'tfidf_fallback';
    }

    /** Reached through another memory, not by similarity to the query. */
    private function isLinked(array $result): bool
    {
        return in_array($result['source'] ?? '', ['embedding_graph_hop', 'cross_domain_bridge'], true)
            || ($result['chain_step'] ?? 0) > 0;
    }

    /**
     * @return RagItem[]
     */
    private function mapSkillItems(array $skillResults): array
    {
        $items = [];

        foreach ($skillResults as $item) {
            $similarityPercent = (float) ($item['similarity_percent'] ?? 0);

            $items[] = new RagItem(
                dedupKey: 'skill:' . $item['skill_number'] . '.' . $item['item_number'],
                content:  $item['content'] ?? '',
                score:    $similarityPercent / 100.0,
                metadata: [
                    'skill_number'       => $item['skill_number'] ?? 0,
                    'item_number'        => $item['item_number'] ?? 0,
                    'skill_title'        => $item['skill_title'] ?? '',
                    'similarity_percent' => $similarityPercent,
                ],
            );
        }

        return $items;
    }

    /**
     * Build journal items from anchors + neighbours, sorted chronologically.
     *
     * @return RagItem[]
     */
    private function mapJournalItems(array $anchors, array $neighbours): array
    {
        $timeline = [];

        foreach ($anchors as $entry) {
            $timeline[$entry->id] = ['entry' => $entry, 'is_anchor' => true];
        }
        foreach ($neighbours as $id => $entry) {
            if (!isset($timeline[$id])) {
                $timeline[$id] = ['entry' => $entry, 'is_anchor' => false];
            }
        }

        uasort($timeline, fn ($a, $b) => $a['entry']->recorded_at <=> $b['entry']->recorded_at);

        $items = [];

        foreach ($timeline as ['entry' => $entry, 'is_anchor' => $isAnchor]) {
            $items[] = new RagItem(
                dedupKey: 'journal:' . $entry->id,
                content:  $entry->summary,
                score:    null, // journal entries aren't ranked by score
                metadata: [
                    'entry_id'        => $entry->id,
                    'recorded_at_iso' => $entry->recorded_at?->format(\DateTimeInterface::ATOM),
                    'type'            => $entry->type,
                    'summary'         => $entry->summary,
                    'outcome'         => $entry->outcome,
                    'is_anchor'       => $isAnchor,
                ],
            );
        }

        return $items;
    }

    /**
     * @return RagItem[]
     */
    private function mapOntologyItems(array $ontologyResults): array
    {
        $items = [];

        foreach ($ontologyResults as $result) {
            $items[] = new RagItem(
                dedupKey: 'ontology:' . ($result['node_id'] ?? uniqid('ont_')),
                content:  $result['snapshot'] ?? '',
            );
        }

        return $items;
    }

    /**
     * @return RagItem[]
     */
    private function mapFileItems(array $fileResults): array
    {
        $items = [];

        foreach ($fileResults as $r) {
            $chunk      = $r['chunk'];
            $similarity = (float) ($r['similarity'] ?? 0);

            // Resolve the lazy file relation NOW, while it's still hydrated —
            // after caching there is no model to walk to.
            $fileName = $chunk->file->original_name ?? ('file#' . $chunk->file_id);

            $items[] = new RagItem(
                dedupKey: 'file_chunk:' . $chunk->id,
                content:  $chunk->content ?? '',
                score:    $similarity,
                metadata: [
                    'file_name'   => $fileName,
                    'chunk_index' => $chunk->chunk_index,
                    'content'     => $chunk->content ?? '',
                    'similarity'  => $similarity,
                ],
            );
        }

        return $items;
    }

    /**
     * Common render options derived from PresetRagConfig.
     */
    private function buildRenderOptions(PresetRagConfig $config): array
    {

        $targetPreset = $config->preset;

        return [
            'max_content_limit'      => $config->getRagContentLimit(),
            'show_relative_date'     => $config->getRagRelativeDates(),
            'journal_context_window' => $config->getRagJournalContextWindow(),
            // Pulse coordinates — only emitted when the target preset opts in.
            // Renderers that don't use these (skills, ontology, files, persons)
            // silently ignore them.
            'show_pulse_date'        => (bool) $targetPreset->getPulseDates(),
            'agent_birth_date'       => $this->resolveBirthDate($targetPreset),

        ];
    }

    // ── Vector search ─────────────────────────────────────────────────────────

    /**
     * Run associative (or flat) vector memory search for a single query.
     *
     * @param array<string,true> $seenIds
     * @return array{array, array}
     */
    private function runVectorSearch(
        AiPreset $preset,
        string   $query,
        string   $mode,
        string   $engine,
        int      $searchLimit,
        array    $seenIds,
    ): array {
        $primaryService = $this->vectorMemoryFactory->make($mode, $engine);
        $primarySearch  = $primaryService->searchVectorMemories($preset, $query, [
            'search_limit' => $searchLimit,
            'boost_recent' => true,
            'track_access' => false, // automatic retrieval is not recall — see updateAccessStats
        ]);

        $primaryResults = [];
        $localSeen      = [];

        if ($primarySearch['success'] ?? false) {
            foreach ($primarySearch['results'] ?? [] as $r) {
                $key = 'vm:' . ($r['document'] ?? $r['memory'])->id;
                if (!isset($seenIds[$key])) {
                    $primaryResults[] = $r;
                    $localSeen[$key]  = true;
                }
            }
        }

        $directResults = [];

        if ($mode === VectorMemoryFactoryInterface::MODE_ASSOCIATIVE) {
            $flatService = $this->vectorMemoryFactory->make(VectorMemoryFactoryInterface::MODE_FLAT, $engine);
            $flatSearch  = $flatService->searchVectorMemories($preset, $query, [
                'search_limit' => $searchLimit,
                'boost_recent' => true,
                'track_access' => false, // automatic retrieval is not recall — see updateAccessStats
            ]);

            if ($flatSearch['success'] ?? false) {
                foreach ($flatSearch['results'] ?? [] as $r) {
                    $key = 'vm:' . ($r['document'] ?? $r['memory'])->id;
                    if (!isset($seenIds[$key]) && !isset($localSeen[$key])) {
                        $directResults[] = $r;
                        $localSeen[$key] = true;
                    }
                }
            }
        }

        // Keyword matches of records without an embedding get their own section
        $isFallback = fn (array $r): bool => $this->isKeywordFallback($r);
        $isVector   = fn (array $r): bool => !$this->isKeywordFallback($r);
        $fallback   = array_values(array_filter(array_merge($primaryResults, $directResults), $isFallback));

        // The embedding engine was asked for, results came back, but not from
        // embeddings: the provider failed (or no capability is configured).
        $embeddingDown = $engine === VectorMemoryFactoryInterface::ENGINE_EMBEDDING
            && ($primarySearch['success'] ?? false)
            && !empty($primarySearch['results'])
            && empty($primarySearch['temporal'])
            && !($primarySearch['embedding_used'] ?? false);

        return [
            array_values(array_filter($primaryResults, $isVector)),
            array_values(array_filter($directResults, $isVector)),
            $fallback,
            $embeddingDown,
        ];
    }

    // ── Query formulation ─────────────────────────────────────────────────────

    /**
     * Resolve the list of search queries for this enrichment pass.
     *
     * @return string[]|null
     */
    protected function formulateQueries(
        AiPreset $ragPreset,
        AiPreset $mainPreset,
        array    $context,
        bool     $isPrimary,
    ): ?array {

        // Agent-provided queries only apply to the primary config
        if ($isPrimary) {
            $pendingRaw = $this->pluginMetadataService->get(
                $mainPreset,
                RagQueryPlugin::PLUGIN_NAME,
                RagQueryPlugin::META_KEY,
            );

            if (!empty($pendingRaw)) {
                $this->pluginMetadataService->remove(
                    $mainPreset,
                    RagQueryPlugin::PLUGIN_NAME,
                    RagQueryPlugin::META_KEY,
                );

                $decoded = json_decode($pendingRaw, true);
                $queries = is_array($decoded) ? $decoded : [$pendingRaw];
                $queries = $this->sanitizeQueries($queries);

                if (!empty($queries)) {
                    $this->debugLog('using agent-provided RAG queries', ['queries' => $queries]);
                    return $queries;
                }
            }
        }

        // Model-formulated queries
        try {
            $contextLimit   = max(1, (int) $ragPreset->getMaxContextLimit());
            $recentMessages = collect($context)
                ->filter(fn ($m) => in_array($m['role'] ?? '', ['user', 'assistant', 'thinking', 'command']))
                ->values()
                ->slice(-$contextLimit)
                ->values();

            if ($recentMessages->isEmpty()) {
                return null;
            }

            $conversationText = $recentMessages
                ->map(fn ($m) => strtoupper($m['role']) . ': ' . mb_substr($m['content'] ?? '', 0, 400))
                ->implode("\n");

            $engine = $this->presetRegistry->createInstance($ragPreset->getId());

            $dto = new ModelRequestDTO(
                preset:                    $ragPreset,
                memoryService:             $this->memoryService,
                commandInstructionBuilder: $this->commandInstructionBuilder,
                shortcodeManager:          $this->shortcodeManagerService,
                pluginMetadataService:     $this->pluginMetadataService,
                context:                   [
                    ['role' => 'user', 'content' => $conversationText],
                ],
            );

            // Bounded: a stalled formulator must not stall the cycle. On
            // timeout the provider returns an error response, which becomes a
            // RAG STATUS notice and a search by the latest message instead.
            $response = ModelCallLimit::within(
                (int) config('ai.rag.formulation_timeout', 30),
                fn () => $engine->generate($dto)
            );

            if ($response->isError()) {
                // LLM call failed (rate limit, network, auth, etc.) — surface this
                // to the user via system message rather than silently swallowing.
                // The outer catch in enrichWithConfig() will write it.
                throw new \RuntimeException(
                    'Query formulation failed: ' . $response->getResponse()
                );
            }

            $raw     = trim(strip_tags($response->getResponse()));
            $queries = $this->sanitizeQueries($this->splitQueryResponse($raw));

            // Empty queries after sanitization is treated as a soft miss
            // (model returned nothing useful), not as an error — return null
            // so the caller skips this config quietly.
            return !empty($queries) ? $queries : null;

        } catch (\RuntimeException $e) {
            // Genuine errors (LLM failure) propagate up so they can become
            // visible system messages. Don't swallow them here.
            throw $e;
        } catch (\Throwable $e) {
            // Unexpected internal errors are logged but not surfaced as user
            // messages (they're our bugs, not provider issues). Treat as
            // soft miss so the pipeline continues.
            $this->logger->error('RagContextEnricher::formulateQueries error: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
            ]);
            return null;
        }
    }

    /**
     * @return string[]
     */
    private function splitQueryResponse(string $response): array
    {
        foreach (self::QUERY_SEPARATORS as $sep) {
            if (str_contains($response, $sep)) {
                return array_values(array_filter(
                    array_map('trim', explode($sep, $response)),
                    fn ($q) => $q !== ''
                ));
            }
        }

        return [$response];
    }

    /**
     * @param  string[] $queries
     * @return string[]
     */
    private function sanitizeQueries(array $queries): array
    {
        $result = [];

        foreach ($queries as $q) {
            $q = trim($q);
            $q = trim($q, "\"'«»\u{201C}\u{201D}\u{2018}\u{2019}");
            $q = preg_replace('/\s+/', ' ', $q);
            $q = mb_substr($q, 0, 200);

            if ($q !== '') {
                $result[] = $q;
            }
        }

        return $result;
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    /**
     * Queries to use when the formulator is down: the latest message itself.
     *
     * @return string[]
     */
    private function fallbackQueries(array $context): array
    {
        $last = collect($context)
            ->filter(fn ($m) => in_array($m['role'] ?? '', ['user', 'assistant', 'thinking'], true)
                && trim((string) ($m['content'] ?? '')) !== '')
            ->last();

        if ($last === null) {
            return [];
        }

        $text = trim(preg_replace('/\s+/u', ' ', strip_tags((string) $last['content'])) ?? '');

        return $this->sanitizeQueries([mb_substr($text, 0, 300)]);
    }

    /**
     * The provider's own words, made safe for a prompt: first line, without
     * our wrapper prefix, keys or URLs, and short. The stack trace stays in
     * the log.
     */
    private function providerMessage(\Throwable $e): string
    {
        $msg = trim(strtok($e->getMessage(), "\n") ?: '');
        $msg = preg_replace('/^Query formulation failed:\s*/i', '', $msg) ?? $msg;
        $msg = preg_replace('/\b(sk|pk|key|token)[-_][A-Za-z0-9._-]{4,}/i', '$1_***', $msg) ?? $msg;
        $msg = preg_replace('#https?://\S+#', '', $msg) ?? $msg;
        $msg = trim(preg_replace('/\s+/', ' ', $msg) ?? $msg);

        if ($msg === '') {
            $msg = class_basename($e);
        }

        return mb_strlen($msg) > 240 ? mb_substr($msg, 0, 239) . '…' : $msg;
    }

    private function sourceNotice(string $source, \Throwable $e): string
    {
        $this->logger->error("RagContextEnricher: source '{$source}' failed: " . $e->getMessage(), [
            'trace' => $e->getTraceAsString(),
        ]);

        return "{$source}: search failed — " . $this->providerMessage($e) . ' — skipped this cycle';
    }

    /**
     * A response that carries only notices — nothing was retrieved, but the
     * agent must learn why.
     *
     * @param string[] $notices
     * @param string[] $queries
     */
    private function noticeResponse(
        AiPreset $preset,
        AiPreset $ragPreset,
        PresetRagConfig $config,
        array $notices,
        ?\Throwable $formulationErr,
        array $queries = [],
    ): EnricherResponseInterface {
        $payload = new RagData(
            queries:        $queries,
            sections:       [],
            sourceConfigId: (int) $config->id,
            priority:       (int) ($config->sort_order ?? 0),
            notices:        $notices,
        );

        $text = $this->ragFormatter->formatIndividual($payload);

        return new EnricherResponse(
            mainPreset:            $preset,
            voicePreset:           $ragPreset,
            response:              $text,
            responseData:          $payload,
            systemMessage:         $formulationErr !== null
                ? sprintf("[RAG ERROR — %s]\n%s", $ragPreset->getName(), $formulationErr->getMessage())
                : ($text !== '' ? $text : null),
            systemMessagePresetId: $ragPreset->getId(),
        );
    }

    private function emptyResponse(AiPreset $mainPreset, ?AiPreset $ragPreset = null): EnricherResponseInterface
    {
        return new EnricherResponse($mainPreset, $ragPreset);
    }

    private function debugLog(string $message, array $context = []): void
    {
        if ($this->debug) {
            $this->logger->debug('RAG: ' . $message, $context);
        }
    }

    private function logRetrieval(PresetRagConfig $config, array $queries, array $retrieval): void
    {
        $this->logger->debug('RAG enrichment', [
            'config_id'        => $config->id,
            'is_primary'       => $config->is_primary,
            'queries'          => $queries,
            'mode'             => $retrieval['mode'] ?? null,
            'engine'           => $retrieval['engine'] ?? null,
            'primary_count'    => count($retrieval['primaryResults']),
            'supplement_count' => count($retrieval['supplementResults']),
            'flat_count'       => count($retrieval['flatResults']),
            'journal_count'    => count($retrieval['journalAnchors']),
            'skill_count'      => count($retrieval['skillResults']),
            'ontology_count'   => count($retrieval['ontologyResults']),
            'file_count'       => count($retrieval['fileResults']),
            'has_persons'      => $retrieval['personsSection'] !== null,
        ]);
    }

    private function collectRetrievedText(
        array $primary,
        array $supplement,
        array $flat,
        array $journal,
        array $queries,
    ): string {
        $parts = $queries;

        foreach (array_merge($primary, $supplement, $flat) as $r) {
            $parts[] = ($r['document'] ?? $r['memory'])->getTextContent();
        }

        foreach ($journal as $entry) {
            $parts[] = $entry->summary;
            if ($entry->details) {
                $parts[] = $entry->details;
            }
        }

        return implode(' ', $parts);
    }

    /**
     * Resolve the agent's birth date for pulse arithmetic.
     *
     * Birth date is owned by the RhythmPlugin config (it's already configured
     * there for the temporal snapshot) — we read it through PluginMetadataService
     * rather than introducing a new column or duplicate setting.
     *
     * Returns an empty string when not configured. PulseService treats an
     * empty birth date as "no biographical anchor" and falls back to the
     * cyclic pulse only.
     */
    private function resolveBirthDate(\App\Models\AiPreset $preset): string
    {
        $value = $this->pluginMetadataService->get(
            $preset,
            RhythmPlugin::PLUGIN_NAME,
            'birth_date',
            ''
        );

        return is_string($value) ? $value : '';
    }


}
