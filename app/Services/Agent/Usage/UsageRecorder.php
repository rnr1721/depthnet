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

            ModelUsage::create([
                // A preset that is gone (or not saved) must not lose us the row
                'preset_id'   => $name !== null ? $presetId : null,
                'preset_name' => $name,
                'cycle_id'    => $cycle['cycle_id'] ?? null,
                'phase'       => $cycle ? ($cycle['phase'] ?? 'cycle') : ModelUsage::PHASE_BACKGROUND,
                'provider'    => $provider,
                'model'       => mb_substr((string) ($model ?: 'unknown'), 0, 191),
                'input'       => $tokens['input'],
                'output'      => $tokens['output'],
                'reasoning'   => $tokens['reasoning'],
                'cache_read'  => $tokens['cache_read'],
                'cache_write' => $tokens['cache_write'],
                'cost'        => $reportedCost,
                'cost_source' => $reportedCost !== null ? ModelUsage::COST_FROM_PROVIDER : null,
            ]);
        } catch (\Throwable $e) {
            $this->logger->warning('UsageRecorder: call not recorded: ' . $e->getMessage());
        }
    }
}
