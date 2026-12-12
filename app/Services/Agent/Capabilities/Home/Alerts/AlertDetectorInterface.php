<?php

namespace App\Services\Agent\Capabilities\Home\Alerts;

/**
 * One rule that may find a problem with an entity. Tagged 'home.alert_detectors';
 * the first detector that returns an alert wins for that entity, so the order
 * of the tag is the order of precedence (a missing entity is not also stale).
 */
interface AlertDetectorInterface
{
    public function detect(AlertSubject $subject): ?Alert;
}
