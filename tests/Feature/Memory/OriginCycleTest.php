<?php

namespace Tests\Feature\Memory;

use App\Contracts\Agent\Status\AgentStatusServiceInterface;
use App\Models\JournalEntry;
use App\Models\Message;
use App\Models\PersonMemory;
use App\Models\VectorMemory;
use Tests\Feature\Memory\Concerns\UsesMemorySandbox;
use Tests\TestCase;

/** A memory knows which thinking cycle it came from. */
class OriginCycleTest extends TestCase
{
    use UsesMemorySandbox;

    private AgentStatusServiceInterface $status;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpMemorySandbox();
        (require database_path('migrations/2026_12_26_100000_add_cycle_id_to_messages_and_memories.php'))->up();
        $this->status = app(AgentStatusServiceInterface::class);
    }

    /** @return array<string, ?string> */
    private function everything(): array
    {
        $own = ['preset_id' => $this->preset->id];

        return [
            'message' => Message::create($own + ['role' => 'assistant', 'content' => 'a'])->fresh()->cycle_id,
            'note'    => VectorMemory::create($own + ['content' => 'a', 'tfidf_vector' => [], 'keywords' => []])->fresh()->cycle_id,
            'episode' => JournalEntry::create($own + ['recorded_at' => now(), 'type' => 'decision', 'summary' => 'a'])->fresh()->cycle_id,
            'person'  => PersonMemory::create($own + ['person_name' => 'a', 'content' => 'a'])->fresh()->cycle_id,
        ];
    }

    public function test_records_of_one_cycle_share_its_id(): void
    {
        $this->status->beginCycle($this->preset->id);
        $id    = $this->status->currentCycle()['cycle_id'];
        $first = $this->everything();
        $this->status->endCycle('waiting');

        $this->assertSame(26, strlen($id));
        $this->assertSame([$id], array_values(array_unique($first)));

        $this->status->beginCycle($this->preset->id);
        $this->assertNotSame($id, $this->everything()['note']);
        $this->status->endCycle('waiting');
    }

    public function test_outside_a_cycle_the_origin_is_unknown(): void
    {
        $this->assertSame([null], array_values(array_unique($this->everything())));

        $this->status->beginCycle($this->preset->id);
        $this->status->endCycle('waiting');
        $this->assertSame([null], array_values(array_unique($this->everything())), 'a finished cycle leaves nothing behind');
    }

    public function test_a_given_origin_is_kept_and_later_edits_do_not_change_it(): void
    {
        $note = VectorMemory::create(['preset_id' => $this->preset->id, 'content' => 'a', 'tfidf_vector' => [], 'keywords' => []]);

        $this->status->beginCycle($this->preset->id);
        $note->update(['access_count' => 5]);
        $this->assertNull($note->fresh()->cycle_id);

        $given = new VectorMemory(['preset_id' => $this->preset->id, 'content' => 'b', 'tfidf_vector' => [], 'keywords' => []]);
        $given->cycle_id = '01OLD';
        $given->save();
        $this->assertSame('01OLD', $given->fresh()->cycle_id);
        $this->status->endCycle('waiting');
    }
}
