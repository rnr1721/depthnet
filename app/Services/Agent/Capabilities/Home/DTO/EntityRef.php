<?php

namespace App\Services\Agent\Capabilities\Home\DTO;

/**
 * One line of the operator's mapping: the alias the agent sees, the entity it
 * stands for, and optional hints.
 *
 *   front_door=binary_sensor.x | closed/open     labels for a bare binary sensor
 *   livingroom=camera.y | covers=sofa, desk       what a camera can see
 */
final class EntityRef
{
    public function __construct(
        public readonly string $alias,
        public readonly string $entityId,
        public readonly ?string $offLabel = null,
        public readonly ?string $onLabel = null,
        public readonly ?string $covers = null,
    ) {
    }

    public function domain(): string
    {
        return strstr($this->entityId, '.', true) ?: $this->entityId;
    }
}
