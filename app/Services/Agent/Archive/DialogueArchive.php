<?php

namespace App\Services\Agent\Archive;

use App\Contracts\Agent\CommandParserInterface;
use App\Contracts\Agent\ToolCallParserInterface;
use App\Models\AiPreset;
use App\Models\JournalEntry;
use App\Models\Message;
use App\Models\PersonMemory;
use App\Models\VectorMemory;
use App\Services\Agent\Compaction\FoldTranscript;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * From a memory back to the conversation it came from.
 *
 * A note, an episode or a fact is the agent's retelling; the messages are what
 * was actually said. The link is the thinking cycle both were made in
 * (cycle_id, see RemembersCycle). A record without one — older than the link, or
 * made outside a cycle — is placed by its time, and the answer says so.
 *
 * Every way of not finding is told apart: the record does not exist, its
 * conversation is gone, it belongs to another agent. "Nothing found" for all
 * three would be a lie of the kind docs/memory/honesty.md collects.
 */
class DialogueArchive
{
    public const DEFAULT_RADIUS = 5;
    public const MAX_RADIUS     = 20;

    /** target word => model; the names agents see in knowledge and in the tools themselves */
    private const TARGETS = [
        'note' => VectorMemory::class, 'vectormemory' => VectorMemory::class,
        'episode' => JournalEntry::class, 'journal' => JournalEntry::class,
        'person' => PersonMemory::class, 'fact' => PersonMemory::class,
        'message' => Message::class,
    ];

    /** By time: with no message this close, the conversation of that time is gone. */
    private const NEAR_HOURS = 24;

    /** The whole answer, shared by the messages in it. */
    private const PAGE_CHARS  = 12000;
    private const MESSAGE_MAX = 2000;

    /** Rows looked through for one side; most skipped rows are "Continue" nudges. */
    private const SCAN = 300;

    private ?CommandParserInterface $commandParser = null;
    private ?ToolCallParserInterface $toolCallParser = null;

    public function __construct(
        protected Message $messageModel,
        protected Container $container,
    ) {
    }

    /**
     * @param string $target "note:12", "episode:3", "person:7", "message:4500"
     * @param int    $before how many messages before the place, $after — after it
     */
    public function read(AiPreset $preset, string $target, int $before, int $after): string
    {
        if (!preg_match('/^\s*([a-z]+)\s*[:#\s]\s*#?(\d+)\s*$/i', $target, $m)
            || !isset(self::TARGETS[strtolower($m[1])])) {
            return 'Error: say what to look behind: note:ID, episode:ID, person:ID (a fact about someone) or message:ID.';
        }

        [$word, $id] = [strtolower($m[1]), (int) $m[2]];

        /** @var Model|null $record */
        $record = self::TARGETS[$word]::query()->where('preset_id', $preset->getId())->find($id);

        if ($record === null) {
            return "There is no {$word} #{$id} in your " . ($word === 'message' ? 'history (deleted, or not yours).' : 'memory.');
        }

        if ($record instanceof Message) {
            return $this->render($preset, $record->id, $record->id, $before, $after, "Around message #{$id}");
        }

        return $this->origin($preset, $record, "{$word} #{$id}", $before, $after);
    }

    // ── Finding the place ────────────────────────────────────────────────────

    private function origin(AiPreset $preset, Model $record, string $name, int $before, int $after): string
    {
        if ($record->cycle_id === null) {
            return $this->byTime($preset, $record, $name, $before, $after);
        }

        $cycle = $this->messages($preset)->where('cycle_id', $record->cycle_id)->orderBy('id')->get(['id', 'content', 'metadata']);

        if ($cycle->isEmpty()) {
            $elsewhere = $this->messageModel->newQuery()->where('cycle_id', $record->cycle_id)->exists();

            return $elsewhere
                ? "The {$name} was written by another agent working with your memory. Its conversations are its own."
                : "The {$name} was made on {$this->when($record)}, but that conversation is no longer stored: it was cleared or deleted. "
                    . 'The record itself is all that is left of it.';
        }

        // An episode written by a fold retells the messages folded, not the cycle it was written in
        $fold = $record instanceof JournalEntry ? $this->foldBehind($record, $cycle) : null;
        if ($fold !== null) {
            return $this->render(
                $preset,
                $fold['to_id'],
                $fold['to_id'],
                $before,
                $after,
                "The {$name} is a recap of a longer stretch, messages #{$fold['from_id']}–#{$fold['to_id']}. This is its end"
            );
        }

        return $this->render($preset, $cycle->first()->id, $cycle->last()->id, $before, $after, "Where the {$name} came from");
    }

