<?php

namespace App\Services\Agent\Capabilities\Home\Alerts;

/** Low, or not a number — an unknown level is not a fine level. */
final class BatteryDetector implements AlertDetectorInterface
{
    public function detect(AlertSubject $subject): ?Alert
    {
        if ($subject->group !== AlertSubject::BATTERY || $subject->state === null) {
            return null;
        }

        $level = $subject->state->numeric();
        if ($level === null) {
            return new Alert($subject->ref->alias, Alert::BATTERY_UNKNOWN, ['level' => $subject->state->state]);
        }

        return $level <= $subject->settings->lowBattery
            ? new Alert($subject->ref->alias, Alert::BATTERY_LOW, ['level' => $level])
            : null;
    }
}
