<?php

namespace Tests\Feature\Memory;

use App\Contracts\Agent\Capabilities\EmbeddingServiceInterface;
use App\Models\AiPreset;
use App\Models\JournalEntry;
use App\Models\VectorMemory;
use App\Services\Agent\Capabilities\Embedding\EmbeddingService;
use App\Services\Agent\Journal\JournalService;
use App\Services\Agent\VectorMemory\EmbeddingAssociativeVectorMemoryService;
use App\Services\Agent\VectorMemory\EmbeddingVectorMemoryService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Embedding search streams the stored vectors instead of loading every
 * record: relevance decides what is searched, never popularity, and the
 * filters (domain, time) still scope the result.
 */
class StreamedMemorySearchTest extends TestCase
{
    private const DIM = 8;

    private AiPreset $preset;

    /** @var array<string, float[]> */
    private array $queryVectors = [];

    protected function setUp(): void
    {
        parent::setUp();

        // Pin this test to its own in-memory sqlite connection, whatever the
        // environment says. Inside the app container DB_CONNECTION=mysql
        // overrides phpunit.xml, and the schema below must never be created
        // in a real database.
        if (!extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('pdo_sqlite is not available.');
        }
        config([
            'database.connections.memory_search_test' => [
                'driver'   => 'sqlite',
                'database' => ':memory:',
                'prefix'   => '',
            ],
            'database.default' => 'memory_search_test',
        ]);
        DB::purge('memory_search_test');
        DB::setDefaultConnection('memory_search_test');
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->fail('Refusing to run: default connection is not sqlite.');
        }

