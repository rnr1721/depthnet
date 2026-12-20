<?php

namespace App\Contracts\Agent\Drawing;

use App\Models\AgentDrawing;
use App\Services\Agent\Capabilities\Vision\DTO\ImageData;

/**
 * An agent's gallery: every picture it made, numbered, with how it was made.
 */
interface DrawingStoreInterface
{
    /**
     * @param array{source: string, prompt?: ?string, svg?: ?string} $meta
     */
    public function save(int $presetId, ImageData $image, array $meta): AgentDrawing;

    /** One of the preset's drawings, or null. */
    public function find(int $presetId, int $id): ?AgentDrawing;

    /** The picture itself, or null when the file is gone. */
    public function image(AgentDrawing $drawing): ?ImageData;

    /**
     * Newest first.
     *
     * @return AgentDrawing[]
     */
    public function recent(int $presetId, int $limit = 20): array;

    public function count(int $presetId): int;
}
