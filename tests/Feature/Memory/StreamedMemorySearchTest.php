<?php

namespace Tests\Feature\Memory;

use App\Models\JournalEntry;
use App\Models\VectorMemory;
use App\Services\Agent\Journal\JournalService;
use App\Services\Agent\VectorMemory\EmbeddingAssociativeVectorMemoryService;
use App\Services\Agent\VectorMemory\EmbeddingVectorMemoryService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Carbon;
use Tests\Feature\Memory\Concerns\UsesMemorySandbox;
use Tests\TestCase;

/**
 * Embedding search streams the stored vectors instead of loading every
 * record: relevance decides what is searched, never popularity, and the
 * filters (domain, time) still scope the result.
 */
class StreamedMemorySearchTest extends TestCase
{
    use UsesMemorySandbox;

    private const DIM = 8;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpMemorySandbox();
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
