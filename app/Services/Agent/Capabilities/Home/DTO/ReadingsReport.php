<?php

namespace App\Services\Agent\Capabilities\Home\DTO;

final class ReadingsReport
{
    /**
     * @param list<Reading> $readings in the order asked
     * @param list<string>  $unknown  aliases asked for that are not configured
     */
    public function __construct(
        public readonly array $readings,
        public readonly array $unknown,
        public readonly \DateTimeImmutable $checkedAt,
    ) {
    }
}
