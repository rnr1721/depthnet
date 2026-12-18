<?php

namespace App\Services\Agent\Enricher\Rag;

use App\Contracts\Agent\Enricher\EnricherFactoryInterface;
use App\Contracts\Agent\Enricher\Rag\RagAggregatorServiceInterface;
use App\Contracts\Agent\Enricher\Rag\RagContentFormatterInterface;
use App\Contracts\Agent\Enricher\Rag\RagDataInterface;
use App\Contracts\Agent\Enricher\Rag\RagSectionType;
use App\Contracts\Agent\Enricher\Rag\RagPipelineServiceInterface;
use App\Contracts\Agent\ContextModeResolverInterface;
use App\Contracts\Agent\Enricher\Rag\RagAssemblyCacheInterface;
use App\Contracts\Agent\Enricher\Rag\RagSilentCacheInterface;
use App\Contracts\Agent\ShortcodeManagerServiceInterface;
use App\Models\AiPreset;
use App\Models\Message;
use App\Services\Agent\ContextBuilder\Traits\ContentCleaningTrait;
use App\Services\Agent\Status\TracksAgentStatus;

/**
 * RagPipelineService — the single home for RAG assembly and application.
 *
 * Extracted from the duplicated RAG block in CycleContextBuilder and
 * SingleContextBuilder. Splits the pipeline into:
 *
 *   assemble()       — pure retrieval + payload construction (cacheable).
 *                      No shortcode registration. Persists per-config UI
 *                      messages only when $emitSystemMessages (real cycle:
 *                      true; warm-up: false).
 *
 *   applyToContext() — merge + format + register [[rag_context]]. Side effects only.
 *
 * Context handling (hybrid): the real cycle passes the message context it has
 * already assembled (so RAG queries are formulated over the exact window the
 * model sees). Warm-up passes null and this service assembles the last-known
 * active window itself, via the same query the context builders use — so warm
 * and cold see the same history for a given preset.
 */
final class RagPipelineService implements RagPipelineServiceInterface
{
    use ContentCleaningTrait;
    use TracksAgentStatus;

    public function __construct(
        private readonly EnricherFactoryInterface         $enricherFactory,
        private readonly RagAggregatorServiceInterface    $ragAggregator,
        private readonly RagContentFormatterInterface     $ragFormatter,
        private readonly ContextModeResolverInterface     $contextModeResolver,
        private readonly ShortcodeManagerServiceInterface $shortcodeManager,
        private readonly RagAssemblyCacheInterface        $warmCache,
        private readonly RagSilentCacheInterface          $silentCache,
        private readonly Message                          $messageModel,
    ) {
    }

    /**
     * @inheritDoc
     */
    public function assemble(
        AiPreset $thinking,
        AiPreset $source,
        bool $extended,
        array $onlyConfigIds = [],
        array &$seenIds = [],
        bool $emitSystemMessages = true,
        ?array $context = null,
    ): RagAssembly {
        $mode = $extended ? 'extended' : 'normal';

        // Hybrid context: use the caller's window (real cycle) or assemble the
        // last-known active window ourselves (warm-up). Same query as the builders.
        $context ??= $this->assembleActiveWindow($thinking, $extended);

        $ragEnricher = $this->enricherFactory->makeRagEnricher();
        $ragConfigs  = $this->enricherFactory->getOrderedRagConfigs($source);

        // Sieve 1: active context mode.
        $ragConfigs = $ragConfigs->filter(fn ($config) => $config->activeInMode($extended));

        // Sieve 2: config-id restriction. Empty = all configs.
        if (!empty($onlyConfigIds)) {
            $idSet      = array_flip(array_map('intval', $onlyConfigIds));
            $ragConfigs = $ragConfigs->filter(fn ($config) => isset($idSet[(int) $config->id]));
        }

        $payloads = [];

        foreach ($ragConfigs as $config) {
            $ragBlock = $ragEnricher->enrichWithConfig($source, $context, $config, $seenIds, $thinking);

            $payload = $ragBlock->getResponseData();
            // A payload with only notices still goes through: "this layer
            // failed" must reach the agent even when nothing was retrieved.
            if ($payload instanceof RagDataInterface && (!$payload->isEmpty() || $payload->getNotices() !== [])) {
                $payloads[] = $payload;
            }

            if ($emitSystemMessages) {
                $this->persistSystemMessage(
                    $ragBlock->getSystemMessage(),
                    $ragBlock->getSystemMessagePresetId(),
                );
            }
        }

        return new RagAssembly(
            payloads:        $payloads,
            seenIds:         $seenIds,
            contextMode:     $mode,
            freshnessAnchor: null, // set by the warm-up caller (guard step)
            assembledAt:     time(),
        );
    }

