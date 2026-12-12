<?php

namespace App\Services\Agent\Capabilities\Home\Events;

use App\Services\Agent\Capabilities\Home\DTO\HomeSettings;

/**
 * Smoke, a leak, gas — or whatever the operator listed in "wake on", by
 * device class or alias. Switching ON wakes; clearing is a background note
 * (the agent was woken for it, it should hear that it passed).
 */
final class WakeOnClassifier implements EventClassifierInterface
{
    public function classify(HomeEvent $event, HomeSettings $settings): ?string
    {
        $listed = in_array($event->ref->alias, $settings->wakeOn, true)
            || ($event->deviceClass !== null && in_array(mb_strtolower($event->deviceClass), $settings->wakeOn, true));

        if (!$listed || $event->ref->domain() !== 'binary_sensor') {
            return null;
        }

        return $event->to === 'on' || $event->bounced ? HomeEvent::WAKE : HomeEvent::AMBIENT;
    }
}
