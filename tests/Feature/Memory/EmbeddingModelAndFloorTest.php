<?php

namespace Tests\Feature\Memory;

use App\Contracts\Agent\VectorMemory\VectorMemoryFactoryInterface;
use App\Models\JournalEntry;
use App\Models\PersonMemory;
use App\Models\SkillItem;
use App\Models\VectorMemory;
use App\Services\Agent\Capabilities\Embedding\Drivers\NovitaEmbeddingProvider;
use App\Services\Agent\Capabilities\Embedding\EmbeddingRegistry;
use App\Services\Agent\Capabilities\Embedding\EmbeddingService;
use App\Services\Agent\Journal\JournalService;
use App\Services\Agent\Knowledge\KnowledgeRouter;
use App\Services\Agent\Memory\PersonMemoryService;
use App\Services\Agent\Skills\SkillService;
use App\Services\Agent\VectorMemory\EmbeddingAssociativeVectorMemoryService;
use App\Services\Agent\VectorMemory\EmbeddingVectorMemoryService;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Carbon;
use Mockery;
use Psr\Log\NullLogger;
use Tests\Feature\Memory\Concerns\UsesMemorySandbox;
use Tests\TestCase;

/**
 * Vectors are only compared within one embedding model, the capability's
 * relevance floor cuts noise everywhere, recall shows similarity, and skill
 * items are searched by meaning.
 */
