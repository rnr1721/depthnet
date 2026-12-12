<?php

namespace App\Services\Agent\Capabilities\Home\Events;

use App\Services\Agent\Capabilities\Home\DTO\EntityState;
use App\Services\Agent\Capabilities\Home\DTO\HomeSettings;

/**
 * Compares the hub's states with what the last poll saw. Pure.
 *
 * The snapshot is entity → [state, last_changed]. An entity seen for the
 * first time (or the very first poll) is taken as a baseline: nothing is
 * reported for it, so turning events on does not replay the past.
 */
class EventDetector
{
    /**
     * @param array<string, array{0: string, 1: ?int}> $snapshot
     * @param array<string, EntityState>               $states
     * @return array{events: list<HomeEvent>, snapshot: array<string, array{0: string, 1: ?int}>}
     */
    public function detect(HomeSettings $settings, array $snapshot, array $states): array
    {
        $events = [];
        $next   = [];

        foreach ($settings->sensors as $ref) {
            $state = $states[$ref->entityId] ?? null;
            if ($state === null) {
                continue; // missing entities are the alerts' business
            }

            $changed           = $state->lastChanged?->getTimestamp();
            $next[$ref->entityId] = [$state->state, $changed];
            $prev              = $snapshot[$ref->entityId] ?? null;

            if ($prev === null) {
                continue; // baseline
            }

            [$prevState, $prevChanged] = $prev;
            $moved = $changed !== null && $prevChanged !== null && $changed > $prevChanged;

            if ($state->state !== $prevState) {
                $events[] = new HomeEvent($ref, $prevState, $state->state, $changed ?? 0, $state->deviceClass());
            } elseif ($moved && !$state->isUnknown()) {
                $events[] = new HomeEvent($ref, $prevState, $state->state, $changed, $state->deviceClass(), bounced: true);
            }
        }

        return ['events' => $events, 'snapshot' => $next];
    }
}
