<?php

namespace Tests\Unit\Services\Agent\ContextWindow;

use App\Models\Message;
use App\Services\Agent\ContextWindow\ContextWindowSelector;
use App\Services\Agent\ContextWindow\EpisodeSegmenter;
use PHPUnit\Framework\TestCase;

/**
 * Ambient rows (home events) in the context window: they sit inside episodes
 * without splitting them, and they survive the empty-cycle filter.
 */
class AmbientEpisodeTest extends TestCase
{
    private int $id = 0;

    public function test_ambient_row_does_not_open_an_episode(): void
    {
        $rows = [
            $this->user('what is the weather?'),        // hard head
            $this->agent('let me check'),
            $this->user('[Home] door opened', Message::KIND_AMBIENT),
            $this->agent('noted'),
            $this->user('Continue', Message::KIND_CONTINUE),
            $this->agent('it is sunny'),
        ];

        $episodes = $this->segment($rows)->episodes;

        $this->assertCount(1, $episodes);
        $this->assertTrue($episodes[0]->isPinnable());
        $this->assertSame('what is the weather?', $episodes[0]->head->content);
        $this->assertCount(3, $episodes[0]->cycles);
    }

    public function test_ambient_after_speech_is_a_soft_head_not_a_hard_one(): void
    {
        $rows = [
            $this->user('hi'),
            $this->agent('hello', spoke: true),
            $this->user('[Home] motion in the hall', Message::KIND_AMBIENT),
            $this->agent('...'),
        ];

        $episodes = $this->segment($rows)->episodes;

        $this->assertCount(2, $episodes);
        $this->assertTrue($episodes[1]->isComplete());
        $this->assertFalse($episodes[1]->isPinnable(), 'an event is not the task of an episode');
    }

    public function test_real_input_after_ambient_still_opens_an_episode(): void
    {
        $rows = [
            $this->user('[Home] door opened', Message::KIND_AMBIENT),
            $this->agent('noted'),
            $this->user('who came in?'),
            $this->agent('let me look'),
        ];

        $episodes = $this->segment($rows)->episodes;

        $this->assertCount(2, $episodes);
        $this->assertSame('who came in?', $episodes[1]->head->content);
    }

    public function test_empty_cycle_after_ambient_keeps_the_event(): void
    {
        $rows = [
            $this->user('[Home] door opened 14:03', Message::KIND_AMBIENT),
            $this->agent(''),                                   // agent said nothing
            $this->user('Continue', Message::KIND_CONTINUE),
            $this->agent(''),                                   // nothing again
            $this->user('Continue', Message::KIND_CONTINUE),    // newest, unanswered
        ];

        $kept = array_map(fn (Message $m) => $m->content, $this->dropEmptyCycles($rows));

        $this->assertSame(['[Home] door opened 14:03', 'Continue'], $kept);
    }

    // -------------------------------------------------------------------------

    private function segment(array $rows)
    {
        return (new EpisodeSegmenter())->segment(
            $rows,
            fn (Message $m) => $m->isEpisodeHead(),
            fn (Message $m) => $m->didSpeak(),
        );
    }

    /** dropEmptyCycles() needs none of the selector's collaborators. */
    private function dropEmptyCycles(array $rows): array
    {
        $selector = (new \ReflectionClass(ContextWindowSelector::class))->newInstanceWithoutConstructor();
        $method   = new \ReflectionMethod($selector, 'dropEmptyCycles');

        return $method->invoke($selector, $rows);
    }

    private function user(string $content, ?string $kind = null): Message
    {
        return $this->make('user', $content, $kind === null ? [] : ['kind' => $kind]);
    }

    private function agent(string $content, bool $spoke = false): Message
    {
        return $this->make('assistant', $content, $spoke ? ['content_duplicated_in_system' => true] : []);
    }

    private function make(string $role, string $content, array $metadata): Message
    {
        $m = new Message();
        $m->forceFill(['id' => ++$this->id, 'role' => $role, 'content' => $content, 'metadata' => $metadata]);

        return $m;
    }
}
