<?php

namespace App\Services\Agent\Capabilities\Home\Events;

final class RouteReport
{
    public function __construct(
        public readonly int $wake = 0,
        public readonly int $ambient = 0,
        public readonly int $held = 0,      // ambient not written: mode or quiet hours
        public readonly int $ignored = 0,
        public readonly bool $woke = false,
    ) {
    }

    public function summary(): string
    {
        return "wake {$this->wake}" . ($this->woke ? ' (woke)' : '')
            . ", ambient {$this->ambient}, held {$this->held}, ignored {$this->ignored}";
    }
}
