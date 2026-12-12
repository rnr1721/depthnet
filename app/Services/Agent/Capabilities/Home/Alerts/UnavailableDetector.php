<?php

namespace App\Services\Agent\Capabilities\Home\Alerts;

/** The hub has no value for a sensor. Batteries say it their own way. */
final class UnavailableDetector implements AlertDetectorInterface
{
    public function detect(AlertSubject $subject): ?Alert
    {
        return $subject->group === AlertSubject::SENSOR && $subject->state?->isUnknown()
            ? new Alert($subject->ref->alias, Alert::UNAVAILABLE, ['state' => $subject->state->state])
            : null;
    }
}
