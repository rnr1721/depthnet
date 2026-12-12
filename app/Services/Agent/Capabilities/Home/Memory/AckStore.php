<?php

namespace App\Services\Agent\Capabilities\Home\Memory;

use App\Services\Agent\Capabilities\Home\DTO\Ack;
use Illuminate\Contracts\Cache\Repository as Cache;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Acknowledgements per preset, in the cache. Expired ones are never returned.
 */
class AckStore
{
    public const MAX_DAYS = 14;

    public function __construct(
        protected Cache $cache,
        protected ClockInterface $clock,
        protected LoggerInterface $logger,
    ) {
    }

    /** @return array<string, Ack> live ones, keyed by alias */
    public function all(int $presetId): array
    {
        try {
            $raw = $this->cache->get($this->key($presetId));
        } catch (\Throwable) {
            return [];
        }

        $now = $this->clock->now()->getTimestamp();
        $out = [];
        foreach (is_array($raw) ? $raw : [] as $alias => $a) {
            if (is_array($a) && (int) ($a['until'] ?? 0) > $now) {
                $out[(string) $alias] = new Ack(
                    (string) $alias,
                    (new \DateTimeImmutable())->setTimestamp((int) $a['until']),
                    (string) ($a['note'] ?? ''),
                    isset($a['at']) ? (new \DateTimeImmutable())->setTimestamp((int) $a['at']) : null,
                );
            }
        }

        return $out;
    }

    public function put(int $presetId, string $alias, int $seconds, string $note = ''): Ack
    {
        $seconds = max(60, min(self::MAX_DAYS * 86400, $seconds));
        $now     = $this->clock->now()->getTimestamp();
        $acks    = $this->all($presetId);

        $acks[$alias] = new Ack(
            $alias,
            (new \DateTimeImmutable())->setTimestamp($now + $seconds),
            mb_substr(trim($note), 0, 200),
            (new \DateTimeImmutable())->setTimestamp($now),
        );
        $this->save($presetId, $acks);

        return $acks[$alias];
    }

    public function forget(int $presetId, string $alias): bool
    {
        $acks = $this->all($presetId);
        if (!isset($acks[$alias])) {
            return false;
        }
        unset($acks[$alias]);
        $this->save($presetId, $acks);

        return true;
    }

    /** Keep only these aliases: an ack whose problem is gone is dropped. */
    public function retain(int $presetId, array $aliases): void
    {
        $acks = $this->all($presetId);
        $kept = array_intersect_key($acks, array_flip($aliases));
        if (count($kept) !== count($acks)) {
            $this->save($presetId, $kept);
        }
    }

    /** @param array<string, Ack> $acks */
    protected function save(int $presetId, array $acks): void
    {
        try {
            if ($acks === []) {
                $this->cache->forget($this->key($presetId));
                return;
            }
            $raw = [];
            foreach ($acks as $alias => $a) {
                $raw[$alias] = ['until' => $a->until->getTimestamp(), 'note' => $a->note, 'at' => $a->at?->getTimestamp()];
            }
            $this->cache->put($this->key($presetId), $raw, self::MAX_DAYS * 86400 + 3600);
        } catch (\Throwable $e) {
            $this->logger->warning('Home: could not store acknowledgements — ' . $e->getMessage());
        }
    }

    protected function key(int $presetId): string
    {
        // Same key as the local plugin used, so acknowledgements survive the move.
        return 'home_acks_' . $presetId;
    }
}
