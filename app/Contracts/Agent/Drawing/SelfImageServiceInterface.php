<?php

namespace App\Contracts\Agent\Drawing;

use App\Models\AgentDrawing;
use App\Models\PresetSelfImage;

/**
 * An agent's self-image: how it chose to appear to the people it talks to.
 *
 * Set only by the agent, only from a picture it drew itself. An admin can
 * remove the current one (moderation) but never choose one.
 */
interface SelfImageServiceInterface
{
    /** Thumbnail sizes served to the UI (square, px). */
    public const SIZES = [64, 128, 256, 512];

    public function current(int $presetId): ?PresetSelfImage;

    /**
     * Make one of the agent's own drawings its self-image (the previous one
     * ends as "replaced").
     *
     * @throws \RuntimeException when the drawing is not this agent's or its file is gone
     */
    public function set(int $presetId, AgentDrawing $drawing, ?string $caption): PresetSelfImage;

    /**
     * End the current self-image. $by: PresetSelfImage::ENDED_AGENT | ENDED_ADMIN.
     *
     * @return bool false when there was none
     */
    public function clear(int $presetId, string $by): bool;

    /**
     * Newest first, the current one included.
     *
     * @return PresetSelfImage[]
     */
    public function history(int $presetId, int $limit = 20): array;

    /**
     * The picture as a square thumbnail of $size (one of SIZES), or the
     * original when null. Thumbnails are made once and kept next to it.
     *
     * @return array{bytes: string, mime: string}|null
     */
    public function picture(PresetSelfImage $image, ?int $size = null): ?array;

    /**
     * What the UI needs for a preset, cached until it changes:
     * ['id', 'caption', 'set_at'] or null.
     */
    public function summary(int $presetId): ?array;
}
