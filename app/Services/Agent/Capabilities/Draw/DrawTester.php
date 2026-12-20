<?php

namespace App\Services\Agent\Capabilities\Draw;

use App\Contracts\Agent\Capabilities\CapabilityTesterInterface;
use App\Contracts\Agent\Capabilities\DrawServiceInterface;
use App\Models\AiPreset;
use App\Services\Agent\Capabilities\Draw\DTO\DrawRequest;

/**
 * Draws one small picture and checks that an image came back. This is a
 * real (paid) generation — the cheapest the model allows.
 */
class DrawTester implements CapabilityTesterInterface
{
    public function __construct(
        protected DrawServiceInterface $drawService,
    ) {
    }

    public function getCapability(): string
    {
        return DrawRegistry::CAPABILITY;
    }

    public function test(AiPreset $preset): array
    {
        if (!$this->drawService->isAvailable($preset)) {
            return ['success' => false, 'message' => 'No active draw configuration for this preset.'];
        }

        $started = microtime(true);
        $result = $this->drawService->draw(
            new DrawRequest('a single red circle on a plain white background, flat, minimal', 512, 512),
            $preset
        );
        $seconds = round(microtime(true) - $started, 1);

        if (!$result->success || $result->image === null) {
            return ['success' => false, 'message' => $result->error ?? 'Draw request failed.'];
        }

        $kb = (int) round($result->image->approximateBytes() / 1024);
        $model = $result->meta['model'] ?? '';

        return [
            'success' => true,
            'message' => "Picture received ({$kb} KB" . ($model !== '' ? ", {$model}" : '') . ", {$seconds}s).",
        ];
    }
}
