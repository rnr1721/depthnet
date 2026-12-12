<?php

namespace Tests\Unit\Models;

use App\Models\Message;
use PHPUnit\Framework\TestCase;

/**
 * Which rows open an episode and which may be dropped when left unanswered.
 * The two used to coincide (only "Continue" was neither); KIND_AMBIENT is the
 * first kind that does not open an episode yet must not be dropped.
 */
class MessageKindTest extends TestCase
{
    public function test_unmarked_user_row_is_input(): void
    {
        $m = $this->row('user', null);

        $this->assertSame(Message::KIND_INPUT, $m->getKind());
        $this->assertTrue($m->isEpisodeHead());
        $this->assertFalse($m->isContinuation());
    }

    public function test_continue_is_neither_head_nor_information(): void
    {
        $m = $this->row('user', Message::KIND_CONTINUE);

        $this->assertFalse($m->isEpisodeHead());
        $this->assertTrue($m->isContinuation());
    }

    public function test_ambient_is_not_a_head_and_not_a_continuation(): void
    {
        $m = $this->row('user', Message::KIND_AMBIENT);

        $this->assertFalse($m->isEpisodeHead());
        $this->assertFalse($m->isContinuation());
    }

    public function test_recap_and_input_are_heads(): void
    {
        $this->assertTrue($this->row('user', Message::KIND_RECAP)->isEpisodeHead());
        $this->assertTrue($this->row('user', Message::KIND_INPUT)->isEpisodeHead());
    }

    public function test_non_user_rows_are_never_heads_or_continuations(): void
    {
        foreach ([Message::KIND_INPUT, Message::KIND_CONTINUE, Message::KIND_AMBIENT] as $kind) {
            $m = $this->row('assistant', $kind);
            $this->assertFalse($m->isEpisodeHead(), $kind);
            $this->assertFalse($m->isContinuation(), $kind);
        }
    }

    private function row(string $role, ?string $kind): Message
    {
        $m = new Message();
        $m->forceFill([
            'role'     => $role,
            'content'  => 'x',
            'metadata' => $kind === null ? [] : ['kind' => $kind],
        ]);

        return $m;
    }
}
