<?php

namespace App\Services\Agent\Capabilities\Home\Events;

use Illuminate\Contracts\Cache\Repository as Cache;

/**
 * The last events per preset, for [home events] — including the ones that
 * were not written into the conversation (quiet hours, "wake only" mode).
 * Plus a cursor: what the agent has already been shown.
 */
class EventLog
{
    public const KEEP = 200;
    private const TTL = 7 * 86400;

    public function __construct(
        protected Cache $cache,
    ) {
    }

    /** @param list<HomeEvent> $events */
    public function append(int $presetId, array $events): void
    {
        if ($events === []) {
            return;
        }
        $all = array_merge($this->raw($presetId), array_map(fn (HomeEvent $e) => $e->toArray(), $events));
        $this->cache->put($this->key($presetId), array_slice($all, -self::KEEP), self::TTL);
    }

    /** @return list<HomeEvent> oldest first */
    public function since(int $presetId, int $ts): array
    {
        return array_values(array_map(
            fn ($a) => HomeEvent::fromArray($a),
            array_filter($this->raw($presetId), fn ($a) => (int) ($a['at'] ?? 0) > $ts),
        ));
    }

    public function seenUntil(int $presetId): int
    {
        return (int) $this->cache->get($this->key($presetId) . '_seen', 0);
    }

    public function markSeen(int $presetId, int $ts): void
    {
        $this->cache->put($this->key($presetId) . '_seen', $ts, self::TTL);
    }

    private function raw(int $presetId): array
    {
        $raw = $this->cache->get($this->key($presetId));

        return is_array($raw) ? $raw : [];
    }

    private function key(int $presetId): string
    {
        return 'home_events_' . $presetId;
    }
}
