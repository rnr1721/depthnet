<?php

namespace App\Services\Agent\Capabilities\Home\Alerts;

use App\Services\Agent\Capabilities\Home\DTO\Doubt;
use App\Services\Agent\Capabilities\Home\DTO\EntityRef;
use App\Services\Agent\Capabilities\Home\DTO\EntityState;
use App\Services\Agent\Capabilities\Home\DTO\HomeSettings;

/**
 * One configured entity as the detectors see it.
 */
final class AlertSubject
{
    public const SENSOR  = 'sensor';
    public const BATTERY = 'battery';

    public function __construct(
        public readonly EntityRef $ref,
        public readonly string $group,
        public readonly ?EntityState $state,
        public readonly ?Doubt $doubt,
        public readonly HomeSettings $settings,
        public readonly int $now,
    ) {
    }
}
