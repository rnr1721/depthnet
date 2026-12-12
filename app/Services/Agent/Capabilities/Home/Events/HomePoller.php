<?php

namespace App\Services\Agent\Capabilities\Home\Events;

use App\Contracts\Agent\Capabilities\HomeServiceInterface;
use App\Contracts\Agent\Plugins\PluginMetadataServiceInterface;
use App\Contracts\Agent\Wake\PresetWakerInterface;
use App\Models\AiPreset;
use App\Services\Agent\Capabilities\Home\DTO\HomeSettings;
use App\Services\Agent\Capabilities\Home\HomeException;
use Illuminate\Contracts\Cache\Repository as Cache;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * One events pass for one preset, same shape as the messenger's InboundPoller:
 *
 *   events off / not configured → skip
 *   backing off                 → skip
 *   pending wake from before    → retry it
 *   states → detect → route
 *   save snapshot               ← only now: a crash before this replays the
 *                                 changes instead of losing them
 *
 * The snapshot lives in plugin metadata, per preset. Polling, not a push
 * subscription: a change that comes and goes between two polls is still
 * seen (the hub's last_changed moved) and reported as such.
 */
class HomePoller
{
    public const META_PLUGIN   = 'home_events';
    public const META_SNAPSHOT = 'snapshot';

    private const LOCK_PREFIX    = 'home_poll_';
    private const LOCK_TTL       = 120;
    private const BACKOFF_PREFIX = 'home_backoff_';
    private const BACKOFF_ERROR  = 30;
    private const BACKOFF_AUTH   = 300;

    public function __construct(
        protected HomeServiceInterface $home,
        protected EventDetector $detector,
        protected HomeEventRouter $router,
        protected PresetWakerInterface $waker,
        protected PluginMetadataServiceInterface $metadata,
        protected Cache $cache,
        protected ClockInterface $clock,
        protected LoggerInterface $logger,
    ) {
    }

    public function poll(AiPreset $preset): HomePollReport
    {
        $presetId = (int) $preset->getId();
        $settings = $this->home->settings($preset);

        if ($settings === null) {
            return HomePollReport::skipped('home capability not configured');
        }
        if ($settings->eventsMode === HomeSettings::EVENTS_OFF) {
            return HomePollReport::skipped('events are off');
        }

        $now   = $this->clock->now()->getTimestamp();
        $until = (int) $this->cache->get(self::BACKOFF_PREFIX . $presetId, 0);
        if ($until > $now) {
            return HomePollReport::skipped('backing off for ' . ($until - $now) . 's');
        }

        $lock = $this->acquireLock($presetId);
        if ($lock === false) {
            return HomePollReport::skipped('another poll is running');
        }

        try {
            $this->waker->retryPending($presetId);

            try {
                $states = $this->home->states($preset);
            } catch (HomeException $e) {
                $seconds = $e->reason === HomeException::AUTH ? self::BACKOFF_AUTH : self::BACKOFF_ERROR;
                $this->cache->put(self::BACKOFF_PREFIX . $presetId, $now + $seconds, $seconds);
                $this->logger->warning('HomePoller: states failed', ['preset_id' => $presetId, 'error' => $e->getMessage()]);

                return HomePollReport::failed($e->getMessage());
            }

            $previous = $this->loadSnapshot($preset);
            ['events' => $events, 'snapshot' => $next] = $this->detector->detect($settings, $previous, $states);

            if ($previous === []) {
                $this->saveSnapshot($preset, $next);
                return HomePollReport::baseline(count($next));
            }

            $report = $this->router->route($preset, $settings, $events);
            $this->saveSnapshot($preset, $next);

            return HomePollReport::routed(count($events), $report);
        } finally {
            if (is_object($lock)) {
                $lock->release();
            }
        }
    }

    /** Forget the snapshot: the next pass is a fresh baseline (nothing replayed). */
    public function reset(AiPreset $preset): void
    {
        $this->metadata->remove($preset, self::META_PLUGIN, self::META_SNAPSHOT);
    }

    /** @return array<string, array{0: string, 1: ?int}> */
    protected function loadSnapshot(AiPreset $preset): array
    {
        $raw = $this->metadata->get($preset, self::META_PLUGIN, self::META_SNAPSHOT, null);
        $arr = is_string($raw) ? json_decode($raw, true) : $raw;

        return is_array($arr) ? $arr : [];
    }

    protected function saveSnapshot(AiPreset $preset, array $snapshot): void
    {
        // JSON string: plugin metadata is happiest with scalars.
        $this->metadata->set($preset, self::META_PLUGIN, self::META_SNAPSHOT, json_encode($snapshot));
    }

    /** @return object|null|false lock; null when the store has no locks; false when held */
    private function acquireLock(int $presetId): object|null|false
    {
        if (!is_callable([$this->cache, 'lock'])) {
            return null;
        }

        try {
            $lock = $this->cache->lock(self::LOCK_PREFIX . $presetId, self::LOCK_TTL);
        } catch (\BadMethodCallException) {
            return null;
        }

        return $lock->get() ? $lock : false;
    }
}
