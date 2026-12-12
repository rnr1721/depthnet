<?php

namespace App\Services\Agent\Capabilities\Speech;

use App\Contracts\Agent\Capabilities\CapabilityTesterInterface;
use App\Contracts\Agent\Capabilities\TtsServiceInterface;
use App\Models\AiPreset;

/**
 * Synthesizes a short phrase. Client-side providers have nothing to test on
 * the server, and say so rather than failing.
 */
class TtsTester implements CapabilityTesterInterface
{
    public function __construct(
        protected TtsServiceInterface $ttsService,
    ) {
    }

    public function getCapability(): string
    {
        return TtsRegistry::CAPABILITY;
    }

    public function test(AiPreset $preset): array
    {
        if (!$this->ttsService->isAvailable($preset)) {
            return [
                'success' => false,
                'message' => 'No active TTS configuration for this preset.',
            ];
        }

        if (!$this->ttsService->isServerSideAvailable($preset)) {
            return [
                'success' => true,
                'message' => 'This provider speaks in the browser — nothing to test on the server.',
            ];
        }

        $result = $this->ttsService->synthesizeResult('Speech synthesis test.', $preset);

        if (!$result->success) {
            return ['success' => false, 'message' => $result->error];
        }

        $kb = round($result->audio->sizeBytes() / 1024, 1);

        return [
            'success' => true,
            'message' => "Speech synthesis is working correctly ({$kb} KB of audio).",
        ];
    }
}
