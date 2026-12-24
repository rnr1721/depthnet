<?php

namespace App\Services\Agent\Capabilities\Home\DTO;

/**
 * A camera that can turn. Pan/tilt are the hub's last poll — reported with
 * their age and never interpreted: a polled sensor cannot tell "did not move"
 * from "not refreshed yet".
 */
final class PtzState
{
    /** @param list<string> $presets saved positions */
    public function __construct(
        public readonly array $presets,
        public readonly ?int $pan = null,
        public readonly ?int $tilt = null,
        public readonly ?float $panAge = null,   // minutes since the hub's last report
        public readonly ?float $tiltAge = null,
        public readonly bool $hasHome = true,
    ) {
    }

    public function hasPosition(): bool
    {
        return $this->pan !== null || $this->tilt !== null;
    }
}
