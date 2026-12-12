<?php

namespace App\Services\Agent\Capabilities\Home\DTO;

use App\Services\Agent\Capabilities\Home\Alerts\Alert;

final class AlertReport
{
    /**
     * @param list<Alert>                          $active       loud
     * @param list<array{alert: Alert, ack: Ack}>  $acknowledged still true, quiet until the ack runs out
     */
    public function __construct(
        public readonly array $active,
        public readonly array $acknowledged,
        public readonly \DateTimeImmutable $checkedAt,
    ) {
    }

    public function isQuiet(): bool
    {
        return $this->active === [] && $this->acknowledged === [];
    }
}
