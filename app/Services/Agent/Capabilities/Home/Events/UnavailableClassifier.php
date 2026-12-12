<?php

namespace App\Services\Agent\Capabilities\Home\Events;

use App\Services\Agent\Capabilities\Home\DTO\HomeSettings;

/** A device dropping off or coming back: [[home_alerts]] says that, with its age. */
final class UnavailableClassifier implements EventClassifierInterface
{
    private const UNKNOWN = ['unavailable', 'unknown', ''];

    public function classify(HomeEvent $event, HomeSettings $settings): ?string
    {
        return in_array($event->to, self::UNKNOWN, true) || in_array($event->from, self::UNKNOWN, true)
            ? HomeEvent::IGNORE
            : null;
    }
}
