<?php

namespace Tests\Feature\Memory;

use App\Models\VectorMemory;
use App\Services\Agent\VectorMemory\VectorMemoryService;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Memory\Concerns\UsesMemorySandbox;
use Tests\TestCase;

/** Exporting vector memory must not depend on how much of it there is. */
class VectorMemoryExportTest extends TestCase
{
    use UsesMemorySandbox;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpMemorySandbox();
        $this->travelTo('2026-12-24 12:00:00');
    }

    private function memory(string $content, array $extra = []): void
    {
        DB::table('vector_memories')->insert($extra + [
            'preset_id' => $this->preset->id, 'domain' => 'work', 'content' => $content,
            'tfidf_vector' => json_encode(['a' => 0.5, 'b' => 0.5]), 'keywords' => json_encode(['a', 'b']),
            'embedding' => json_encode(array_fill(0, 1024, 0.1)), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function export(): string
    {
        $result = app(VectorMemoryService::class)->exportVectorMemories($this->preset);
        $this->assertTrue($result['success']);

        ob_start();
        ($result['stream'])();

        return (string) ob_get_clean();
    }

    public function test_the_file_is_the_same_as_encoding_it_whole(): void
    {
        $this->memory("старая \"запись\"\nв две строки");
        $this->memory('new', ['access_count' => 3, 'last_accessed_at' => now(), 'keywords' => json_encode([])]);

        $expected = json_encode([
            'preset'         => ['id' => $this->preset->id, 'name' => $this->preset->name],
            'export_date'    => now()->toISOString(),
            'export_version' => 3,
            'total_memories' => 2,
            'memories'       => VectorMemory::orderByDesc('id')->get()->map(fn ($m) => [
                'id' => $m->id, 'domain' => $m->domain, 'content' => $m->content, 'keywords' => $m->keywords,
                'importance' => $m->importance, 'access_count' => $m->access_count,
                'last_accessed_at' => $m->last_accessed_at?->toISOString(), 'vector_size' => 2,
                'created_at' => $m->created_at->toISOString(), 'updated_at' => $m->updated_at->toISOString(),
            ])->all(),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);

        $this->assertSame($expected, $this->export());
    }

    public function test_a_large_memory_comes_whole_and_only_its_own(): void
    {
        foreach (range(1, 450) as $i) {
            $this->memory("m{$i}");
        }
        $this->memory('someone else', ['preset_id' => 999]);
        $this->memory("cut \xD0 here");

        $data = json_decode($this->export(), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(451, $data['total_memories']);
        $this->assertSame(array_map(fn ($i) => "m{$i}", range(450, 1)), array_slice(array_column($data['memories'], 'content'), 1));
    }

    public function test_nothing_to_export_is_said_plainly(): void
    {
        $this->assertFalse(app(VectorMemoryService::class)->exportVectorMemories($this->preset)['success']);
    }
}
