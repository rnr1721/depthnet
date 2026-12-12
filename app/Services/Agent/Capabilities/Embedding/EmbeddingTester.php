<?php

namespace App\Services\Agent\Capabilities\Embedding;

use App\Contracts\Agent\Capabilities\CapabilityTesterInterface;
use App\Contracts\Agent\Capabilities\EmbeddingServiceInterface;
use App\Models\AiPreset;

/**
 * Embeds a short phrase and reports the vector dimension.
 */
class EmbeddingTester implements CapabilityTesterInterface
{
    public function __construct(
        protected EmbeddingServiceInterface $embeddingService,
    ) {
    }

    public function getCapability(): string
    {
        return EmbeddingRegistry::CAPABILITY;
    }

    public function test(AiPreset $preset): array
    {
        if (!$this->embeddingService->isAvailable($preset)) {
            return [
                'success' => false,
                'message' => 'No active embedding configuration for this preset.',
            ];
        }

        $vector = $this->embeddingService->embed('Embedding connection test.', $preset);

        if ($vector === null) {
            return [
                'success' => false,
                'message' => 'Embedding request failed. Check your API key and model.',
            ];
        }

        return [
            'success'   => true,
            'message'   => 'Embedding is working correctly.',
            'dimension' => count($vector),
        ];
    }
}
