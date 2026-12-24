<?php

namespace Tests\Feature\Memory;

use App\Contracts\Agent\Models\PresetServiceInterface;
use App\Models\AiPreset;
use App\Models\PresetRagConfig;
use App\Models\VectorMemory;
use App\Services\Agent\Enricher\RagContextEnricher;
use App\Services\Agent\Plugins\Related\VectorMemory\TfIdfService;
use App\Services\Agent\VectorMemory\EmbeddingAssociativeVectorMemoryService;
use App\Services\Agent\VectorMemory\VectorMemoryAssociativeService;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Memory\Concerns\UsesMemorySandbox;
use Tests\TestCase;

/** Meaning decides what memory search returns; popularity and age only nudge it. */
class MemoryRankingTest extends TestCase
{
    use UsesMemorySandbox;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpMemorySandbox();
    }

    private function memory(string $content, ?array $embedding, array $extra = [], int $daysAgo = 0): VectorMemory
    {
        $memory = VectorMemory::create(array_merge([
            'preset_id'       => $this->preset->id,
            'domain'          => VectorMemory::DEFAULT_DOMAIN,
            'content'         => $content,
            'tfidf_vector'    => app(TfIdfService::class)->vectorize($content),
            'keywords'        => [],
            'embedding'       => $embedding,
            'embedding_dim'   => $embedding === null ? null : count($embedding),
            'embedding_model' => $embedding === null ? null : $this->fakeModel,
        ], $extra));
        DB::table('vector_memories')->where('id', $memory->id)->update(['created_at' => now()->subDays($daysAgo)]);

        return $memory->fresh();
    }

    /** A unit vector whose cosine to axis 0 is exactly $cos; the rest lies on axis $other. */
    private function at(float $cos, int $other): array
    {
        $v         = array_fill(0, 8, 0.0);
        $v[0]      = $cos;
        $v[$other] = sqrt(1 - $cos ** 2);

        return $v;
    }

    private function associative(string $query, array $config = []): array
    {
        return app(EmbeddingAssociativeVectorMemoryService::class)
            ->searchVectorMemories($this->preset, $query, $config + ['track_access' => false])['results'];
    }

    public function test_a_popular_memory_does_not_outrank_a_closer_one(): void
    {
        $this->queryVectors['spiral'] = $this->at(1.0, 1);
        $this->memory('rhythm of consciousness', $this->at(0.55, 1), ['access_count' => 100, 'last_accessed_at' => now()], 90);
        $this->memory('time as a spiral', $this->at(0.67, 2), [], 3);

        $this->assertSame(
            ['time as a spiral', 'rhythm of consciousness'],
            array_map(fn ($r) => $r['memory']->content, $this->associative('spiral', ['similarity_threshold' => 0.4]))
        );
    }

    public function test_popularity_does_not_multiply_along_the_links(): void
    {
        $this->queryVectors['q'] = $this->at(1.0, 1);
        foreach ([0.60, 0.58, 0.56, 0.30] as $i => $cos) {
            $this->memory("m{$i}", $this->at($cos, 1), ['access_count' => 100, 'last_accessed_at' => now()], 200);
        }

        foreach ($this->associative('q', ['similarity_threshold' => 0.59]) as $r) {
            $this->assertLessThanOrEqual(0.60 * 1.15, $r['composite_score']);
        }
    }

    public function test_a_memory_recalled_often_in_one_day_is_not_punished(): void
    {
        foreach ([EmbeddingAssociativeVectorMemoryService::class => 'compositeScore', VectorMemoryAssociativeService::class => 'computeCompositeScore'] as $class => $method) {
            $score = (new \ReflectionMethod($class, $method))
                ->invoke(app($class), 0.6, 20, now(), now()->subHours(3));

            $this->assertGreaterThanOrEqual(0.6, round($score, 6), $class);
            $this->assertLessThanOrEqual(0.6 * 1.15, $score, $class);
        }
    }

    public function test_the_link_floor_decides_what_is_linked(): void
    {
        $this->queryVectors['q'] = $this->at(1.0, 1);
        $this->memory('seed', $this->at(1.0, 1));
        $this->memory('half alike', $this->at(0.5, 2));

        $found = fn () => array_map(fn ($r) => $r['memory']->content, $this->associative('q', ['similarity_threshold' => 0.9]));

        $this->assertSame(['seed', 'half alike'], $found());

        $this->fakeLinkFloor = 0.6;
        $this->assertSame(['seed'], $found());
    }

    public function test_keyword_search_prefers_the_fresh_one_but_still_finds_the_old(): void
    {
        $old   = $this->memory('server moved to the new rack', null, [], 95);
        $fresh = $this->memory('server moved to the new rack', null, [], 1);

        $found = app(TfIdfService::class)->findSimilar('server rack', collect([$old, $fresh]), 5, 0.1, true);

        $this->assertSame([$fresh->id, $old->id], array_map(fn ($r) => $r['document']->id, $found));
        $this->assertEqualsWithDelta($found[0]['similarity'], $found[1]['similarity'], 1e-9);
        $this->assertLessThanOrEqual(1.0, $found[1]['similarity']);
    }

    // ── What the agent reads ─────────────────────────────────────────────────

    private function layer(string $mode): PresetRagConfig
    {
        $presets = \Mockery::mock(PresetServiceInterface::class);
        $presets->shouldReceive('findById')->andReturn($this->preset);
        $this->app->instance(PresetServiceInterface::class, $presets);
        $this->preset->setAttribute('pulse_dates', false);

        $config = new PresetRagConfig([
            'rag_preset_id' => $this->preset->id, 'is_primary' => false, 'sources' => ['vector_memory'],
            'rag_mode' => $mode, 'rag_engine' => 'embedding', 'rag_results' => 5,
        ]);
        $config->id = 7;
        $config->setRelation('preset', $this->preset);

        return $config;
    }

    private function block(string $mode): string
    {
        return (string) app(FixedQueryEnricher::class)
            ->enrichWithConfig($this->preset, [['role' => 'user', 'content' => 'spiral']], $this->layer($mode))
            ->getResponse();
    }

    public function test_the_block_shows_plain_similarity_and_marks_linked_memories(): void
    {
        $this->fakeLinkFloor          = 0.6;
        $this->fakeFloor              = 0.44;
        $this->queryVectors['spiral'] = $this->at(1.0, 1);
        $this->memory('the seed', $this->at(0.70, 1), ['access_count' => 100, 'last_accessed_at' => now()], 90);
        $this->memory('its neighbour', $this->at(0.10, 1));

        $this->assertMatchesRegularExpression(
            '/\[SEMANTIC ASSOCIATIVE MEMORY\]\n1\. \[[^\]]*\| 70%\] the seed\n2\. \[[^\]]*\| linked\] its neighbour/',
            $this->block('associative')
        );
    }

    /** Five notes linked to a strong seed fill the list; the direct match comes from the plain search. */
    public function test_a_direct_match_is_not_labelled_as_a_keyword_match(): void
    {
        $this->fakeLinkFloor          = 0.6;
        $this->fakeFloor              = 0.44;
        $this->queryVectors['spiral'] = $this->at(1.0, 1);
        $this->memory('seed', $this->at(0.95, 1));
        foreach (range(1, 5) as $i) {
            $this->memory("linked {$i}", $this->at(0.80 + $i / 1000, 1));
        }
        $this->memory('written by words: spiral', null, [], 95);
        $this->memory('direct', $this->at(0.82, 2), [], 200);

        $text = $this->block('associative');

        $this->assertStringContainsString("[SEMANTIC MEMORY]\n", $text);
        $this->assertMatchesRegularExpression('/\[SEMANTIC MEMORY\]\n1\. \[[^\]]*\| 8\d(\.\d)?%\]/', $text);
        $this->assertStringNotContainsString('no embedding yet', $text, 'everything here was found by meaning');
    }

    public function test_records_without_a_vector_are_labelled_as_such_in_every_query(): void
    {
        $this->fakeFloor              = 0.44;
        $this->queryVectors['spiral'] = $this->at(1.0, 1);
        $this->memory('by meaning', $this->at(0.60, 2));
        $this->memory('spiral by words', null, [], 95);

        $text = $this->block('flat');

        $this->assertStringContainsString('by meaning', explode('[KEYWORD MEMORY — no embedding yet]', $text)[0]);
        $this->assertStringContainsString('spiral by words', explode('[KEYWORD MEMORY — no embedding yet]', $text)[1] ?? '');
    }
}

class FixedQueryEnricher extends RagContextEnricher
{
    protected function formulateQueries(AiPreset $ragPreset, AiPreset $mainPreset, array $context, bool $isPrimary): ?array
    {
        return ['spiral'];
    }
}