    /**
     * @inheritDoc
     */
    public function applyToContext(RagAssembly $assembly, AiPreset $thinking, AiPreset $source): void
    {
        $payloads   = $this->dropLoadedSkillItems($assembly->payloads, $thinking, $source);
        $aggregated = $this->ragAggregator->merge($payloads);
        $ragText    = $this->ragFormatter->formatAggregated($aggregated);

        $targetIds = array_unique([$source->getId(), $thinking->getId()]);

        foreach ($targetIds as $id) {
            $this->shortcodeManager->registerShortcodeForPreset(
                $id,
                'rag_context',
                'RAG: relevant memories retrieved before this thinking cycle',
                fn () => $ragText
            );
        }
    }

    /**
     * A loaded skill is already on the desk in full (ContextInjectionService), so its
     * items retrieved by RAG would only repeat it. Drop them here — AFTER the
     * silent/warm caches, because the loaded set changes between cycles while a
     * cached assembly does not.
     *
     * Only when the skills were searched in the thinking preset itself: loaded state
     * belongs to the thinking preset, skill numbers belong to the source preset.
     * The loaded set is read fresh from metadata (read-only), never cached.
     *
     * @param  RagDataInterface[] $payloads
     * @return RagDataInterface[]
     */
    private function dropLoadedSkillItems(array $payloads, AiPreset $thinking, AiPreset $source): array
    {
        if ($payloads === [] || $source->getId() !== $thinking->getId()) {
            return $payloads;
        }

        try {
            // Lazy: SkillLoadService depends on the plugin registry (container-cycle rule).
            $loaded = app(\App\Services\Agent\Skills\SkillLoadService::class)->loadedSkillNumbersRaw($thinking);
        } catch (\Throwable) {
            return $payloads;
        }
        if ($loaded === []) {
            return $payloads;
        }
        $loadedSet = array_flip($loaded);
        $skills    = RagSectionType::Skills->value;

        $out = [];
        foreach ($payloads as $payload) {
            $changed  = false;
            $sections = [];
            foreach ($payload->getSections() as $section) {
                if ($section->getType() !== $skills) {
                    $sections[] = $section;
                    continue;
                }
                $kept = array_values(array_filter(
                    $section->getItems(),
                    fn ($item) => !isset($loadedSet[(int) ($item->getMetadata()['skill_number'] ?? 0)])
                ));
                if (count($kept) !== count($section->getItems())) {
                    $changed = true;
                    $section = new RagSection(
                        type:          $section->getType(),
                        items:         $kept,
                        label:         $section->getLabel(),
                        renderOptions: $section->getRenderOptions(),
                    );
                }
                $sections[] = $section;
            }

            $out[] = $changed
                ? new RagData(
                    queries:        $payload->getQueries(),
                    sections:       $sections,
                    sourceConfigId: $payload->getSourceConfigId(),
                    priority:       $payload->getPriority(),
                    notices:        $payload->getNotices(),
                )
                : $payload;
        }

        return $out;
    }

    public function resolveForCycle(
        AiPreset $thinking,
        AiPreset $source,
        bool $extended,
        array $context,
    ): RagAssembly {
        return $this->trackStatus(
            'rag',
            null,
            fn () => $this->doResolveForCycle($thinking, $source, $extended, $context)
        );
    }

