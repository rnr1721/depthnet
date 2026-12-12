<?php

namespace App\Services\Agent\Capabilities\Speech;

use App\Services\Agent\Capabilities\AbstractCapabilityRegistry;

/**
 * Registry for text-to-speech providers.
 *
 * Drivers are tagged 'tts.drivers' in AiServiceProvider.
 */
class TtsRegistry extends AbstractCapabilityRegistry
{
    public const CAPABILITY = 'tts';

    public function getCapability(): string
    {
        return self::CAPABILITY;
    }

    public function getLabel(): string
    {
        return 'Text-to-Speech';
    }

    public function getDescription(): string
    {
        return 'Gives the agent a voice.';
    }
}
