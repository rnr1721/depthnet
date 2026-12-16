<?php

namespace Tests\Feature\Memory;

use App\Contracts\Agent\Models\PresetServiceInterface;
use App\Models\AiPreset;
use App\Models\PresetRagConfig;
use App\Services\Agent\Enricher\Rag\AggregatedRagResult;
use App\Services\Agent\Enricher\Rag\RagContentFormatter;
use App\Services\Agent\Enricher\RagContextEnricher;
use Mockery;
use Tests\Feature\Memory\Concerns\UsesMemorySandbox;
use Tests\TestCase;

/**
 * A failed RAG layer is never silent: the agent's RAG block says which layer
 * failed and with what provider message, a dead formulator falls back to the
 * latest message, and a lost embedding provider is reported as degraded.
 */
class RagFailureVisibilityTest extends TestCase
{
    use UsesMemorySandbox;

    /** What the test formulator does: array = queries, Throwable = fail with it. */
    public static array|\Throwable $formulation = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpMemorySandbox();

        $presets = Mockery::mock(PresetServiceInterface::class);
        $presets->shouldReceive('findById')->andReturn($this->preset);
        $this->app->instance(PresetServiceInterface::class, $presets);
    }

    private function enricher(): RagContextEnricher
    {
        return $this->app->make(FormulatorStubEnricher::class);
    }

    private function config(string $engine): PresetRagConfig
    {
        $config = new PresetRagConfig([
            'rag_preset_id' => $this->preset->id,
            'is_primary'    => false,
            'sources'       => ['vector_memory'],
            'rag_mode'      => 'flat',
            'rag_engine'    => $engine,
            'rag_results'   => 5,
        ]);
        $config->id = 7;
        $this->preset->setAttribute('pulse_dates', false);
        $config->setRelation('preset', $this->preset);

        return $config;
    }

    private function context(): array
    {
        return [
            ['role' => 'user', 'content' => 'earlier message'],
            ['role' => 'user', 'content' => 'what did we do with the router'],
        ];
    }

    public function test_dead_formulator_falls_back_to_the_latest_message_and_says_so(): void
    {
        $this->app->make(\App\Services\Agent\VectorMemory\VectorMemoryService::class)
            ->storeVectorMemory($this->preset, 'we rebooted the router after the outage');

        self::$formulation = new \RuntimeException(
            "Query formulation failed: Invalid API key. Please check your Novita AI API key. sk_6LvPgABCDEF https://api.novita.ai/v3"
        );

        $response = $this->enricher()->enrichWithConfig($this->preset, $this->context(), $this->config('tfidf'));
        $payload  = $response->getResponseData();

        $this->assertSame(['what did we do with the router'], $payload->getQueries());
        $this->assertNotEmpty($payload->getSections(), 'the fallback query still retrieved memory');

        $notice = implode("\n", $payload->getNotices());
        $this->assertStringContainsString('query formulation', $notice);
        $this->assertStringContainsString('Invalid API key. Please check your Novita AI API key.', $notice);
        $this->assertStringContainsString('searched by the latest message instead', $notice);
        $this->assertStringNotContainsString('6LvPg', $notice, 'no key fragments in the prompt');
        $this->assertStringNotContainsString('https://', $notice);

        $text = (string) $response->getResponse();
        $this->assertStringContainsString('[RAG STATUS', $text);
    }

    public function test_lost_embedding_provider_is_reported_as_degraded(): void
    {
        $this->app->make(\App\Services\Agent\VectorMemory\VectorMemoryService::class)
            ->storeVectorMemory($this->preset, 'we rebooted the router after the outage');
        self::$formulation = ['router'];
        // No vector for 'router': the embedding call "fails", search falls back to keywords.

        $payload = $this->enricher()
            ->enrichWithConfig($this->preset, $this->context(), $this->config('embedding'))
            ->getResponseData();

        $this->assertStringContainsString('semantic (embedding) search unavailable', implode("\n", $payload->getNotices()));
    }

    public function test_a_layer_that_fails_outright_still_reaches_the_agent(): void
    {
        self::$formulation = new \LogicException('something broke inside');

        $payload = $this->enricher()
            ->enrichWithConfig($this->preset, $this->context(), $this->config('tfidf'))
            ->getResponseData();

        $this->assertSame([], $payload->getSections());
        $this->assertStringContainsString('RAG layer "test" failed: something broke inside', implode("\n", $payload->getNotices()));
    }

    public function test_block_with_only_notices_says_it_could_not_look(): void
    {
        $text = $this->app->make(RagContentFormatter::class)->formatAggregated(
            new AggregatedRagResult([], [], ['notes: search failed — timeout — skipped this cycle'])
        );

        $this->assertStringContainsString('[RAG STATUS', $text);
        $this->assertStringContainsString('notes: search failed', $text);
        $this->assertStringContainsString('"could not look", not "nothing remembered"', $text);
        $this->assertSame('', $this->app->make(RagContentFormatter::class)->formatAggregated(new AggregatedRagResult([], [])));
    }
}

/** RagContextEnricher whose formulator does what the test says. */
class FormulatorStubEnricher extends RagContextEnricher
{
    protected function formulateQueries(AiPreset $ragPreset, AiPreset $mainPreset, array $context, bool $isPrimary): ?array
    {
        $f = RagFailureVisibilityTest::$formulation;
        if ($f instanceof \Throwable) {
            throw $f;
        }
        return $f;
    }
}
