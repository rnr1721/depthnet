<?php

namespace App\Services\Agent\Capabilities\Home\Events;

use App\Services\Agent\Capabilities\Home\DTO\HomeSettings;

/**
 * Decides what one event is: HomeEvent::WAKE, AMBIENT or IGNORE. Tagged
 * 'home.event_classifiers'; the first classifier that answers wins, so the
 * tag order is the precedence. Null means "not mine".
 */
interface EventClassifierInterface
{
    public function classify(HomeEvent $event, HomeSettings $settings): ?string;
}
