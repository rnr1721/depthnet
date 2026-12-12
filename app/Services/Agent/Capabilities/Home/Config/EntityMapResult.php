<?php

namespace App\Services\Agent\Capabilities\Home\Config;

use App\Services\Agent\Capabilities\Home\DTO\EntityRef;

final class EntityMapResult
{
    /**
     * @param array<string, EntityRef> $refs   keyed by alias, in config order
     * @param string[]                 $errors one per bad line
     */
    public function __construct(
        public readonly array $refs,
        public readonly array $errors,
    ) {
    }
}
