<?php

namespace App\Contracts\Agent\Capabilities;

use App\Models\AiPreset;
use App\Services\Agent\Capabilities\Home\DTO\Ack;
use App\Services\Agent\Capabilities\Home\DTO\AlertReport;
use App\Services\Agent\Capabilities\Home\DTO\CameraShot;
use App\Services\Agent\Capabilities\Home\DTO\CamerasReport;
use App\Services\Agent\Capabilities\Home\DTO\EntityState;
use App\Services\Agent\Capabilities\Home\DTO\HomeSettings;
use App\Services\Agent\Capabilities\Home\DTO\ReadingsReport;
use App\Services\Agent\Capabilities\Home\DTO\TurnResult;
use App\Services\Agent\Capabilities\Home\History\HistoryReport;
use App\Services\Agent\Capabilities\Home\HomeException;

/**
 * What the rest of DepthNet asks of the house: the plugin, placeholders and
 * the event poller all come here, never to a provider.
 *
 * Returns data, never text — HomeFormatter turns it into what the agent reads.
 * Every value carries enough to say how old and how trustworthy it is.
 *
 * Throws HomeException: USAGE for a wrong request (unknown alias, turning
 * disabled), the transport reasons when the hub did not answer.
 */
interface HomeServiceInterface
{
    public function isAvailable(AiPreset $preset): bool;

    /**
     * The operator's settings for this preset, without asking the hub.
     * Null when the capability is not configured or not active.
     */
    public function settings(AiPreset $preset): ?HomeSettings;

    /**
     * Raw states of every entity the hub knows — for event detection, which
     * compares them with the previous poll.
     *
     * @return array<string, EntityState>
     * @throws HomeException
     */
    public function states(AiPreset $preset): array;

    /** @throws HomeException */
    public function cameras(AiPreset $preset): CamerasReport;

    /**
     * @param string[] $aliases sensors and batteries; [] = every sensor
     * @throws HomeException
     */
    public function readings(AiPreset $preset, array $aliases = []): ReadingsReport;

    /**
     * Acknowledgements applied; an acknowledgement whose problem is gone is
     * dropped here.
     *
     * @throws HomeException
     */
    public function alerts(AiPreset $preset): AlertReport;

    /** @throws HomeException */
    public function acknowledge(AiPreset $preset, string $alias, int $seconds, string $note = ''): Ack;

    /** @throws HomeException */
    public function unacknowledge(AiPreset $preset, string $alias): bool;

    /** @return array<string, Ack> */
    public function acknowledgements(AiPreset $preset): array;

    /**
     * @param string[] $aliases at most MAX_HISTORY_ALIASES
     * @throws HomeException
     */
    public function history(AiPreset $preset, array $aliases, float $hours): HistoryReport;

    /** @throws HomeException */
    public function snapshot(AiPreset $preset, string $alias): CameraShot;

    /** @throws HomeException */
    public function turn(AiPreset $preset, string $alias, string $where): TurnResult;
}
