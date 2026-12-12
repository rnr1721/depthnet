<?php

namespace App\Services\Agent\Capabilities\Speech;

use App\Services\Agent\Capabilities\AbstractCapabilityRegistry;

/**
 * Registry for speech-to-text providers.
 *
 * Drivers are tagged 'stt.drivers' in AiServiceProvider.
 */
class SttRegistry extends AbstractCapabilityRegistry
{
    public const CAPABILITY = 'stt';

    public function getCapability(): string
    {
        return self::CAPABILITY;
    }

    public function getLabel(): string
    {
        return 'Speech-to-Text';
    }

    public function getDescription(): string
    {
        return 'Turns spoken audio into text the agent can perceive.';
    }
}
