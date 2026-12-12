<?php

namespace App\Services\Agent\Capabilities\Home\History;

use App\Services\Agent\Capabilities\Home\DTO\EntityRef;

/**
 * What one sensor did over a window. Times are unix seconds.
 *
 *   status  'ok', 'empty' (no history at all), 'unreadable'
 *   gaps    [state, from, to] stretches of unavailable/unknown ≥ 1 min —
 *           UNKNOWN for those stretches, never the neighbouring value
 *   beginsAt set when history starts > 10 min after the window start
 *
 * Exactly one of $binary / $numeric is set when status is 'ok'.
 */
final class HistorySummary
{
    public const OK         = 'ok';
    public const EMPTY      = 'empty';
    public const UNREADABLE = 'unreadable';

    /**
     * @param list<array{0: string, 1: int, 2: int}> $gaps
     * @param array<string, mixed>|null              $binary
     * @param array<string, mixed>|null              $numeric
     */
    public function __construct(
        public readonly EntityRef $ref,
        public readonly int $start,
        public readonly int $end,
        public readonly string $status,
        public readonly ?int $beginsAt = null,
        public readonly array $gaps = [],
        public readonly ?array $binary = null,
        public readonly ?array $numeric = null,
    ) {
    }

    public function hours(): float
    {
        return ($this->end - $this->start) / 3600;
    }
}
