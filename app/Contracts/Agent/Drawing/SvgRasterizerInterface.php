<?php

namespace App\Contracts\Agent\Drawing;

use App\Services\Agent\Capabilities\Vision\DTO\ImageData;

/**
 * Turns SVG markup into a PNG.
 *
 * A standalone service, not part of a tool: the draw tool uses it for
 * pictures an agent writes as code, and anything else that needs to see SVG
 * (a future SVG/diagram tool, a document processor) can use the same one.
 *
 * The SVG is untrusted input. Implementations sanitize it before rendering:
 * no scripts, no external references (files, URLs), no entities — a
 * rasterizer must never become a way to read files or reach the network.
 */
interface SvgRasterizerInterface
{
    /** Largest SVG source accepted, bytes. */
    public const MAX_SOURCE_BYTES = 512 * 1024;

    /**
     * Render to a PNG that fits in $maxWidth × $maxHeight (aspect kept).
     *
     * @param string|null $background CSS colour behind transparent areas
     *                                (vision pipelines may flatten alpha to black); null = keep alpha
     *
     * @throws \App\Exceptions\Drawing\SvgRenderException when the SVG is refused or can't be rendered
     */
    public function rasterize(string $svg, int $maxWidth = 1024, int $maxHeight = 1024, ?string $background = 'white'): ImageData;

    /** Whether a renderer is installed. */
    public function isAvailable(): bool;
}
