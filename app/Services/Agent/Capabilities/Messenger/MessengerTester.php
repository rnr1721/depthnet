<?php

namespace App\Services\Agent\Capabilities\Messenger;

use App\Contracts\Agent\Capabilities\CapabilityTesterInterface;
use App\Contracts\Agent\Capabilities\MessengerProviderInterface;
use App\Contracts\Agent\Capabilities\MessengerServiceInterface;
use App\Models\AiPreset;

/**
 * Reports whether the preset's messenger account is logged in.
 */
class MessengerTester implements CapabilityTesterInterface
{
    public function __construct(
        protected MessengerServiceInterface $messengerService,
    ) {
    }

    public function getCapability(): string
    {
        return MessengerProviderInterface::CAPABILITY;
    }

    public function test(AiPreset $preset): array
    {
        $provider = $this->messengerService->provider($preset);
        if ($provider === null) {
            return ['success' => false, 'message' => 'No active messenger configuration for this preset.'];
        }

        $status = $provider->status();

        return $status->authorized
            ? ['success' => true,  'message' => 'Connected as ' . $status->account->label() . '.']
            : ['success' => false, 'message' => $status->message ?? 'Not logged in.'];
    }
}
