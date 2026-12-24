<?php

namespace Tests\Feature\Chat;

use App\Services\Agent\Capabilities\Vision\VisionImageStore;
use App\Services\Chat\MessageCleaner;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\Feature\Memory\Concerns\UsesMemorySandbox;
use Tests\TestCase;

/** Old messages go only when the preset asks, and never from under the agent. */
class MessageCleanerTest extends TestCase
{
    use UsesMemorySandbox;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpMemorySandbox();
        $this->preset->forceFill([
            'max_context_limit' => 8, 'max_context_limit_extended' => null,
            'compaction_watchdog_limit' => null, 'compressor_preset_id' => null, 'message_cleanup_days' => 30,
        ]);
    }

    /** @param array<string, mixed> $extra */
    private function messages(int $count, int $daysAgo, array $extra = []): void
    {
        DB::table('messages')->insert(array_map(fn ($i) => $extra + [
            'preset_id' => $this->preset->id, 'role' => 'assistant', 'content' => "{$daysAgo}d {$i}", 'compacted' => false,
            'system_prompt' => 'PROMPT', 'metadata' => null, 'created_at' => now()->subDays($daysAgo), 'updated_at' => now()->subDays($daysAgo),
        ], range(1, $count)));
    }

    private function clean(string $mode, bool $dryRun = false): int
    {
        $this->preset->message_cleanup = $mode;

        return app(MessageCleaner::class)->clean($this->preset, $dryRun)['affected'];
    }

    private function left(): int
    {
        return DB::table('messages')->where('preset_id', $this->preset->id)->count();
    }

    public function test_by_default_nothing_happens(): void
    {
        $this->messages(150, 400);

        foreach ([null, 'keep', 'something unknown'] as $mode) {
            $this->preset->message_cleanup = $mode;
            $this->assertSame(0, app(MessageCleaner::class)->clean($this->preset)['affected']);
        }
        $this->assertSame(150, DB::table('messages')->whereNotNull('system_prompt')->count());
    }

    public function test_clearing_prompts_leaves_the_conversation_whole(): void
    {
        $this->messages(700, 40);
        $this->messages(5, 1);
        $this->messages(3, 40, ['preset_id' => 999]);
        $before = DB::table('messages')->orderBy('id')->get(['id', 'content', 'updated_at'])->toArray();

        $this->assertSame(700, $this->clean('prompts', dryRun: true));
        $this->assertSame(708, DB::table('messages')->whereNotNull('system_prompt')->count(), 'a dry run changes nothing');

        $this->assertSame(700, $this->clean('prompts'));
        $this->assertSame(0, $this->clean('prompts'), 'nothing left to do');

        $this->assertEquals($before, DB::table('messages')->orderBy('id')->get(['id', 'content', 'updated_at'])->toArray());
        $this->assertSame(8, DB::table('messages')->whereNotNull('system_prompt')->count(), 'recent ones and other presets keep theirs');
    }

    public function test_deleting_takes_old_messages_of_this_preset_only(): void
    {
        $this->messages(700, 40);
        $this->messages(120, 1);
        $this->messages(3, 40, ['preset_id' => 999]);

        $this->assertSame(700, $this->clean('delete', dryRun: true));
        $this->assertSame(820, $this->left());
        $this->assertSame(700, $this->clean('delete'));
        $this->assertSame(120, $this->left());
        $this->assertSame(3, DB::table('messages')->where('preset_id', 999)->count());
    }

    public function test_a_long_silent_agent_keeps_its_context(): void
    {
        $this->messages(250, 90);
        $this->assertSame(150, $this->clean('delete'));
        $this->assertSame(100, $this->left());

        $this->preset->forceFill(['max_context_limit_extended' => 150, 'compaction_watchdog_limit' => 20]);
        $this->messages(170, 90);
        $this->assertSame(100, $this->clean('delete'));
        $this->assertSame(170, $this->left(), 'a window larger than the minimum is kept whole');
    }

    public function test_with_compaction_only_folded_messages_go(): void
    {
        $this->preset->compressor_preset_id = 5;
        $this->messages(50, 90, ['compacted' => true]);
        $this->messages(300, 90);

        $this->assertSame(50, $this->clean('delete'));
        $this->assertSame(300, $this->left());
    }

    public function test_images_go_with_their_message(): void
    {
        $this->messages(1, 90, ['metadata' => json_encode(['images' => [['file' => 'old.jpg']]])]);
        $this->messages(100, 1, ['metadata' => json_encode(['images' => [['file' => 'new.jpg']]])]);

        $store = Mockery::mock(VisionImageStore::class);
        $store->shouldReceive('deleteRefs')->once()->with($this->preset->id, [['file' => 'old.jpg']]);
        $this->app->instance(VisionImageStore::class, $store);

        $this->assertSame(1, $this->clean('delete'));
    }
}
