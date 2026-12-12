<?php

namespace App\Contracts\Agent\Capabilities;

use App\Models\AiPreset;

/**
 * The "Test" button of one capability on the capabilities page.
 *
 * Tagged 'capability.testers' in the container. A capability without a tester
 * still works; the page just says there is nothing to test.
 */
interface CapabilityTesterInterface
{
    /**
     * The capability key this tester checks (same as CapabilityRegistryInterface::getCapability()).
     */
    public function getCapability(): string;

    /**
     * Check the preset's saved config end to end.
     *
     * @return array{success: bool, message: string}&array<string, mixed>
     *         Extra keys (dimension, description, recognized, ...) are shown by the page.
     */
    public function test(AiPreset $preset): array;
}
