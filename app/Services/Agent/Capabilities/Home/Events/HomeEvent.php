<?php

namespace App\Services\Agent\Capabilities\Home\Events;

use App\Services\Agent\Capabilities\Home\DTO\EntityRef;

/**
 * A sensor changed between two polls.
 *
 * $bounced: the state is the same as at the last poll but the hub says it
 * changed since — it went somewhere and came back (a door opened and closed
 * within the minute). Said as such, never swallowed.
 *
 * $at is the hub's last_changed: when it happened, not when we noticed.
 */
final class HomeEvent
{
    public const WAKE    = 'wake';
    public const AMBIENT = 'ambient';
    public const IGNORE  = 'ignore';

    public function __construct(
        public readonly EntityRef $ref,
        public readonly string $from,
        public readonly string $to,
        public readonly int $at,
        public readonly ?string $deviceClass = null,
        public readonly bool $bounced = false,
        public readonly string $route = self::IGNORE,
    ) {
    }

    public function routed(string $route): self
    {
        return new self($this->ref, $this->from, $this->to, $this->at, $this->deviceClass, $this->bounced, $route);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'alias' => $this->ref->alias, 'entity' => $this->ref->entityId, 'from' => $this->from, 'to' => $this->to,
            'at' => $this->at, 'class' => $this->deviceClass, 'bounced' => $this->bounced, 'route' => $this->route,
            'off' => $this->ref->offLabel, 'on' => $this->ref->onLabel,
        ];
    }

    /** @param array<string, mixed> $a */
    public static function fromArray(array $a): self
    {
        return new self(
            new EntityRef((string) $a['alias'], (string) $a['entity'], $a['off'] ?? null, $a['on'] ?? null),
            (string) $a['from'], (string) $a['to'], (int) $a['at'], $a['class'] ?? null,
            (bool) ($a['bounced'] ?? false), (string) ($a['route'] ?? self::IGNORE),
        );
    }
}
