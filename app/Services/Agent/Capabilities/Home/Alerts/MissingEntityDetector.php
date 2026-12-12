<?php

namespace App\Services\Agent\Capabilities\Home\Alerts;

/** Configured, but the hub does not know it — usually renamed there. */
final class MissingEntityDetector implements AlertDetectorInterface
{
    public function detect(AlertSubject $subject): ?Alert
    {
        return $subject->state === null
            ? new Alert($subject->ref->alias, Alert::MISSING, ['group' => $subject->group])
            : null;
    }
}