    private function byTime(AiPreset $preset, Model $record, string $name, int $before, int $after): string
    {
        $moment = $this->moment($record);
        $gone   = "The {$name} has no link to a conversation, and no messages from around {$this->when($record)} are stored: "
            . 'the chat of that time was cleared or deleted, or the record did not come from a conversation.';

        if ($moment === null) {
            return $gone;
        }

        $earlier = $this->messages($preset)->where('created_at', '<=', $moment)
            ->where('created_at', '>=', $moment->copy()->subHours(self::NEAR_HOURS))->max('id');
        $nearest = $earlier ?? $this->messages($preset)->where('created_at', '>', $moment)
            ->where('created_at', '<=', $moment->copy()->addHours(self::NEAR_HOURS))->min('id');

        if ($nearest === null) {
            return $gone;
        }

        return $this->render(
            $preset,
            (int) $nearest,
            (int) $nearest,
            $before,
            $after,
            "APPROXIMATE, by time only: the {$name} is dated {$this->when($record)} and has no link to a conversation. "
                . 'This is what was being said around then; it may not be where the record came from'
        );
    }

    /** @return array{from_id: int, to_id: int}|null */
    private function foldBehind(JournalEntry $entry, iterable $cycle): ?array
    {
        $text = $this->squash((string) $entry->details);

        foreach ($cycle as $message) {
            $range = $message->metadata['compaction'] ?? null;
            // The recap and its journal entry carry the same text; an episode the
            // agent wrote itself in that cycle does not.
            if (isset($range['from_id'], $range['to_id']) && $text !== ''
                && str_contains($this->squash((string) $message->content), mb_substr($text, 0, 120))) {
                return ['from_id' => (int) $range['from_id'], 'to_id' => (int) $range['to_id']];
            }
        }

        return null;
    }

    /** The journal replaces "|" in what it stores, and spacing may differ. */
    private function squash(string $text): string
    {
        return trim(preg_replace('/\s+/u', ' ', str_replace('|', '—', $text)) ?? $text);
    }

    // ── Rendering ────────────────────────────────────────────────────────────

    /** Messages $from..$to are the place itself (marked), with neighbours on both sides. */
    private function render(AiPreset $preset, int $from, int $to, int $before, int $after, string $title): string
    {
        $place = $from === $to && $before + $after > 0
            ? $this->messages($preset)->where('id', $from)->get()->all()
            : $this->messages($preset)->whereBetween('id', [$from, $to])->orderBy('id')->limit(self::SCAN)->get()->all();

        $earlier = $this->collect($this->messages($preset)->where('id', '<', $from)->orderByDesc('id'), $before);
        $later   = $this->collect($this->messages($preset)->where('id', '>', $to)->orderBy('id'), $after);
        $rows    = [...array_reverse($earlier), ...$place, ...$later];

        $texts = [];
        $cap   = max(300, min(self::MESSAGE_MAX, intdiv(self::PAGE_CHARS, max(1, count($rows)))));
        foreach ($rows as $row) {
            $text = $this->text($row);
            if ($text === '') {
                continue;
            }
            $mark    = $row->id >= $from && $row->id <= $to ? '>>> ' : '';
            $texts[] = "{$mark}#{$row->id} [" . ($row->created_at?->format('Y-m-d H:i') ?? '?') . '] ' . FoldTranscript::headTail($text, $cap);
        }

        if ($texts === []) {
            return $title . ': nothing readable is left there.';
        }

        return $title . " (the place is marked >>>):\n\n" . implode("\n\n", $texts)
            . "\n\nEarlier: before message:{$rows[0]->id}. Later: after message:{$rows[count($rows) - 1]->id}.";
    }

    /** @return Message[] the first $count readable rows of the query */
    private function collect(Builder $query, int $count): array
    {
        if ($count <= 0) {
            return [];
        }

        $found = [];
        foreach ($query->limit(self::SCAN)->cursor() as $row) {
            if ($this->text($row) === '') {
                continue;
            }
            $found[] = $row;
            if (count($found) === $count) {
                break;
            }
        }

        return $found;
    }

    /** One message as a fold shows it: calls readable, envelopes and "Continue" nudges gone. */
    private function text(Message $row): string
    {
        // What the agent said outward is already in its own row
        if ($row->role === 'system' && ($row->metadata['kind'] ?? null) === Message::KIND_SPEECH) {
            return '';
        }

        // Resolved here, not in the constructor: the parser needs the plugin registry,
        // and the registry is what builds the archive plugin.
        $this->commandParser  ??= $this->container->make(CommandParserInterface::class);
        $this->toolCallParser ??= $this->container->make(ToolCallParserInterface::class);

        return trim((new FoldTranscript([$row], $this->commandParser, $this->toolCallParser))->compressorText());
    }

    // ── Small things ─────────────────────────────────────────────────────────

    private function messages(AiPreset $preset): Builder
    {
        return $this->messageModel->newQuery()
            ->select(['id', 'preset_id', 'role', 'content', 'metadata', 'cycle_id', 'created_at'])
            ->where('preset_id', $preset->getId());
    }

    private function moment(Model $record): ?CarbonInterface
    {
        return $record instanceof JournalEntry ? $record->recorded_at : $record->created_at;
    }

    private function when(Model $record): string
    {
        return $this->moment($record)?->format('Y-m-d H:i') ?? 'an unknown date';
    }
}
