<?php

namespace App\Services\Agent\Capabilities\Home\Events;

final class HomePollReport
{
    private function __construct(
        public readonly string $status,
        public readonly string $detail,
    ) {
    }

    public static function skipped(string $why): self { return new self('skipped', $why); }
    public static function baseline(int $entities): self { return new self('baseline', "{$entities} entities"); }
    public static function failed(string $why): self { return new self('failed', $why); }
    public static function routed(int $events, RouteReport $r): self
    {
        return new self('routed', "{$events} change(s): " . $r->summary());
    }

    public function summary(): string
    {
        return "{$this->status}: {$this->detail}";
    }
}
