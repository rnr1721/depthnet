<?php

namespace App\Services\Agent\Capabilities\Vision;

use App\Contracts\Agent\Capabilities\CapabilityTesterInterface;
use App\Contracts\Agent\Capabilities\VisionServiceInterface;
use App\Models\AiPreset;
use App\Services\Agent\Capabilities\Vision\DTO\ImageData;

/**
 * Sends a solid red image and checks that the answer actually says "red".
 *
 * A reply alone proves only that the API answered: a text-only model (or a
 * native preset whose engine dropped the image) still produces a plausible
 * word. Checking the colour turns this into "does the model really see?".
 */
class VisionTester implements CapabilityTesterInterface
{
    /**
     * 64×64 solid red PNG. Big enough for providers that reject tiny images
     * (some VLMs require each side > 10–28 px; the old 1×1 pixel was refused
     * or silently upscaled into noise).
     */
    private const TEST_PNG = 'iVBORw0KGgoAAAANSUhEUgAAAEAAAABACAIAAAAlC+aJAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAAUElEQVRo3u3PQREAAAQAMGTQP5kwUni42xospzs+q3hOQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBA4N4CQ5MBhCWxhP0AAAAASUVORK5CYII=';

    /** "Red" in the languages a model is likely to answer in. */
    private const EXPECT = ['red', 'красн', 'червон', 'rot', 'rouge', 'rojo', 'rosso', 'czerw'];

    public function __construct(
        protected VisionServiceInterface $visionService,
    ) {
    }

    public function getCapability(): string
    {
        return VisionRegistry::CAPABILITY;
    }

    public function test(AiPreset $preset): array
    {
        if (!$this->visionService->isAvailable($preset)) {
            return [
                'success' => false,
                'message' => 'No active vision configuration for this preset.',
            ];
        }

        $image = new ImageData(
            base64:      self::TEST_PNG,
            mimeType:    'image/png',
            sourceLabel: 'capability-test',
        );

        $result = $this->visionService->describeResult(
            $image,
            'What is the main color of this image? Answer with one word.',
            $preset
        );

        if (!$result->success) {
            return [
                'success' => false,
                'message' => $result->error ?? 'Vision request failed. Check your API key and model.',
            ];
        }

        $answer = mb_strtolower((string) $result->text);
        $sawRed = false;
        foreach (self::EXPECT as $word) {
            if (str_contains($answer, $word)) {
                $sawRed = true;
                break;
            }
        }

        $native = $this->visionService->isNative($preset);

        if (!$sawRed) {
            return [
                'success'     => false,
                'message'     => 'The model answered, but not "red" — it probably does not see the image. '
                    . ($native
                        ? 'Check that the preset\'s model accepts image input.'
                        : 'Check that the selected model is a vision model.'),
                'description' => mb_substr((string) $result->text, 0, 200),
            ];
        }

        return [
            'success'     => true,
            'message'     => $native
                ? 'Vision is working: the preset\'s own model sees images.'
                : 'Vision is working correctly.',
            'description' => mb_substr((string) $result->text, 0, 200),
        ];
    }
}
