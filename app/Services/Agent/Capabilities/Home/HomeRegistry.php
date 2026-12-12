<?php

namespace App\Services\Agent\Capabilities\Home;

use App\Contracts\Agent\Capabilities\HomeProviderInterface;
use App\Services\Agent\Capabilities\AbstractCapabilityRegistry;

/**
 * Registry for home capability providers.
 *
 * Drivers are tagged 'home.drivers' in AiServiceProvider.
 */
class HomeRegistry extends AbstractCapabilityRegistry
{
    public function getCapability(): string
    {
        return HomeProviderInterface::CAPABILITY;
    }

    public function getLabel(): string
    {
        return 'Home';
    }

    public function getDescription(): string
    {
        return 'The agent\'s senses in the house: cameras and sensors of a smart-home hub, '
            . 'with the age of every reading.';
    }
}