        // The project migrations are MySQL-specific; build just the tables
        // these services touch on the in-memory sqlite test connection.
        Schema::create('ai_presets', function (Blueprint $t) {
            $t->id();
            $t->string('name')->nullable();
            $t->timestamps();
        });
        Schema::create('vector_memories', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('preset_id');
            $t->string('domain')->default('default');
            $t->text('content');
            $t->json('tfidf_vector')->nullable();
            $t->json('keywords')->nullable();
            $t->float('importance')->default(1.0);
            $t->unsignedInteger('access_count')->default(0);
            $t->timestamp('last_accessed_at')->nullable();
            $t->json('embedding')->nullable();
            $t->unsignedSmallInteger('embedding_dim')->nullable();
            $t->timestamps();
        });
        Schema::create('agent_journal', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('preset_id');
            $t->timestamp('recorded_at');
            $t->string('type', 32)->default('observation');
            $t->string('summary', 255);
            $t->text('details')->nullable();
            $t->string('outcome', 32)->nullable();
            $t->json('tfidf_vector')->nullable();
            $t->json('embedding')->nullable();
            $t->unsignedSmallInteger('embedding_dim')->nullable();
            $t->timestamps();
        });

        $id = DB::table('ai_presets')->insertGetId(['name' => 'test']);
        $this->preset = AiPreset::query()->findOrFail($id);

        // A real EmbeddingService (real cosine) with embed() answered from
        // $queryVectors. Not a Mockery partial: Mockery records every call's
        // arguments, which would hold every scanned vector in memory.
        $embedding = (new \ReflectionClass(new class extends EmbeddingService {
            public array $vectors = [];
            public function __construct() {}
            public function isAvailable(AiPreset $preset): bool { return true; }
            public function embed(string $text, AiPreset $preset): ?array { return $this->vectors[$text] ?? null; }
        }))->newInstanceWithoutConstructor();
        $embedding->vectors = &$this->queryVectors;

        $this->app->instance(EmbeddingService::class, $embedding);
        $this->app->instance(EmbeddingServiceInterface::class, $embedding);
    }

    /** Unit vector along one axis, optionally blended with another. */
    private function axis(int $i, int $j = -1, float $mix = 0.0): array
    {
        $v = array_fill(0, self::DIM, 0.0);
        $v[$i] = 1.0 - $mix;
        if ($j >= 0) {
            $v[$j] = $mix;
        }
        return $v;
    }

    private function memory(string $content, array $embedding, array $extra = []): VectorMemory
    {
        return VectorMemory::create(array_merge([
            'preset_id'    => $this->preset->id,
            'domain'       => VectorMemory::DEFAULT_DOMAIN,
            'content'      => $content,
            'tfidf_vector' => [],
            'keywords'     => [],
            'importance'   => 1.0,
            'embedding'    => $embedding,
            'embedding_dim' => count($embedding),
        ], $extra));
    }

    public function test_rare_relevant_memory_is_found_among_many_popular_ones(): void
    {
        // 1100 popular memories pointing elsewhere — more than the old
        // popularity cap of 1000, which used to push the relevant one out.
        for ($i = 0; $i < 1100; $i++) {
            $this->memory("noise {$i}", $this->axis(1 + $i % 6), [
                'importance'   => 5.0,
                'access_count' => 100,
            ]);
        }
        $target = $this->memory('the one that matters', $this->axis(0), [
            'importance'   => 1.0,
            'access_count' => 0,
        ]);

        $this->queryVectors['what matters'] = $this->axis(0);

        foreach ([EmbeddingAssociativeVectorMemoryService::class, EmbeddingVectorMemoryService::class] as $class) {
            $result = $this->app->make($class)->searchVectorMemories($this->preset, 'what matters', [
                'search_limit' => 3,
            ]);

            $this->assertTrue($result['success'], $class);
            $this->assertSame($target->id, $result['results'][0]['memory']->id, $class);
            $this->assertSame(1101, $result['total_searched'], $class);
        }
    }

    public function test_associative_walk_reaches_a_memory_far_from_the_query(): void
    {
        $seed   = $this->memory('seed', $this->axis(0));
        // Close to the seed (cos ≈ 0.6), far from the query (cos ≈ 0.6 too
        // but below nothing) — make it clearly off-query instead:
        $bridge = $this->memory('bridge', $this->axis(0, 1, 0.5));
        $far    = $this->memory('far', $this->axis(1, 2, 0.3));

        $this->queryVectors['seed topic'] = $this->axis(0);

        $result = $this->app->make(EmbeddingAssociativeVectorMemoryService::class)
            ->searchVectorMemories($this->preset, 'seed topic', [
                'search_limit'         => 5,
                'similarity_threshold' => 0.9, // only the seed is a seed
            ]);

        $ids = array_map(fn ($r) => $r['memory']->id, $result['results']);
        $this->assertSame($seed->id, $ids[0]);
        $this->assertContains($bridge->id, $ids, 'first hop from the seed');
        $this->assertContains($far->id, $ids, 'second hop, via the bridge');
    }

    public function test_domain_filter_still_scopes_the_scan(): void
    {
        $this->memory('in work', $this->axis(0), ['domain' => 'work']);
        $other = $this->memory('in private', $this->axis(0), ['domain' => 'private']);

        $this->queryVectors['topic'] = $this->axis(0);

        $result = $this->app->make(EmbeddingAssociativeVectorMemoryService::class)
            ->searchVectorMemories($this->preset, 'topic', ['domains' => ['work'], 'search_limit' => 5]);

        $ids = array_map(fn ($r) => $r['memory']->id, $result['results']);
        $this->assertNotContains($other->id, $ids);
        $this->assertCount(1, $ids);
    }

    public function test_journal_semantic_search_streams_and_ranks(): void
    {
        $now = Carbon::now();
        for ($i = 0; $i < 300; $i++) {
            JournalEntry::create([
                'preset_id'     => $this->preset->id,
                'recorded_at'   => $now->copy()->subDays(1),
                'type'          => 'observation',
                'summary'       => "routine {$i}",
                'embedding'     => $this->axis(1 + $i % 6),
                'embedding_dim' => self::DIM,
            ]);
        }
        $old = JournalEntry::create([
            'preset_id'     => $this->preset->id,
            'recorded_at'   => $now->copy()->subDays(90),
            'type'          => 'decision',
            'summary'       => 'the decision about the server',
            'embedding'     => $this->axis(0),
            'embedding_dim' => self::DIM,
        ]);

        $this->queryVectors['server decision'] = $this->axis(0);

        $journal = $this->app->make(JournalService::class);
        $entries = $journal->searchEntries($this->preset, 'server decision', 3);

        $this->assertNotEmpty($entries);
        $this->assertSame($old->id, $entries[0]->id);

        // A date-only query is a chronological listing, cut in SQL.
        $listing = $journal->searchEntries($this->preset, 'yesterday', 5);
        $this->assertCount(5, $listing);
        $this->assertNotContains($old->id, array_map(fn ($e) => $e->id, $listing));
    }
}
