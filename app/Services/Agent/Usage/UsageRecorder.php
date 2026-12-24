<?php

namespace App\Services\Agent\Usage;

use App\Contracts\Agent\Status\AgentStatusServiceInterface;
use App\Contracts\Agent\Usage\UsageRecorderInterface;
use App\Models\AiPreset;
use App\Models\ModelUsage;
use Psr\Log\LoggerInterface;

class UsageRecorder implements UsageRecorderInterface
{
    public function __construct(
        private readonly AgentStatusServiceInterface $status,
        private readonly PriceBook $prices,
        private readonly LoggerInterface $logger,
    ) {
    }

    /** @inheritDoc */
    public function record(
        string $provider,
        ?string $model,
        array $tokens,
        ?int $enginePresetId = null,
        ?float $reportedCost = null
    ): void {
        try {
            $cycle    = $this->status->currentCycle();
            $presetId = $cycle['preset_id'] ?? $enginePresetId;
            $name     = $presetId !== null ? AiPreset::whereKey($presetId)->value('name') : null;

            $model = mb_substr((string) ($model ?: 'unknown'), 0, 191);
            $now   = now();
            $price = $reportedCost !== null
                ? ['cost' => $reportedCost, 'cost_source' => ModelUsage::COST_FROM_PROVIDER]
                : $this->priceOf($provider, $model, $tokens, $now);

            ModelUsage::create($price + [
                // A preset that is gone (or not saved) must not lose us the row
                'preset_id'   => $name !== null ? $presetId : null,
                'preset_name' => $name,
                'cycle_id'    => $cycle['cycle_id'] ?? null,
                'phase'       => $cycle ? ($cycle['phase'] ?? 'cycle') : ModelUsage::PHASE_BACKGROUND,
                'provider'    => $provider,
                'model'       => $model,
                'input'       => $tokens['input'],
                'output'      => $tokens['output'],
                'reasoning'   => $tokens['reasoning'],
                'cache_read'  => $tokens['cache_read'],
                'cache_write' => $tokens['cache_write'],
                'created_at'  => $now,
            ]);
        } catch (\Throwable $e) {
            $this->logger->warning('UsageRecorder: call not recorded: ' . $e->getMessage());
        }
    }

    /** A mistake in the price table must cost us the price, not the tokens. */
    private function priceOf(string $provider, string $model, array $tokens, \DateTimeInterface $at): array
    {
        try {
            return $this->prices->price($provider, $model, $tokens, $at);
        } catch (\Throwable $e) {
            $this->logger->warning('UsageRecorder: price not applied: ' . $e->getMessage());

            return [];
        }
    }
}
