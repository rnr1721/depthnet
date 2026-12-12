<?php

namespace App\Services\Agent\Capabilities\Home\History;

/**
 * What a numeric series did. Ada's classification, as data; the wording is
 * HomeFormatter's.
 *
 *   flat        spread within 3× sensor noise                  spread, span
 *   step        one change point explains it                   delta, at|from+to, lonely
 *   trend       linear, |change| ≥ 3× noise and r² ≥ 0.7       slope, change, span, r2
 *   unresolved  none of the above                              change, span, r2, spread
 *   too_short   less than an hour of data                      span
 *   too_few     fewer than two grid points                     —
 *   frozen      not one change in the window                   span, continuous
 */
final class Verdict
{
    public const FLAT       = 'flat';
    public const STEP       = 'step';
    public const TREND      = 'trend';
    public const UNRESOLVED = 'unresolved';
    public const TOO_SHORT  = 'too_short';
    public const TOO_FEW    = 'too_few';
    public const FROZEN     = 'frozen';

    /** @param array<string, mixed> $data */
    public function __construct(
        public readonly string $kind,
        public readonly array $data = [],
    ) {
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->data[$key] ?? $default;
    }
}
