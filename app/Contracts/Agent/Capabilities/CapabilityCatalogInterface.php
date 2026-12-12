<?php

namespace App\Contracts\Agent\Capabilities;

/**
 * Every capability known to this instance, in display order.
 *
 * The one place that answers "which capabilities exist?". Consumers that work
 * with any capability (the capabilities page, the preset importer) ask here
 * instead of listing registries themselves, so a new capability is added by
 * tagging its registry 'capabilities' and nothing else changes.
 */
interface CapabilityCatalogInterface
{
    /**
     * @return array<string, CapabilityRegistryInterface> keyed by capability, in tag order
     */
    public function all(): array;

    public function has(string $capability): bool;

    public function get(string $capability): ?CapabilityRegistryInterface;

    public function tester(string $capability): ?CapabilityTesterInterface;
}
