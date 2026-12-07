<?php

namespace App\Services\Agent\Capabilities\Vision;

use App\Contracts\Agent\Capabilities\VisionServiceInterface;
use App\Models\AiPreset;
use App\Services\Agent\Capabilities\Vision\DTO\ImageData;
use Psr\Log\LoggerInterface;

/**
 * Takes an image a TOOL produced (MCP block, browser download, messenger
 * media) and, when the preset's vision driver is native, keeps it for the
 * model to see: normalize → store → reference.
 *
 * Returns null when the image should be handled the old way (describe):
 * the driver is not native, or storing failed. Callers then fall back to
 * VisionService::describeResult(), so a tool never loses an image.
 *
 * Plugins report the references through execution meta under META_KEY.
 * CommandExecutor merges list values across commands, AgentActions carries
 * them on the actions response, and AgentActionsHandler attaches them to the
 * cycle's agent row (metadata['images']) — the row that is in the context
 * window in both tag and tool_calls mode. NativeImageContextPreparer then
 * delivers them with the next user turn, where the tool results land.
 */
class NativeImageIntake
{
    /** Execution-meta key plugins use for native image references. */
    public const META_KEY = 'native_images';

    public function __construct(
        protected VisionServiceInterface $vision,
        protected VisionImageStore $store,
        protected LoggerInterface $logger,
    ) {
    }

    public function isNative(AiPreset $preset): bool
    {
        try {
            return $this->vision->isNative($preset);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * @return array|null reference for metadata['images'], or null → describe instead
     */
    public function capture(ImageData $image, string $name, AiPreset $preset): ?array
    {
        if (!$this->isNative($preset)) {
            return null;
        }

        try {
            return $this->store->put($preset->getId(), $this->vision->normalize($image, $preset), $name);
        } catch (\Throwable $e) {
            $this->logger->warning('NativeImageIntake: image not stored, falling back to description', [
                'preset_id' => $preset->getId(),
                'name'      => $name,
                'error'     => $e->getMessage(),
            ]);
            return null;
        }
    }
}
