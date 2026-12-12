<?php

namespace App\Services\Agent\Capabilities\Home\Events;

use App\Services\Agent\Capabilities\Home\DTO\HomeSettings;

/** Motion and presence change all the time: background only when asked for. */
final class MotionClassifier implements EventClassifierInterface
{
    private const CLASSES = ['motion', 'occupancy', 'presence', 'moving', 'sound', 'vibration'];

    public function classify(HomeEvent $event, HomeSettings $settings): ?string
    {
        if (!in_array($event->deviceClass, self::CLASSES, true)) {
            return null;
        }

        return $settings->motionEvents ? HomeEvent::AMBIENT : HomeEvent::IGNORE;
    }
}
