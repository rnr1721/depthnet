<?php

namespace App\Services\Agent\Capabilities\Embedding;

use App\Services\Agent\Capabilities\AbstractCapabilityRegistry;

/**
 * Registry for embedding capability providers.
 *
 * Drivers are tagged 'embedding.drivers' in AiServiceProvider.
 */
class EmbeddingRegistry extends AbstractCapabilityRegistry
{
    public const CAPABILITY = 'embedding';

    public function getCapability(): string
    {
        return self::CAPABILITY;
    }

    public function getLabel(): string
    {
        return 'Embedding';
    }

    public function getDescription(): string
    {
        return 'Converts text into dense vectors for semantic memory search.';
    }
}
