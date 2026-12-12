<?php

namespace App\Services\Agent\Capabilities\Home\Alerts;

use App\Services\Agent\Capabilities\Home\DTO\Doubt;

/** A number that looks fine but should not be trusted (see Doubt). */
final class DoubtDetector implements AlertDetectorInterface
{
    public function detect(AlertSubject $subject): ?Alert
    {
        if ($subject->group !== AlertSubject::SENSOR || $subject->doubt === null || $subject->state === null) {
            return null;
        }

        return new Alert(
            $subject->ref->alias,
            $subject->doubt->kind === Doubt::STALE ? Alert::STALE : Alert::SUSPECT,
            ['doubt' => $subject->doubt, 'value' => $subject->state->state, 'unit' => $subject->state->unit()],
        );
    }
}
