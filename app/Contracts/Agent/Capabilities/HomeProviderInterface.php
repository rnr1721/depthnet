<?php

namespace App\Contracts\Agent\Capabilities;

use App\Services\Agent\Capabilities\Home\DTO\CameraFrame;
use App\Services\Agent\Capabilities\Home\DTO\EntityState;
use App\Services\Agent\Capabilities\Home\DTO\HomeInfo;
use App\Services\Agent\Capabilities\Home\DTO\HomeSettings;
use App\Services\Agent\Capabilities\Home\HomeException;

/**
 * Contract for home capability providers (Home Assistant today).
 *
 * Transport only: read states and history, fetch a camera frame, call a
 * service. It knows nothing about aliases, alerts or what a value means —
 * that is HomeService. A provider for another hub (openHAB, a bare MQTT
 * broker) implements the same five calls and reuses the operator's settings
 * through ProvidesHomeFields.
 *
 * Failure convention differs from the messenger on purpose: these calls throw
 * HomeException with a normalized reason. The caller is HomeService, never the
 * agent; it turns every failure into an honest "unknown" with the reason, and
 * an exception cannot be silently ignored the way a result flag can.
 * Messages are scrubbed: the hub address and token never appear in them.
 */
interface HomeProviderInterface extends CapabilityProviderInterface
{
    public const CAPABILITY = 'home';

    /**
     * What the operator chose to show the agent, parsed from the config.
     */
    public function settings(): HomeSettings;

    /**
     * Stable identity of the hub, for caches that must not mix two hubs
     * (our memory of when a value last changed). Not shown anywhere.
     */
    public function hubKey(): string;

    /**
     * Reachability and identity of the hub. Cheapest authenticated call.
     *
     * @throws HomeException
     */
    public function ping(): HomeInfo;

    /**
     * Current state of every entity the hub knows, keyed by entity id.
     * One request — the hub always answers with all of them.
     *
     * @return array<string, EntityState>
     * @throws HomeException
     */
    public function states(): array;

    /**
     * Recorded states of the given entities in [start, end], oldest first.
     * An entity the recorder has nothing for is absent from the result.
     *
     * @param  string[] $entityIds
     * @return array<string, list<EntityState>>
     * @throws HomeException
     */
    public function history(array $entityIds, \DateTimeInterface $start, \DateTimeInterface $end): array;

    /**
     * @throws HomeException
     */
    public function cameraImage(string $entityId): CameraFrame;

    /**
     * @param array<string, mixed> $data
     * @throws HomeException
     */
    public function callService(string $domain, string $service, array $data): void;
}
