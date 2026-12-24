<?php

namespace App\Services\Agent\Archive;

use App\Contracts\Agent\ToolCallParserInterface;
use App\Models\AiPreset;
use App\Models\JournalEntry;
use App\Models\Message;
use App\Models\PersonMemory;
use App\Models\User;
use App\Models\VectorMemory;
use App\Services\Agent\Capabilities\Vision\ImageTrace;
use App\Services\Agent\Capabilities\Vision\VisionImageStore;
use App\Services\Agent\Compaction\FoldTranscript;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * From a memory back to the conversation it came from.
 *
 * A note, an episode or a fact is the agent's retelling; the messages are what
 * was actually said. The link is the thinking cycle both were made in
 * (cycle_id, see RemembersCycle). For a record without one — older than the link,
 * or made outside a cycle — the archive looks for the message that wrote it, by
 * its own text. Only if there is none is it placed by time, and the answer says so.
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

    /**
     * By time: how far a message may be and still be "around then". Short on
     * purpose: a neighbouring conversation offered in place of a lost one reads
     * like proof, and is worse than "not stored".
     */
    private const NEAR_MINUTES = 60;

    /** How much of a record's text must be found in a message to call it the source. */
    private const PROOF_CHARS = 80;
    private const PROOF_MIN   = 15;

    /** The whole answer, shared by the messages in it: fewer messages, fuller words. */
    private const PAGE_CHARS = 12000;

    /** Rows looked through for one side; most skipped rows are "Continue" nudges. */
    private const SCAN = 300;

    /** Messages loaded with their text at a time. */
    private const LOAD = 20;

    /** A cycle has a few messages; a broken link must not bring in thousands. */
    private const PLACE = 40;

    private ?ToolCallParserInterface $toolCallParser = null;

    /** @var array<int, string> */
    private array $userNames = [];

    public function __construct(
        protected Message $messageModel,
        protected Container $container,
    ) {
    }

    /**
     * @param string $target "note:12", "episode:3", "person:7", "message:4500", "time:2026-12-09 14:30"
     * @param int    $before how many messages before the place, $after — after it
     */
    public function read(AiPreset $preset, string $target, int $before, int $after): string
    {
        if (preg_match('/^\s*time\s*:\s*(.+)$/i', $target, $m)) {
            return $this->atTime($preset, trim($m[1]), $before, $after);
        }

        if (!preg_match('/^\s*([a-z]+)\s*[:#\s]\s*#?(\d+)\s*$/i', $target, $m)
            || !isset(self::TARGETS[strtolower($m[1])])) {
            return 'Error: say what to look behind: note:ID, episode:ID, person:ID (a fact about someone), message:ID '
                . 'or time:YYYY-MM-DD HH:MM.';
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

        $cycle = $this->load($this->messages($preset)->where('cycle_id', $record->cycle_id)->orderBy('id')->pluck('id'));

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

    /** A record without a link: first by its own words, only then by its time. */
    private function byTime(AiPreset $preset, Model $record, string $name, int $before, int $after): string
    {
        $moment = $this->moment($record);
        $source = $moment === null ? null : $this->messageThatWrote($preset, $record, $moment);

        if ($source !== null) {
            return $this->render($preset, $source, $source, $before, $after, "Where the {$name} came from (found by its text)");
        }

        [$earlier, $later] = $moment === null ? [null, null] : $this->neighbours($preset, $moment);
        $nearest = $this->closeTo($moment, $earlier) ?? $this->closeTo($moment, $later);

        if ($nearest === null) {
            return "The {$name} has no link to a conversation, and nothing said within an hour of {$this->when($record)} is stored. "
                . 'Either the chat of that time was cleared or deleted, or the record did not come from a conversation.'
                . $this->nearestDates($earlier, $later);
        }

        return $this->render(
            $preset,
            $nearest->id,
            $nearest->id,
            $before,
            $after,
            "APPROXIMATE, by time only — not proof of where it came from. The {$name} is dated {$this->when($record)}, has no link "
                . 'to a conversation, and no message was found that wrote it. This is what was being said around then'
        );
    }

    /** [archive]time:2026-12-09 14:30[/archive] */
    private function atTime(AiPreset $preset, string $when, int $before, int $after): string
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}(?:[ T]\d{1,2}:\d{2})?$/', $when)) {
            return 'Error: give the time as YYYY-MM-DD HH:MM, or a day as YYYY-MM-DD.';
        }

        try {
            $moment = Carbon::parse($when);
        } catch (\Throwable) {
            return "Error: {$when} is not a date.";
        }

        $wholeDay = strlen($when) === 10;
        [$earlier, $later] = $this->neighbours($preset, $moment);

        // A day starts with its first message; a time is where the talk was then
        $place = $wholeDay
            ? ($later !== null && $later->created_at->isSameDay($moment) ? $later : null)
            : ($this->closeTo($moment, $earlier) ?? $this->closeTo($moment, $later));

        if ($place === null) {
            return ($wholeDay ? "Nothing said on {$when} is stored." : "Nothing said within an hour of {$when} is stored.")
                . $this->nearestDates($earlier, $later);
        }

        return $this->render($preset, $place->id, $place->id, $before, $after, $wholeDay ? "First messages of {$when}" : "Around {$when}");
    }

    /** @return array{0: ?Message, 1: ?Message} the last message up to the moment, the first after it */
    private function neighbours(AiPreset $preset, CarbonInterface $moment): array
    {
        $last = $this->messages($preset)->where('created_at', '<=', $moment)->max('created_at');
        $next = $this->messages($preset)->where('created_at', '>', $moment)->min('created_at');

        $lastId = $last === null ? null : $this->messages($preset)->where('created_at', $last)->max('id');
        $nextId = $next === null ? null : $this->messages($preset)->where('created_at', $next)->min('id');

        return [
            $lastId === null ? null : $this->load([$lastId])->first(),
            $nextId === null ? null : $this->load([$nextId])->first(),
        ];
    }

    private function closeTo(?CarbonInterface $moment, ?Message $message): ?Message
    {
        return $moment !== null && $message?->created_at !== null
            && abs($moment->diffInMinutes($message->created_at)) <= self::NEAR_MINUTES ? $message : null;
    }

    private function nearestDates(?Message $earlier, ?Message $later): string
    {
        $dates = array_filter([
            $earlier === null ? '' : "before it — {$earlier->created_at->format('Y-m-d H:i')} (message:{$earlier->id})",
            $later === null ? '' : "after it — {$later->created_at->format('Y-m-d H:i')} (message:{$later->id})",
        ]);

        return $dates === [] ? '' : ' Nearest stored messages: ' . implode(', ', $dates) . '.';
    }

    /**
     * The agent's message whose command wrote this record: the record's own words
     * are in it. That is evidence, unlike closeness in time.
     */
    private function messageThatWrote(AiPreset $preset, Model $record, CarbonInterface $moment): ?int
    {
        $words = $this->squash((string) ($record instanceof JournalEntry ? $record->summary : $record->content));
        if (mb_strlen($words) < self::PROOF_MIN) {
            return null; // too short to prove anything
        }
        $words = mb_substr($words, 0, self::PROOF_CHARS);

        $candidates = $this->messages($preset)
            ->whereIn('role', ['assistant', 'thinking', 'command'])
            ->whereBetween('created_at', [
                $moment->copy()->subMinutes(self::NEAR_MINUTES),
                $moment->copy()->addMinutes(self::NEAR_MINUTES),
            ])
            ->orderBy('id')
            ->limit(self::SCAN)
            ->pluck('id');

        foreach ($candidates->chunk(self::LOAD) as $ids) {
            foreach ($this->load($ids) as $message) {
                if (str_contains($this->squash($this->text($message)), $words)) {
                    return $message->id;
                }
            }
        }

        return null;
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
            ? $this->load([$from])->all()
            : $this->load($this->messages($preset)->whereBetween('id', [$from, $to])->orderBy('id')->limit(self::PLACE)->pluck('id'))->all();

        $earlier = $this->collect($this->messages($preset)->where('id', '<', $from)->orderByDesc('id'), $before);
        $later   = $this->collect($this->messages($preset)->where('id', '>', $to)->orderBy('id'), $after);
        $rows    = [...array_reverse($earlier), ...$place, ...$later];

        $texts = [];
        $cap   = max(300, intdiv(self::PAGE_CHARS, max(1, count($rows))));
        $cut   = false;
        foreach ($rows as $row) {
            $text = $this->text($row);
            if ($text === '') {
                continue;
            }
            $cut     = $cut || mb_strlen($text) > $cap;
            $mark    = $row->id >= $from && $row->id <= $to ? '>>> ' : '';
            $texts[] = "{$mark}#{$row->id} [" . ($row->created_at?->format('Y-m-d H:i') ?? '?') . '] ' . FoldTranscript::headTail($text, $cap);
        }

        if ($texts === []) {
            return $title . ': nothing readable is left there.';
        }

        $first = $rows[0]->created_at?->format('Y-m-d H:i') ?? '?';
        $last  = $rows[count($rows) - 1]->created_at?->format('Y-m-d H:i') ?? '?';

        return $title . ". Messages of {$first} – {$last}, the place is marked >>>:\n\n" . implode("\n\n", $texts)
            . ($cut ? "\n\nLong messages are cut at \"… [cut] …\"; ask for fewer messages (\" | 1\") to read more of each." : '')
            . "\n\nEarlier: before message:{$rows[0]->id}. Later: after message:{$rows[count($rows) - 1]->id}.";
    }

    /** @return Message[] the first $count readable rows of the query */
    private function collect(Builder $query, int $count): array
    {
        if ($count <= 0) {
            return [];
        }

        $found = [];
        foreach ($query->limit(self::SCAN)->pluck('id')->chunk(self::LOAD) as $ids) {
            foreach ($this->load($ids) as $row) {
                if ($this->text($row) === '') {
                    continue;
                }
                $found[] = $row;
                if (count($found) === $count) {
                    return $found;
                }
            }
        }

        return $found;
    }

    /** One message in the words it was said in; '' for rows that say nothing of their own. */
    private function text(Message $row): string
    {
        $kind = $row->metadata['kind'] ?? null;

        // Our own nudges, and the copy of what the agent said, which is in its own row
        if (($row->role === 'user' && $kind === Message::KIND_CONTINUE)
            || ($row->role === 'system' && $kind === Message::KIND_SPEECH)) {
            return '';
        }

        if (in_array($row->role, ['result', 'system'], true)) {
            $result = FoldTranscript::cleanResult((string) $row->content);

            return $result === '' ? '' : 'RESULT: ' . $result;
        }

        $refs = VisionImageStore::refsFromMetadata($row->metadata);

        if ($row->role === 'user') {
            $words = trim(ImageTrace::withTraces((string) $row->content, $refs));
            $who   = $row->isRecap()
                // What was not in view any more is part of understanding what was said next
                ? 'FOLD — my context was cleared here; of everything above I went on with this recap only'
                : 'USER' . (($name = $this->userName($row->from_user_id)) !== null ? " ({$name})" : '');

            return $words === '' ? '' : "{$who}: {$words}";
        }

        $prefix = $row->role === 'thinking' ? 'MY THINKING: ' : 'ME: ';
        $raw    = $row->metadata['tool_calls_raw'] ?? null;
        $calls  = is_string($raw) && $raw !== '' ? $this->calls($raw) : '';
        $words  = $calls !== '' ? $calls : trim(ImageTrace::withTraces((string) $row->content, $refs));

        return $words === '' ? '' : $prefix . $words;
    }

    /** Provider JSON as what it was: the words next to the calls, and each call in full. */
    private function calls(string $raw): string
    {
        // Resolved here, not in the constructor: parsers may need the plugin
        // registry, and the registry is what builds the archive plugin.
        $this->toolCallParser ??= $this->container->make(ToolCallParserInterface::class);

        try {
            $commands = $this->toolCallParser->parse($raw);
        } catch (\Throwable) {
            return '';
        }

        $lines = [];
        $aside = json_decode($raw, true)['content'] ?? null;
        if (is_string($aside) && trim($aside) !== '') {
            $lines[] = trim($aside);
        }

        foreach ($commands as $command) {
            $name    = in_array($command->method, ['', 'execute'], true) ? $command->plugin : "{$command->plugin} {$command->method}";
            $lines[] = "[{$name}] " . trim($command->content);
        }

        return implode("\n", $lines);
    }

    private function userName(?int $id): ?string
    {
        if ($id === null) {
            return null;
        }

        $this->userNames[$id] ??= (string) User::query()->whereKey($id)->value('name');

        return $this->userNames[$id] ?: null;
    }

    // ── Small things ─────────────────────────────────────────────────────────

    /** For choosing messages: ids and dates only, see load(). */
    private function messages(AiPreset $preset): Builder
    {
        return $this->messageModel->newQuery()->where('preset_id', $preset->getId());
    }

    /**
     * The messages themselves, in the order of the ids given.
     *
     * Always by id and never sorted by the database: MySQL sorts rows together with
     * their text, and a few large messages overflow its sort buffer (error 1038).
     *
     * @param  iterable<int> $ids
     * @return Collection<int, Message>
     */
    private function load(iterable $ids): Collection
    {
        $ids  = collect($ids)->map(fn ($id) => (int) $id)->values();
        $rows = $this->messageModel->newQuery()
            ->whereIn('id', $ids)
            ->get(['id', 'preset_id', 'from_user_id', 'role', 'content', 'metadata', 'cycle_id', 'created_at'])
            ->keyBy('id');

        return $ids->map(fn (int $id) => $rows->get($id))->filter()->values();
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
