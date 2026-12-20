<?php

namespace App\Services\Agent\Drawing;

use App\Contracts\Agent\Capabilities\VisionServiceInterface;
use App\Models\AiPreset;
use App\Services\Agent\Capabilities\Vision\DTO\ImageData;
use App\Services\Agent\Capabilities\Vision\NativeImageIntake;
use Psr\Log\LoggerInterface;

/**
 * Lets an agent see a picture of its own (a drawing, its self-image).
 *
 * Native vision: the picture goes to the model with its next input — the
 * caller reports the returned reference through execution meta — carrying
 * a description for when it ages out of view. Described vision: a vision
 * model describes it. No vision: said plainly.
 */
class PictureViewer
{
    public function __construct(
        protected VisionServiceInterface $vision,
        protected NativeImageIntake $nativeImages,
        protected LoggerInterface $logger,
    ) {
    }

    /**
     * @param string      $name        file name the model sees ("drawing-17.png")
     * @param string      $description remembered once the picture ages out of view
     * @param string|null $query       what a describing vision model is asked
     * @return array{text: string, ref: ?array} ref → NativeImageIntake::META_KEY
     */
    public function show(ImageData $image, string $name, string $description, AiPreset $preset, ?string $query = null): array
    {
        if (!$this->vision->isAvailable($preset)) {
            return ['text' => 'You cannot see it: no vision is set up for you.', 'ref' => null];
        }

        try {
            $ref = $this->nativeImages->capture($image, $name, $preset);
            if ($ref !== null) {
                $ref['description'] = $description;

                return ['text' => "👁 It is attached to your next input as \"{$ref['name']}\".", 'ref' => $ref];
            }

            $result = $this->vision->describeResult($image, $query, $preset);

            return [
                'text' => $result->success
                    ? '👁 What it shows: ' . $result->text
                    : '👁 Vision error: ' . ($result->error ?? 'unknown error'),
                'ref'  => null,
            ];
        } catch (\Throwable $e) {
            $this->logger->warning('PictureViewer: ' . $e->getMessage());

            return ['text' => '👁 Vision: the picture could not be looked at.', 'ref' => null];
        }
    }
}
