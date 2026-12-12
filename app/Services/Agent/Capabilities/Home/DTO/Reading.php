<?php

namespace App\Services\Agent\Capabilities\Home\DTO;

/**
 * One sensor as the agent will be told about it. $state null: the hub does
 * not know the entity.
 */
final class Reading
{
    public function __construct(
        public readonly EntityRef $ref,
        public readonly ?EntityState $state,
        public readonly ?Doubt $doubt = null,
    ) {
    }
}
