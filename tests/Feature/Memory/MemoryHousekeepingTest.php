<?php

namespace Tests\Feature\Memory;

use App\Contracts\Agent\Ontology\OntologyServiceInterface;
use App\Contracts\Agent\VectorMemory\VectorMemoryFactoryInterface;
use App\Models\Message;
use App\Models\VectorMemory;
use App\Services\Agent\Knowledge\KnowledgeRouter;
use App\Services\Agent\Plugins\CompactPlugin;
use App\Services\Agent\Plugins\DTO\PluginExecutionContext;
use App\Services\Agent\VectorMemory\EmbeddingAssociativeVectorMemoryService;
use App\Services\Agent\VectorMemory\EmbeddingVectorMemoryService;
use App\Services\Agent\VectorMemory\NoteForgetter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Memory\Concerns\UsesMemorySandbox;
use Tests\TestCase;

/**
 * Safe forget in every entry point, recall reinforces but RAG doesn't,
 * recency as a tie-breaker, recall links ontology nodes from what it found,
 * and folds can be read back.
 */
class MemoryHousekeepingTest extends TestCase
{
    use UsesMemorySandbox;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpMemorySandbox();
    }

    private function note(string $content, array $embedding, array $extra = []): VectorMemory
    {
        return VectorMemory::create(array_merge([
            'preset_id'       => $this->preset->id,
            'domain'          => VectorMemory::DEFAULT_DOMAIN,
            'content'         => $content,
            'tfidf_vector'    => [],
            'keywords'        => [],
            'importance'      => 1.0,
            'embedding'       => $embedding,
            'embedding_dim'   => count($embedding),
            'embedding_model' => 'test:model-a',
        ], $extra));
    }

    // ── forget ───────────────────────────────────────────────────────────────

    public function test_forget_by_content_deletes_only_a_clear_near_verbatim_match(): void
    {
        $service   = $this->app->make(EmbeddingVectorMemoryService::class);
        $forgetter = $this->app->make(NoteForgetter::class);

        $a = $this->note('test word: orange', $this->axis(0));
        $b = $this->note('test word: apple', $this->axis(0, 1, 0.3));

        // Vague description: close to both, verbatim to neither — nothing deleted.
        $this->queryVectors['the test word note'] = $this->axis(0, 1, 0.15);
        $result = $forgetter->forgetByContent($service, $this->preset, 'the test word note');

        $this->assertStringContainsString('Nothing was deleted', $result['message']);
        $this->assertStringContainsString("[#{$a->id}]", $result['message']);
        $this->assertNotNull($a->fresh());
        $this->assertNotNull($b->fresh());

        // Verbatim and clearly ahead — deleted.
        $this->queryVectors['test word: orange'] = $this->axis(0);
        $result = $forgetter->forgetByContent($service, $this->preset, 'test word: orange');

        $this->assertSame($a->id, $result['deleted']->id);
        $this->assertNull($a->fresh());
        $this->assertNotNull($b->fresh());
    }

    // ── reinforcement ────────────────────────────────────────────────────────

    public function test_explicit_recall_reinforces_but_automatic_retrieval_does_not(): void
    {
        $note = $this->note('about the router', $this->axis(0));
        $this->queryVectors['router'] = $this->axis(0);
        $service = $this->app->make(EmbeddingAssociativeVectorMemoryService::class);

        $service->searchVectorMemories($this->preset, 'router', ['track_access' => false]);
        $this->assertSame(0, (int) $note->fresh()->access_count);

        $service->searchVectorMemories($this->preset, 'router');
        $this->assertSame(1, (int) $note->fresh()->access_count);
    }

    public function test_recency_is_a_tie_breaker_not_a_gate(): void
    {
        $service = $this->app->make(EmbeddingAssociativeVectorMemoryService::class);
        $score   = new \ReflectionMethod($service, 'compositeScore');

        $created = Carbon::now()->subDays(90);

        $neverRecalled = $score->invoke($service, 1.0, 0, null, $created);
        $recalledOnce  = $score->invoke($service, 1.0, 1, Carbon::now()->subDays(60), $created);
        $yearOld       = $score->invoke($service, 1.0, 0, null, Carbon::now()->subDays(365));
        $fresh         = $score->invoke($service, 1.0, 0, null, Carbon::now());

        $this->assertGreaterThan($yearOld, $fresh, 'time decays, it does not grow');
        $this->assertGreaterThan($neverRecalled, $recalledOnce, 'a recall must not rank a memory lower');
        $this->assertGreaterThanOrEqual(0.7, $yearOld / $fresh, 'old memories keep most of their weight');
    }

    // ── recall ↔ ontology ────────────────────────────────────────────────────

    public function test_recall_brings_nodes_named_in_found_records_but_not_hubs(): void
    {
        $ontology = $this->app->make(OntologyServiceInterface::class);
        $ontology->addNode($this->preset, ['name' => 'sergey', 'class' => 'person']);
        $ontology->addNode($this->preset, ['name' => 'ada', 'class' => 'agent']);

        $this->note('ada helped sergey with the router', $this->axis(0));
        $this->note('ada noted the router firmware', $this->axis(0, 1, 0.1));
        $this->note('ada rebooted the router', $this->axis(0, 1, 0.2));
        $this->queryVectors['router'] = $this->axis(0);

        $out = $this->app->make(KnowledgeRouter::class)->recall($this->preset, 'router', ['note', 'relation'], [
            'memory_mode'   => VectorMemoryFactoryInterface::MODE_ASSOCIATIVE,
            'memory_engine' => VectorMemoryFactoryInterface::ENGINE_EMBEDDING,
        ]);

        $this->assertStringContainsString('sergey', mb_strtolower(substr($out, strpos($out, '[Relations]') ?: 0)));
        $this->assertStringNotContainsString('[agent] ada', $out, 'a node in every found record is a hub');
    }

    // ── unfold ───────────────────────────────────────────────────────────────

    public function test_unfold_reads_back_the_folded_transcript(): void
    {
        $ids = [];
        foreach (['we discussed the router firmware', 'the agent proposed a reboot plan'] as $i => $text) {
            $ids[] = DB::table('messages')->insertGetId([
                'role' => $i ? 'assistant' : 'user', 'content' => $text, 'preset_id' => $this->preset->id,
                'compacted' => true, 'metadata' => null, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        DB::table('messages')->insert([
            'role' => 'user', 'content' => '[Recovered context] recap', 'preset_id' => $this->preset->id,
            'compacted' => false, 'created_at' => now(), 'updated_at' => now(),
            'metadata' => json_encode([
                'source'     => Message::SOURCE_COMPACTION,
                'kind'       => Message::KIND_RECAP,
                'compaction' => ['from_id' => $ids[0], 'to_id' => $ids[1]],
            ]),
        ]);

        $plugin  = $this->app->make(CompactPlugin::class);
        $context = new PluginExecutionContext(preset: $this->preset, config: [], enabled: true);

        $out = $plugin->unfold('', $context);

        $this->assertStringContainsString('Fold #1 — 2 messages', $out);
        $this->assertStringContainsString('user: we discussed the router firmware', $out);
        $this->assertStringContainsString('assistant: the agent proposed a reboot plan', $out);
        $this->assertStringContainsString('no fold #2', mb_strtolower($plugin->unfold('2', $context)));
    }
}
