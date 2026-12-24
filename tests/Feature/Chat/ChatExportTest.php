<?php

namespace Tests\Feature\Chat;

use App\Contracts\Chat\ChatExporterServiceInterface;
use App\Contracts\Chat\ChatServiceInterface;
use App\Models\Message;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Memory\Concerns\UsesMemorySandbox;
use Tests\TestCase;

/** Exporting a conversation must not depend on how long it is. */
class ChatExportTest extends TestCase
{
    use UsesMemorySandbox;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpMemorySandbox();
        // Read by services the chat depends on
        Schema::create('options', function (Blueprint $t) {
            $t->id();
            $t->string('key');
            $t->text('value')->nullable();
            $t->timestamps();
        });
        $this->travelTo('2026-12-24 12:00:00');
    }

    private function message(string $role, string $content, array $extra = []): void
    {
        DB::table('messages')->insert($extra + [
            'preset_id' => $this->preset->id, 'role' => $role, 'content' => $content,
            'system_prompt' => 'SECRETLY HUGE PROMPT', 'metadata' => null, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function export(string $format): string
    {
        $response = app(ChatExporterServiceInterface::class)->export($format, $this->preset->id);

        ob_start();
        $response->sendContent();

        return (string) ob_get_clean();
    }

    public function test_the_text_files_look_as_before(): void
    {
        $this->message('user', "hi\nthere");
        $this->message('thinking', 'hm');

        $this->assertSame(
            "Chat Export\nGenerated: 2026-12-24 12:00:00\nTotal messages: 2\n" . str_repeat('=', 50) . "\n"
            . "\n[2026-12-24 12:00:00] User:\nhi\nthere\n"
            . "\n[2026-12-24 12:00:00] AI Thinking:\nhm\n",
            $this->export('txt')
        );
        $this->assertSame(
            "# Chat Export\n\n**Generated:** 2026-12-24 12:00:00\n**Total messages:** 2\n\n---\n"
            . "\n##  User\n*2026-12-24 12:00:00*\n\nhi\nthere\n\n---\n"
            . "\n## AI Thinking\n*2026-12-24 12:00:00*\n\nhm\n\n---\n",
            $this->export('markdown')
        );
    }

    public function test_the_json_file_is_the_same_as_encoding_it_whole(): void
    {
        $this->message('user', "привет \"quotes\"\nnew line", ['from_user_id' => 1]);
        $this->message('command', 'x', ['metadata' => json_encode(['a' => ['b' => [1, 2]], 'empty' => []])]);

        $expected = json_encode([
            'exported_at'    => now()->toISOString(),
            'total_messages' => 2,
            'options'        => [],
            'messages'       => Message::orderBy('id')->get()->map(fn ($m) => [
                'id' => $m->id, 'role' => $m->role, 'content' => $m->content, 'from_user_id' => $m->from_user_id,
                'is_visible_to_user' => $m->is_visible_to_user, 'created_at' => $m->created_at->toISOString(), 'metadata' => $m->metadata,
            ])->all(),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);

        $this->assertSame($expected, $this->export('json'));
    }

    public function test_an_empty_history_and_broken_bytes_still_give_valid_json(): void
    {
        $this->assertSame([], json_decode($this->export('json'), true, flags: JSON_THROW_ON_ERROR)['messages']);

        $this->message('result', "cut \xD0 here");
        $this->assertCount(1, json_decode($this->export('json'), true, flags: JSON_THROW_ON_ERROR)['messages']);
    }

    public function test_long_histories_come_whole_in_order_and_without_prompts(): void
    {
        foreach (range(1, 450) as $i) {
            $this->message('user', "m{$i}");
        }
        DB::table('messages')->insert(['preset_id' => 999, 'role' => 'user', 'content' => 'someone else', 'created_at' => now()]);

        $data = json_decode($this->export('json'), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(450, $data['total_messages']);
        $this->assertSame(array_map(fn ($i) => "m{$i}", range(1, 450)), array_column($data['messages'], 'content'));

        $first = app(ChatServiceInterface::class)->streamAllMessages($this->preset->id)['messages']->first();
        $this->assertArrayNotHasKey('system_prompt', $first->getAttributes());
    }
}
