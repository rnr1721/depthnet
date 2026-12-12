<?php

namespace App\Services\Agent\Capabilities\Home\Alerts;

use App\Services\Agent\Capabilities\Home\Format\BinaryLabels;

/**
 * A door or window left open. Decided on the raw state, not on the label:
 * labels are the operator's words and only for display.
 */
final class OpenTooLongDetector implements AlertDetectorInterface
{
    public function detect(AlertSubject $subject): ?Alert
    {
        $limit = $subject->settings->openAlertHours;
        $state = $subject->state;

        if ($subject->group !== AlertSubject::SENSOR || $limit <= 0 || $state === null || $state->state !== 'on'
            || !BinaryLabels::isOpening($subject->ref, $state->deviceClass())) {
            return null;
        }

        $hours = $state->lastChanged !== null
            ? max(0, $subject->now - $state->lastChanged->getTimestamp()) / 3600
            : 0.0;

        return $hours >= $limit
            ? new Alert($subject->ref->alias, Alert::OPEN, [
                'label' => BinaryLabels::label($subject->ref, $state->deviceClass(), 'on'),
                'hours' => $hours,
            ])
            : null;
    }
}
