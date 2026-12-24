<?php

namespace Tests\Feature\Memory;

use App\Models\Message;
use App\Services\Agent\Plugins\ArchivePlugin;
use App\Services\Agent\Plugins\DTO\PluginExecutionContext;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Memory\Concerns\UsesMemorySandbox;
use Tests\TestCase;

/** From a memory back to the conversation it came from. */
class ArchivePluginTest extends TestCase
{
    use UsesMemorySandbox;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpMemorySandbox();
        (require database_path('migrations/2026_12_26_100000_add_cycle_id_to_messages_and_memories.php'))->up();
        // Read by the command parsers
        Schema::create('options', function (Blueprint $t) {
            $t->id();
            $t->string('key');
            $t->text('value')->nullable();
            $t->timestamps();
        });
    }

    private function message(string $role, string $content, ?string $cycle = null, string $at = '2026-09-20 14:00', array $meta = [], ?int $preset = null): int
    {
        return DB::table('messages')->insertGetId([
            'preset_id' => $preset ?? $this->preset->id, 'role' => $role, 'content' => $content, 'cycle_id' => $cycle,
            'metadata' => json_encode($meta), 'created_at' => $at, 'updated_at' => $at,
        ]);
    }

    private function note(?string $cycle, string $at = '2026-09-20 14:00', ?int $preset = null): int
    {
        return DB::table('vector_memories')->insertGetId([
            'preset_id' => $preset ?? $this->preset->id, 'content' => 'time is a spiral', 'cycle_id' => $cycle, 'created_at' => $at, 'updated_at' => $at,
        ]);
    }

    private function episode(string $details, ?string $cycle): int
    {
        return DB::table('agent_journal')->insertGetId([
            'preset_id' => $this->preset->id, 'recorded_at' => '2026-09-20 14:00', 'type' => 'reflection', 'summary' => 's',
            'details' => $details, 'cycle_id' => $cycle, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function archive(string $content, string $method = 'execute'): string
    {
        return app(ArchivePlugin::class)->{$method}($content, new PluginExecutionContext($this->preset, [], true));
    }

    public function test_a_note_leads_to_the_words_it_was_made_from(): void
    {
        $this->message('user', 'too far away');
        $this->message('user', 'time feels like a spiral to me');
        $answer = $this->message('assistant', 'a spiral, not a circle', 'C1');
        $this->message('user', 'exactly');
        $id = $this->note('C1');

        $out = $this->archive("note:{$id} | 1");

        $this->assertStringContainsString("Where the note #{$id} came from", $out);
        $this->assertStringContainsString('USER: time feels like a spiral to me', $out);
        $this->assertStringContainsString(">>> #{$answer} [2026-09-20 14:00] ME: a spiral, not a circle", $out);
        $this->assertStringContainsString('exactly', $out);
        $this->assertStringNotContainsString('too far away', $out);
        $this->assertStringNotContainsString('APPROXIMATE', $out);
    }

    public function test_tool_calls_are_readable_and_nudges_and_speech_copies_are_skipped(): void
    {
        $raw = json_encode([['id' => 'c', 'type' => 'function', 'function' => ['name' => 'vectormemory', 'arguments' => json_encode(['method' => 'store', 'content' => 'spiral'])]]]);
        $this->message('user', 'the question');
        $this->message('user', '[Continue your thinking cycle]', null, meta: ['kind' => Message::KIND_CONTINUE]);
        $this->message('command', '{"tool_calls":[]}', 'C1', meta: ['tool_calls_raw' => $raw]);
        $this->message('system', 'speech copy', 'C1', meta: ['kind' => Message::KIND_SPEECH]);
        $this->message('result', 'Stored.', 'C1');

        $out = $this->archive('note:' . $this->note('C1') . ' | 1');

        $this->assertStringContainsString('the question', $out, 'the nudge does not take the place of a real message');
        $this->assertStringContainsString('[vectormemory store] spiral', $out);
        $this->assertStringContainsString('RESULT: Stored.', $out);
        $this->assertStringNotContainsString('speech copy', $out);
        $this->assertStringNotContainsString('Continue your thinking', $out);
    }

    public function test_reading_on_in_one_direction(): void
    {
        $ids = array_map(fn ($i) => $this->message('user', "line-{$i}."), range(1, 30));

        $before = $this->archive("message:{$ids[14]} | 3", 'before');
        foreach ([11 => false, 12 => true, 14 => true, 15 => true, 16 => false] as $n => $shown) {
            $this->assertSame($shown, str_contains($before, "line-{$n}."), "before: line {$n}");
        }
        $this->assertStringContainsString("Earlier: before message:{$ids[11]}. Later: after message:{$ids[14]}.", $before);

        $after = $this->archive("message:{$ids[14]} | 999", 'after');
        $this->assertStringContainsString('line-30.', $after);
        $this->assertStringNotContainsString('line-14.', $after);
    }

    public function test_an_unlinked_record_is_placed_by_time_and_says_so(): void
    {
        $this->message('user', 'long before', at: '2026-09-18 10:00');
        $this->message('user', 'around then', at: '2026-09-20 13:55');
        $this->message('user', 'soon after', at: '2026-09-20 14:05');

        $out = $this->archive('note:' . $this->note(null));

        $this->assertStringStartsWith('APPROXIMATE, by time only — not proof', $out);
        $this->assertMatchesRegularExpression('/>>> #\d+ \[2026-09-20 13:55\] USER: around then/', $out);
    }

    public function test_an_unlinked_record_is_found_by_its_own_words(): void
    {
        $call = fn (string $text) => ['tool_calls_raw' => json_encode(['tool_calls' => [['id' => 'c', 'type' => 'function',
            'function' => ['name' => 'knowledge', 'arguments' => json_encode(['method' => 'remember', 'content' => $text])]]]])];
        $wrote = $this->message('command', '{}', at: '2026-09-20 13:58', meta: $call('Время для Eugeny это спираль'));
        $this->message('command', '{}', at: '2026-09-20 14:00', meta: $call('что-то совсем другое, ближе по времени'));
        $id = DB::table('vector_memories')->insertGetId([
            'preset_id' => $this->preset->id, 'content' => "Время для  Eugeny\nэто спираль", 'created_at' => '2026-09-20 14:00', 'updated_at' => now(),
        ]);

        $out = $this->archive("note:{$id}");

        $this->assertStringContainsString('found by its text', $out);
        $this->assertStringContainsString(">>> #{$wrote} ", $out);
        $this->assertStringNotContainsString('APPROXIMATE', $out);
    }

    public function test_a_neighbouring_conversation_is_not_offered_in_place_of_a_lost_one(): void
    {
        $near = $this->message('user', 'an unrelated evening talk', at: '2026-09-20 19:00');

        $out = $this->archive('note:' . $this->note(null, '2026-09-20 14:00'));

        $this->assertStringNotContainsString('unrelated evening talk', $out);
        $this->assertStringContainsString('nothing said within an hour of 2026-09-20 14:00 is stored', $out);
        $this->assertStringContainsString("after it — 2026-09-20 19:00 (message:{$near})", $out);
    }

    public function test_the_chat_can_be_opened_at_a_moment(): void
    {
        $this->message('user', 'morning', at: '2026-12-09 08:00');
        $this->message('user', 'the apartment plan', at: '2026-12-09 14:25');

        $this->assertMatchesRegularExpression('/>>> #\d+ \[2026-12-09 14:25\] USER: the apartment plan/', $this->archive('time:2026-12-09 14:30'));
        $this->assertMatchesRegularExpression('/>>> #\d+ \[2026-12-09 08:00\] USER: morning/', $this->archive('time:2026-12-09'));

        $none = $this->archive('time:2026-12-08');
        $this->assertStringStartsWith('Nothing said on 2026-12-08 is stored.', $none);
        $this->assertStringNotContainsString('morning', $none);
        $this->assertStringStartsWith('Error:', $this->archive('time:last week'));
        $this->assertStringStartsWith('Error:', $this->archive('time:2026-13-45'));
    }

    public function test_words_are_not_shortened_when_there_is_room(): void
    {
        $speech = implode("\n", array_map(fn ($i) => "Предложение номер {$i} целиком.", range(1, 100)));
        $id     = $this->message('command', '{}', meta: ['tool_calls_raw' => json_encode(['content' => 'сначала подумала',
            'tool_calls' => [['id' => 'c', 'type' => 'function', 'function' => ['name' => 'speak', 'arguments' => json_encode(['content' => $speech])]]]])]);

        $out = $this->archive("message:{$id} | 1");

        $this->assertStringContainsString("сначала подумала\n[speak] " . $speech, $out);
        $this->assertStringNotContainsString('[cut]', $out);
    }

    public function test_it_says_who_spoke(): void
    {
        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->string('name');
        });
        DB::table('users')->insert(['id' => 4, 'name' => 'Eugeny']);
        $id = $this->message('user', 'hello');
        DB::table('messages')->where('id', $id)->update(['from_user_id' => 4]);

        $this->assertStringContainsString('USER (Eugeny): hello', $this->archive("message:{$id}"));
    }

    public function test_ways_of_not_finding_are_told_apart(): void
    {
        $this->message('user', 'recent chat', at: '2026-12-24 10:00');
        $this->message('assistant', 'private words of another agent', 'C9', preset: 999);

        $this->assertStringContainsString('There is no note #777 in your memory', $this->archive('note:777'));
        $this->assertStringContainsString('no longer stored', $this->archive('note:' . $this->note('GONE')));
        $this->assertStringContainsString('cleared or deleted', $this->archive('note:' . $this->note(null)));
        $this->assertStringStartsWith('Error:', $this->archive('something'));
        $this->assertStringStartsWith('Error:', $this->archive('goal:5'));

        $foreign = $this->archive('note:' . $this->note('C9'));
        $this->assertStringContainsString('another agent', $foreign);
        $this->assertStringNotContainsString('private words', $foreign);
    }

    public function test_records_and_messages_of_others_are_not_reachable(): void
    {
        $theirs = $this->message('user', 'secret', preset: 999);

        $this->assertStringContainsString('There is no message', $this->archive("message:{$theirs}"));
        $this->assertStringContainsString('There is no note', $this->archive('note:' . $this->note('C1', preset: 999)));
        $this->assertFalse(app(ArchivePlugin::class)->allowsCrossPresetExecution());
    }

    public function test_the_recap_of_a_fold_leads_to_what_was_folded(): void
    {
        $from = $this->message('user', 'folded beginning');
        $to   = $this->message('assistant', 'folded end');
        $this->message('user', "[Recovered context]\nWe spoke | about  the spiral at length.", 'C5', '2026-09-21 10:00', [
            'source' => Message::SOURCE_COMPACTION, 'kind' => Message::KIND_RECAP, 'compaction' => ['from_id' => $from, 'to_id' => $to],
        ]);
        $this->message('assistant', 'a new day', 'C5', '2026-09-21 10:01');

        $recap = $this->archive('episode:' . $this->episode('We spoke — about the spiral at length.', 'C5'));
        $this->assertStringContainsString("messages #{$from}–#{$to}", $recap);
        $this->assertStringContainsString(">>> #{$to}", $recap);

        $own = $this->archive('episode:' . $this->episode('I decided something else.', 'C5'));
        $this->assertStringNotContainsString('recap of a longer stretch', $own);
        $this->assertStringContainsString('a new day', $own);
        $this->assertStringContainsString('FOLD — my context was cleared here', $own);
    }

    public function test_long_messages_are_cut_so_that_the_answer_stays_bounded(): void
    {
        foreach (range(1, 41) as $i) {
            $ids[] = $this->message('user', str_repeat("слово{$i} ", 3000));
        }

        $this->assertLessThan(20000, mb_strlen($this->archive("message:{$ids[20]} | 20")));
    }

    /** MySQL sorts rows with their text: a few large messages, and it is error 1038. */
    public function test_the_database_is_never_asked_to_sort_texts(): void
    {
        foreach (range(1, 60) as $i) {
            $id = $this->message($i % 2 ? 'user' : 'assistant', "m{$i}", "C{$i}", sprintf("2026-09-20 14:%02d", $i - 1));
        }

        $sorted = [];
        DB::listen(function ($query) use (&$sorted) {
            if (str_contains($query->sql, 'from "messages"') && str_contains($query->sql, 'order by')) {
                $sorted[] = $query->sql;
            }
        });

        foreach (["message:{$id}", 'time:2026-09-20 14:30', 'time:2026-09-20', 'note:' . $this->note('C20'), 'note:' . $this->note(null, '2026-09-20 14:20')] as $target) {
            $this->assertStringContainsString('>>>', $this->archive($target), $target);
        }

        $this->assertNotEmpty($sorted);
        foreach ($sorted as $sql) {
            $this->assertDoesNotMatchRegularExpression('/select (\\*|.*"(content|metadata)")/', $sql);
        }
    }

    public function test_disabled(): void
    {
        $this->assertStringStartsWith('Error:', app(ArchivePlugin::class)->execute('note:1', new PluginExecutionContext($this->preset, [], false)));
    }
}
