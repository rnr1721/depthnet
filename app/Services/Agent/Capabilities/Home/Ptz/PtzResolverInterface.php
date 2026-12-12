<?php

namespace App\Services\Agent\Capabilities\Home\Ptz;

use App\Services\Agent\Capabilities\Home\DTO\EntityRef;

/**
 * Which entities turn a given camera. Integration-specific naming lives here,
 * nowhere else.
 */
interface PtzResolverInterface
{
    public function resolve(EntityRef $camera): ?PtzControls;
}
