<?php

namespace Tests\Feature\Memory;

use App\Models\JournalEntry;
use App\Models\PersonMemory;
use App\Models\Skill;
use App\Models\SkillItem;
use App\Models\VectorMemory;
use Illuminate\Support\Carbon;
use Tests\Feature\Memory\Concerns\UsesMemorySandbox;
use Tests\TestCase;

/**
 * vectormemory:embed brings every store to the current model: missing and
 * foreign vectors always, unknown-model vectors with --reembed-unknown, and
 * it stops instead of looping when the API keeps failing.
 */
class EmbedCommandTest extends TestCase
{
    use UsesMemorySandbox;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpMemorySandbox();
    }

    private function seedStores(?string $model, ?array $embedding): void
    {
        $vec = fn () => $embedding;
        VectorMemory::create([
            'preset_id' => $this->preset->id, 'domain' => VectorMemory::DEFAULT_DOMAIN, 'content' => 'note',
            'tfidf_vector' => [], 'keywords' => [], 'embedding' => $vec(), 'embedding_model' => $model,
        ]);
        JournalEntry::create([
            'preset_id' => $this->preset->id, 'recorded_at' => Carbon::now(), 'summary' => 'episode',
            'embedding' => $vec(), 'embedding_model' => $model,
        ]);
        PersonMemory::create([
            'preset_id' => $this->preset->id, 'person_name' => 'Max', 'content' => 'fact', 'position' => 1,
            'embedding' => $vec(), 'embedding_model' => $model,
        ]);
        $skill = Skill::create(['preset_id' => $this->preset->id, 'title' => 'T', 'number' => Skill::count() + 1]);
        SkillItem::create(['skill_id' => $skill->id, 'number' => 1, 'content' => 'item',
            'embedding' => $vec(), 'embedding_model' => $model]);
    }

    private function models(): array
    {
        return [
            'notes'   => VectorMemory::pluck('embedding_model')->all(),
            'journal' => JournalEntry::pluck('embedding_model')->all(),
            'persons' => PersonMemory::pluck('embedding_model')->all(),
            'skills'  => SkillItem::pluck('embedding_model')->all(),
        ];
    }

    public function test_brings_every_store_to_the_current_model(): void
    {
        foreach (['note', 'episode', 'fact', 'item'] as $text) {
            $this->queryVectors[$text] = $this->axis(1);
        }
        $this->seedStores(null, null);                       // missing
        $this->seedStores('test:model-b', $this->axis(0));   // foreign
        $this->seedStores(null, $this->axis(0));             // legacy, model unknown

        $args = ['--preset' => $this->preset->id, '--journal' => true, '--persons' => true,
                 '--skills' => true, '--sleep' => 0];

        $this->artisan('vectormemory:embed', $args)->assertExitCode(0);
        foreach ($this->models() as $store => $models) {
            $this->assertSame(['test:model-a', 'test:model-a', null], $models, "{$store}: unknown kept without the flag");
        }

        $this->artisan('vectormemory:embed', $args + ['--reembed-unknown' => true])->assertExitCode(0);
        foreach ($this->models() as $store => $models) {
            $this->assertSame(['test:model-a', 'test:model-a', 'test:model-a'], $models, $store);
        }
    }

    public function test_stops_when_nothing_can_be_embedded(): void
    {
        // No vectors known for these texts: every embed fails.
        $this->seedStores(null, null);

        $this->artisan('vectormemory:embed', [
            '--preset' => $this->preset->id, '--journal' => true, '--persons' => true, '--skills' => true, '--sleep' => 0,
        ])->assertExitCode(1); // finished (with failures) instead of looping forever
    }
}
