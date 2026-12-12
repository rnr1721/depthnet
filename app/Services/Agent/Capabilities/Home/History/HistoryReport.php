<?php

namespace App\Services\Agent\Capabilities\Home\History;

use App\Services\Agent\Capabilities\Home\DTO\ReadingsReport;

final class HistoryReport
{
    /** @param list<HistorySummary> $summaries in the order asked */
    public function __construct(
        public readonly array $summaries,
        public readonly ReadingsReport $now,
    ) {
    }
}
