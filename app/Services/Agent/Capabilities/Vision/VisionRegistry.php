<?php

namespace App\Services\Agent\Capabilities\Vision;

use App\Services\Agent\Capabilities\AbstractCapabilityRegistry;

/**
 * Registry for vision capability providers.
 *
 * Drivers are tagged 'vision.drivers' in AiServiceProvider. The native driver
 * is built unbound; makeForPreset() binds the preset (see PresetBoundProviderInterface).
 */
class VisionRegistry extends AbstractCapabilityRegistry
{
    public const CAPABILITY = 'vision';

    public function getCapability(): string
    {
        return self::CAPABILITY;
    }

    public function getLabel(): string
    {
        return 'Vision';
    }

    public function getDescription(): string
    {
        return 'Lets the agent perceive images: described by a vision model, '
            . 'or seen directly by the preset\'s own model (Native).';
    }
}
