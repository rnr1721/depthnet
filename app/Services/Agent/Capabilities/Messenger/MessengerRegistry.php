<?php

namespace App\Services\Agent\Capabilities\Messenger;

use App\Contracts\Agent\Capabilities\MessengerProviderInterface;
use App\Services\Agent\Capabilities\AbstractCapabilityRegistry;

/**
 * Registry for messenger capability providers.
 *
 * A messenger provider owns an account session that belongs to one preset.
 * makeFromConfig() passes the config's preset id to the driver (see
 * AbstractCapabilityRegistry); prototypes are built without one and refuse
 * real operations. Drivers are tagged 'messenger.drivers' in AiServiceProvider.
 */
class MessengerRegistry extends AbstractCapabilityRegistry
{
    public function getCapability(): string
    {
        return MessengerProviderInterface::CAPABILITY;
    }

    public function getLabel(): string
    {
        return 'Messenger';
    }

    public function getDescription(): string
    {
        return 'Lets the agent read and write in a messenger account, and receive messages from it.';
    }
}
