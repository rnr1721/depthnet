<?php

namespace App\Contracts\Agent\Capabilities;

use App\Models\AiPreset;

/**
 * A capability provider that needs to know WHICH preset it serves.
 *
 * Most providers are fully described by their stored config (api key, model,
 * endpoint). A few are not: the native vision provider describes images with the
 * preset's OWN chat engine, so the preset is part of what it is.
 *
 * AbstractCapabilityRegistry::makeForPreset() binds the preset right after
 * instantiation. makeFromConfig() alone (models list, GUI prototypes) leaves the
 * provider unbound; an unbound provider must fail gracefully, never throw.
 */
interface PresetBoundProviderInterface
{
    /**
     * Return a copy of this provider bound to the given preset.
     * Must not mutate the instance it is called on (registry prototypes are shared).
     */
    public function forPreset(AiPreset $preset): static;
}
