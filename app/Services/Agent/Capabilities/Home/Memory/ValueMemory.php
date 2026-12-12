<?php

namespace App\Services\Agent\Capabilities\Home\Memory;

use App\Services\Agent\Capabilities\Home\DTO\EntityState;
use Illuminate\Contracts\Cache\Repository as Cache;
use Psr\Clock\ClockInterface;

/**
 * Our own memory of a value: since when it has been the same.
 *
 * Exists because the hub's last_changed lies in one important case: it resets
 * when an entity comes back from unavailable, giving a dead value a fresh
 * timestamp. Updated only when the value really changes; unavailable/unknown
 * never overwrite it. First sight seeds it from last_changed (source 'ha').
 * Best effort: a cache failure degrades to the hub's word.
 */
class ValueMemory
{
    private const TTL = 14 * 86400;

    public function __construct(
        protected Cache $cache,
        protected ClockInterface $clock,
    ) {
    }

    /**
     * @param string $scope distinguishes hubs (e.g. a hash of the URL)
     * @return array{hours: float, source: string}
     */
    public function heldSince(string $scope, EntityState $state): array
    {
        $now = $this->clock->now()->getTimestamp();
        $key = 'home_val_' . md5($scope . '|' . $state->entityId);

        try {
            $mem = $this->cache->get($key);
        } catch (\Throwable) {
            $mem = null;
        }

        if (!$state->isUnknown() && (!is_array($mem) || ($mem['v'] ?? null) !== $state->state)) {
            $mem = is_array($mem)
                // Seen before with another value: it changed, and we know when.
                ? ['v' => $state->state, 'since' => $now, 'src' => 'observed']
                : ['v' => $state->state, 'since' => $state->lastChanged?->getTimestamp() ?? $now, 'src' => 'ha'];

            try {
                $this->cache->put($key, $mem, self::TTL);
            } catch (\Throwable) {
                // Memory is best effort.
            }
        }

        if (!is_array($mem)) {
            return ['hours' => 0.0, 'source' => 'ha'];
        }

        return ['hours' => max(0, $now - (int) $mem['since']) / 3600, 'source' => (string) $mem['src']];
    }
}
