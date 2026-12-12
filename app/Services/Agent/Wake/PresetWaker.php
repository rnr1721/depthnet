<?php

namespace App\Services\Agent\Wake;

use App\Contracts\Agent\AgentJobServiceFactoryInterface;
use App\Contracts\Agent\Wake\PresetWakerInterface;
use App\Contracts\Chat\ChatStatusServiceInterface;
use Illuminate\Contracts\Cache\Repository as Cache;
use Psr\Log\LoggerInterface;

/**
 * Same rules as the messenger's InboundRouter wake, as a reusable service.
 * $source keeps the pending flags of different callers apart.
 */
class PresetWaker implements PresetWakerInterface
{
    private const PENDING_TTL = 6 * 3600;

    public function __construct(
        protected AgentJobServiceFactoryInterface $jobs,
        protected ChatStatusServiceInterface $chatStatus,
        protected Cache $cache,
        protected LoggerInterface $logger,
        protected string $source = 'home',
    ) {
    }

    public function wake(int $presetId): bool
    {
        // Loop running: it picks the message up on its next cycle. Starting
        // another job here would risk a second parallel chain.
        if ($this->chatStatus->getPresetStatus($presetId)) {
            return false;
        }

        if ($this->jobs->make()->start($presetId, true)) {
            return true;
        }

        $this->cache->put($this->key($presetId), true, self::PENDING_TTL);
        $this->logger->info("PresetWaker[{$this->source}]: agent busy, wake deferred", ['preset_id' => $presetId]);

        return false;
    }

    public function retryPending(int $presetId): bool
    {
        $key = $this->key($presetId);
        if (!$this->cache->has($key)) {
            return false;
        }

        if ($this->chatStatus->getPresetStatus($presetId)) {
            $this->cache->forget($key); // loop is running now — it will see it
            return false;
        }

        $svc = $this->jobs->make();
        if ($svc->isLocked($presetId)) {
            return false;
        }

        $started = $svc->start($presetId, true);
        if ($started) {
            $this->cache->forget($key);
        }

        return $started;
    }

    private function key(int $presetId): string
    {
        return "{$this->source}_pending_wake_{$presetId}";
    }
}
