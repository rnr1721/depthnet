<?php

namespace App\Contracts\Agent\Capabilities;

use App\Models\AiPreset;
use App\Services\Agent\Capabilities\Draw\DTO\DrawRequest;
use App\Services\Agent\Capabilities\Draw\DTO\DrawResult;

/**
 * What the rest of the app uses to generate pictures for a preset.
 */
interface DrawServiceInterface
{
    /**
     * Generate a picture with the preset's draw provider.
     * Never throws for provider failures — the result carries the reason.
     */
    public function draw(DrawRequest $request, AiPreset $preset): DrawResult;

    /** Whether the preset has an active draw configuration. */
    public function isAvailable(AiPreset $preset): bool;

    /** "Novita AI · Qwen-Image" — for tool descriptions; null when not configured. */
    public function describeProvider(AiPreset $preset): ?string;
}
