<?php

namespace App\Services\Agent\Capabilities\Speech;

use App\Contracts\Agent\Capabilities\CapabilityTesterInterface;
use App\Contracts\Agent\Capabilities\SttServiceInterface;
use App\Contracts\Agent\Capabilities\TtsServiceInterface;
use App\Models\AiPreset;

/**
 * Round trip: synthesize a phrase with TTS, then transcribe it back.
 *
 * The only honest test here — STT needs real audio, and a hardcoded sample
 * would have to ship a file per language. Requires a working server-side TTS
 * config, which is stated plainly when it is missing.
 */
class SttTester implements CapabilityTesterInterface
{
    public function __construct(
        protected SttServiceInterface $sttService,
        protected TtsServiceInterface $ttsService,
    ) {
    }

    public function getCapability(): string
    {
        return SttRegistry::CAPABILITY;
    }

    public function test(AiPreset $preset): array
    {
        if (!$this->sttService->isAvailable($preset)) {
            return [
                'success' => false,
                'message' => 'No active STT configuration for this preset.',
            ];
        }

        if (!$this->sttService->isServerSideAvailable($preset)) {
            return [
                'success' => true,
                'message' => 'This provider listens in the browser — nothing to test on the server.',
            ];
        }

        if (!$this->ttsService->isServerSideAvailable($preset)) {
            return [
                'success' => false,
                'message' => 'Automatic testing needs a server-side TTS provider to generate '
                    . 'a sample. Configure TTS first, or test by speaking in the chat.',
            ];
        }

        $phrase = 'Speech recognition test.';
        $spoken = $this->ttsService->synthesizeResult($phrase, $preset);

        if (!$spoken->success) {
            return [
                'success' => false,
                'message' => 'Could not generate a test sample: ' . $spoken->error,
            ];
        }

        $result = $this->sttService->transcribeResult($spoken->audio, $preset);

        if (!$result->success) {
            return ['success' => false, 'message' => $result->error];
        }

        return [
            'success'    => true,
            'message'    => 'Speech recognition is working correctly.',
            'recognized' => mb_substr((string) $result->text, 0, 200),
        ];
    }
}