    /**
     * Body of resolveForCycle(); the status label records which cache path ran
     * (silent / warm / cold) so the UI can show "memory from cache".
     */
    private function doResolveForCycle(
        AiPreset $thinking,
        AiPreset $source,
        bool $extended,
        array $context,
    ): RagAssembly {
        $mode = $extended ? 'extended' : 'normal';

        // 1. Silent hit — inside a silent act. The full assembly is already built;
        // reuse it verbatim, re-formulating and re-retrieving nothing. This is what
        // collapses N silent cycles (Continue runs) into a single assembly.
        $silent = $this->silentCache->get($thinking->getId(), $mode);
        if ($silent !== null) {
            $this->annotateStatus('silent');
            return $silent;
        }

        // 2. Warm hit — first cycle after speech: warm prewarmable + fresh non-prewarmable.
        $warm = $this->warmCache->get($thinking->getId(), $mode);
        if ($warm !== null) {
            $this->annotateStatus('warm');
            $seen  = $warm->seenIds;
            $fresh = $this->assemble(
                thinking:           $thinking,
                source:             $source,
                extended:           $extended,
                onlyConfigIds:      $this->nonPrewarmableConfigIds($source, $extended),
                seenIds:            $seen,
                emitSystemMessages: true,
                context:            $context,
            );

            $full = new RagAssembly(
                payloads:        array_merge($warm->payloads, $fresh->payloads),
                seenIds:         $seen,
                contextMode:     $mode,
                freshnessAnchor: null,
                assembledAt:     time(),
            );

            // Freeze the full assembly for the rest of this silent act.
            $this->silentCache->put($thinking->getId(), $mode, $full);
            return $full;
        }

        // 3. Cold — no cache at all. Full synchronous assembly, then freeze it.
        $this->annotateStatus('cold');
        $seen = [];
        $full = $this->assemble(
            thinking:           $thinking,
            source:             $source,
            extended:           $extended,
            onlyConfigIds:      [],
            seenIds:            $seen,
            emitSystemMessages: true,
            context:            $context,
        );

        $this->silentCache->put($thinking->getId(), $mode, $full);
        return $full;
    }

    /**
     * Config ids that are NOT prewarmable, after mode filtering — the set the
     * real cycle must always assemble fresh (they depend on the incoming message).
     *
     * @return int[]
     */
    private function nonPrewarmableConfigIds(AiPreset $source, bool $extended): array
    {
        return $this->enricherFactory->getOrderedRagConfigs($source)
            ->filter(fn ($config) => $config->activeInMode($extended))
            ->reject(fn ($config) => $config->isPrewarmable())
            ->map(fn ($config) => (int) $config->id)
            ->values()
            ->all();
    }

    /**
     * Assemble the last-known active message window for warm-up, mirroring the
     * context builders' read: active window, non-system, newest-first-limited,
     * then chronological. Cleaned through the same trait the builders use so
     * RAG query formulation sees identically-shaped turns.
     */
    private function assembleActiveWindow(AiPreset $preset, bool $extended): array
    {
        $limit = $this->contextModeResolver->activeContextLimit($preset);

        $messages = $this->messageModel
            ->forPreset($preset->getId())
            ->activeWindow()
            ->where('role', '!=', 'system')
            ->orderBy('id', 'desc')
            ->limit($limit)
            ->get()
            ->reverse();

        return $this->buildCleanContextFromMessages($messages);
    }

    /**
     * Persist a per-config UI system message (RAG visibility). Mirrors the
     * createMessage() that used to live inside RagContextEnricher.
     */
    private function persistSystemMessage(?string $text, ?int $presetId): void
    {
        if ($text === null || $text === '' || $presetId === null) {
            return;
        }

        $this->messageModel->create([
            'role'               => 'system',
            'content'            => $text,
            'from_user_id'       => null,
            'preset_id'          => $presetId,
            'is_visible_to_user' => true,
        ]);
    }
}
