<?php

namespace App\Services\Agent\Capabilities\Home\Events;

use App\Services\Agent\Capabilities\Home\DTO\HomeSettings;

/**
 * Last word: a binary sensor (door, window, a contact) is a background note;
 * a number (temperature, humidity) moves every few minutes and is ignored —
 * [home history] is the place for numbers.
 */
final class DefaultClassifier implements EventClassifierInterface
{
    public function classify(HomeEvent $event, HomeSettings $settings): ?string
    {
        return $event->ref->domain() === 'binary_sensor' ? HomeEvent::AMBIENT : HomeEvent::IGNORE;
    }
}
