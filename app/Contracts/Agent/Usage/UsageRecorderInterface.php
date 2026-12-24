<?php

namespace App\Contracts\Agent\Usage;

/**
 * Keeps what every model call used, for the statistics page.
 *
 * Unlike the status service it also works outside a cycle: memory defrag,
 * vision and other background calls cost money too.
 *
 * Never throws: accounting must not be able to break a cycle.
 */
interface UsageRecorderInterface
{
    /**
     * @param array{input: int, output: int, reasoning: int, cache_read: ?int, cache_write: ?int} $tokens
     * @param int|null   $enginePresetId preset whose engine made the call
     * @param float|null $reportedCost   USD, when the provider itself returned the price
     */
    public function record(
        string $provider,
        ?string $model,
        array $tokens,
        ?int $enginePresetId = null,
        ?float $reportedCost = null
    ): void;
}
