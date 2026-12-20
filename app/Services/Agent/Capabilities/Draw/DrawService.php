<?php

namespace App\Services\Agent\Capabilities\Draw;

use App\Contracts\Agent\Capabilities\DrawProviderInterface;
use App\Contracts\Agent\Capabilities\DrawServiceInterface;
use App\Models\AiPreset;
use App\Models\PresetCapabilityConfig;
use App\Services\Agent\Capabilities\Draw\DTO\DrawRequest;
use App\Services\Agent\Capabilities\Draw\DTO\DrawResult;
use Psr\Log\LoggerInterface;

/**
 * Resolves the preset's draw provider and delegates. Failures are logged
 * and returned as results; nothing throws to the caller.
 */
class DrawService implements DrawServiceInterface
{
    public function __construct(
        protected DrawRegistry $registry,
        protected LoggerInterface $logger,
    ) {
    }

    public function draw(DrawRequest $request, AiPreset $preset): DrawResult
    {
        $provider = $this->resolveProvider($preset);
        if ($provider === null) {
            return DrawResult::fail('Draw capability is not configured or not active for this preset.');
        }

        try {
            $result = $provider->draw($request);
        } catch (\Throwable $e) {
            $this->logger->error('DrawService: provider threw — ' . $e->getMessage(), [
                'preset_id' => $preset->id,
                'driver'    => $provider->getDriverName(),
            ]);
            return DrawResult::fail('Draw provider error: ' . $e->getMessage());
        }

        if (!$result->success) {
            $this->logger->warning('DrawService: draw failed — ' . $result->error, [
                'preset_id' => $preset->id,
                'driver'    => $provider->getDriverName(),
            ]);
        }

        return $result;
    }

    public function isAvailable(AiPreset $preset): bool
    {
        return $this->registry->isAvailableForPreset($preset);
    }

    public function describeProvider(AiPreset $preset): ?string
    {
        $config = PresetCapabilityConfig::forPreset($preset->id)
            ->forCapability(DrawProviderInterface::CAPABILITY)
            ->active()
            ->first();
        if ($config === null) {
            return null;
        }

        $provider = $this->resolveProvider($preset);
        $model = (string) ($config->config['model'] ?? '');

        return trim(($provider?->getDisplayName() ?? $config->driver) . ($model !== '' ? ' · ' . $model : ''));
    }

    private function resolveProvider(AiPreset $preset): ?DrawProviderInterface
    {
        try {
            $provider = $this->registry->makeForPreset($preset);

            return $provider instanceof DrawProviderInterface ? $provider : null;
        } catch (\Throwable $e) {
            $this->logger->debug('DrawService: provider unavailable — ' . $e->getMessage(), [
                'preset_id' => $preset->id,
            ]);
            return null;
        }
    }
}