class EmbeddingModelAndFloorTest extends TestCase
{
    use UsesMemorySandbox;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpMemorySandbox();
    }

    private function note(string $content, array $embedding, ?string $model = 'test:model-a'): VectorMemory
    {
        return VectorMemory::create([
            'preset_id'       => $this->preset->id,
            'domain'          => VectorMemory::DEFAULT_DOMAIN,
            'content'         => $content,
            'tfidf_vector'    => [],
            'keywords'        => [],
            'importance'      => 1.0,
            'embedding'       => $embedding,
            'embedding_dim'   => count($embedding),
            'embedding_model' => $model,
        ]);
    }

    private function ids(array $result): array
    {
        return array_map(fn ($r) => $r['memory']->id, $result['results'] ?? []);
    }

    // ── model identity ───────────────────────────────────────────────────────

    public function test_vectors_of_another_model_are_not_compared(): void
    {
        $same    = $this->note('same model', $this->axis(0));
        $legacy  = $this->note('legacy, model unknown', $this->axis(0), null);
        $foreign = $this->note('other model, same dimension', $this->axis(0), 'test:model-b');

        $this->queryVectors['q'] = $this->axis(0);

        foreach ([EmbeddingAssociativeVectorMemoryService::class, EmbeddingVectorMemoryService::class] as $class) {
            $result = $this->app->make($class)->searchVectorMemories($this->preset, 'q', ['search_limit' => 5]);

            $embedded = array_map(
                fn ($r) => $r['memory']->id,
                array_filter($result['results'], fn ($r) => str_starts_with($r['source'] ?? '', 'embedding'))
            );
            $this->assertContains($same->id, $embedded, $class);
            $this->assertContains($legacy->id, $embedded, "{$class}: unknown model is assumed current");
            $this->assertNotContains($foreign->id, $embedded, "{$class}: foreign vector must not be compared");
        }
    }

    public function test_writes_stamp_the_model(): void
    {
        $this->queryVectors['remember this'] = $this->axis(3);
        $result = $this->app->make(EmbeddingVectorMemoryService::class)
            ->storeVectorMemory($this->preset, 'remember this');

        $this->assertSame('test:model-a', $result['memory']->fresh()->embedding_model);
    }

    public function test_backfill_reembeds_foreign_and_on_request_unknown(): void
    {
        $foreign = $this->note('foreign', $this->axis(1), 'test:model-b');
        $legacy  = $this->note('legacy', $this->axis(1), null);
        $this->queryVectors['foreign'] = $this->axis(2);
        $this->queryVectors['legacy']  = $this->axis(2);

        $service = $this->app->make(EmbeddingVectorMemoryService::class);

        $first = $service->backfillEmbeddings($this->preset, 50);
        $this->assertSame(1, $first['processed']);
        $this->assertSame('test:model-a', $foreign->fresh()->embedding_model);
        $this->assertNull($legacy->fresh()->embedding_model);

        $second = $service->backfillEmbeddings($this->preset, 50, includeUnknown: true);
        $this->assertSame(1, $second['processed']);
        $this->assertSame('test:model-a', $legacy->fresh()->embedding_model);
        $this->assertSame(0, $second['remaining']);
    }

    public function test_person_search_skips_foreign_vectors_and_uses_shared_cosine(): void
    {
        $this->queryVectors['who'] = $this->axis(0);
        foreach (['test:model-a' => 'matching fact', 'test:model-b' => 'foreign fact'] as $model => $content) {
            PersonMemory::create([
                'preset_id'       => $this->preset->id,
                'person_name'     => 'Sergey',
                'content'         => $content,
                'position'        => 1,
                'embedding'       => $this->axis(0),
                'embedding_dim'   => 8,
                'embedding_model' => $model,
            ]);
        }
        // A shorter vector used to get a partial cosine; now it is simply 0.
        PersonMemory::create([
            'preset_id' => $this->preset->id, 'person_name' => 'Sergey', 'content' => 'short vector',
            'position'  => 2, 'embedding' => [1.0, 0.0], 'embedding_dim' => 2, 'embedding_model' => null,
        ]);

        $message = $this->app->make(PersonMemoryService::class)->searchFacts($this->preset, 'who')['message'];

        $this->assertStringContainsString('matching fact', $message);
        $this->assertStringNotContainsString('| 100%] foreign fact', $message);
        $this->assertStringNotContainsString('short vector', $message);
    }

    // ── relevance floor ──────────────────────────────────────────────────────

    public function test_floor_cuts_weak_neighbours_in_every_store(): void
    {
        // cos(query, weak) = 0.6 / sqrt(0.6^2 + 0.4^2) ≈ 0.83 — strong;
        // cos(query, noise) ≈ 0.35 — passes the default 0.2, not a 0.5 floor.
        $strong = $this->note('strong', $this->axis(0));
        $noise  = $this->note('noise', $this->axis(1, 0, 0.26));
        $this->queryVectors['q'] = $this->axis(0);

        $journalNoise = JournalEntry::create([
            'preset_id' => $this->preset->id, 'recorded_at' => Carbon::now(), 'summary' => 'noisy episode',
            'embedding' => $this->axis(1, 0, 0.26), 'embedding_dim' => 8, 'embedding_model' => 'test:model-a',
        ]);

        $search  = fn () => $this->ids(
            $this->app->make(EmbeddingAssociativeVectorMemoryService::class)
                ->searchVectorMemories($this->preset, 'q', ['search_limit' => 5, 'chain_depth' => 0])
        );
        $journal = fn () => array_map(fn ($e) => $e->id, $this->app->make(JournalService::class)->searchEntries($this->preset, 'q', 5));

        $this->assertContains($noise->id, $search(), 'without a floor the weak neighbour passes');
        $this->assertContains($journalNoise->id, $journal());

        $this->fakeFloor = 0.5;

        $this->assertSame([$strong->id], $search());
        $this->assertNotContains($journalNoise->id, $journal());
    }

    public function test_real_service_reads_model_and_floor_from_the_capability(): void
    {
        $provider = new NovitaEmbeddingProvider(
            $this->app->make(HttpFactory::class),
            new NullLogger(),
            ['api_key' => 'x', 'model' => 'baai/bge-m3', 'relevance_floor' => 45]
        );
        $registry = Mockery::mock(EmbeddingRegistry::class);
        $registry->shouldReceive('makeForPreset')->andReturn($provider);

        $service = new EmbeddingService($registry, $this->app->make(Cache::class), new NullLogger());

        $this->assertSame('novita:baai/bge-m3', $service->modelKey($this->preset));
        $this->assertEqualsWithDelta(0.45, $service->threshold($this->preset, 0.2), 1e-9);
        $this->assertEqualsWithDelta(0.6, $service->threshold($this->preset, 0.6), 1e-9, 'never lowers a store default');
    }

    // ── recall output ────────────────────────────────────────────────────────

    public function test_recall_shows_similarity_for_notes_and_episodes(): void
    {
        $this->note('a note about the server', $this->axis(0));
        JournalEntry::create([
            'preset_id' => $this->preset->id, 'recorded_at' => Carbon::now(), 'summary' => 'fixed the server',
            'embedding' => $this->axis(0), 'embedding_dim' => 8, 'embedding_model' => 'test:model-a',
        ]);
        $this->queryVectors['server'] = $this->axis(0);

        $out = $this->app->make(KnowledgeRouter::class)->recall($this->preset, 'server', ['note', 'episode'], [
            'memory_mode'   => VectorMemoryFactoryInterface::MODE_ASSOCIATIVE,
            'memory_engine' => VectorMemoryFactoryInterface::ENGINE_EMBEDDING,
        ]);

        $this->assertMatchesRegularExpression('/\[#\d+\] \(100%\) a note about the server/', $out);
        $this->assertMatchesRegularExpression('/\(100%\) fixed the server/', $out);
    }

    // ── skills ───────────────────────────────────────────────────────────────

    public function test_skill_items_are_found_by_meaning_and_embedded_lazily(): void
    {
        $this->queryVectors['first write, then read it back'] = $this->axis(5);
        $this->queryVectors['how do I confirm a memory round-trip'] = $this->axis(5, 4, 0.1);

        $skills = $this->app->make(SkillService::class);
        $skills->addSkill($this->preset, 'Round-trip check', null, 'first write, then read it back');

        $item = SkillItem::query()->firstOrFail();
        $this->assertSame('test:model-a', $item->embedding_model, 'embedded on write');

        // An item that arrived without a vector (import, library) is embedded on search.
        $item->update(['embedding' => null, 'embedding_dim' => null, 'embedding_model' => null]);

        $message = $skills->searchItems($this->preset, 'how do I confirm a memory round-trip')['message'];

        $this->assertStringContainsString('first write, then read it back', $message);
        $this->assertNotNull($item->fresh()->embedding);
    }

    // ── calibration ──────────────────────────────────────────────────────────

    public function test_calibrate_command_reports_noise(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->note("note {$i}", $this->axis($i % 8));
        }
        foreach ([
            'квантовый банан в Антарктиде', 'фиолетовый жираф коллекционирует зелёные шляпы',
            'recipe for borscht for astronauts on Neptune', 'how many teeth does a submarine have',
        ] as $i => $q) {
            $this->queryVectors[$q] = $this->axis(0, 1 + $i, 0.7);
        }
        $this->queryVectors['real question'] = $this->axis(0);

        $this->artisan('embedding:calibrate', ['preset' => $this->preset->id, '--probe' => ['real question']])
            ->expectsOutputToContain('Suggested starting floor')
            ->assertExitCode(0);
    }
}
