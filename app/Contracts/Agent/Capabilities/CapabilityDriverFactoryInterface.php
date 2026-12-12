<?php

namespace App\Contracts\Agent\Capabilities;

/**
 * Builds a configured capability provider from its class.
 *
 * Registries keep one prototype per driver (for config fields, defaults and
 * validation) and ask this factory for real instances. Keeping construction
 * here means a registry never knows a driver's constructor: adding a driver is
 * tagging its class, not editing a match().
 *
 * Contract for driver constructors: the stored config arrives as `array $config`;
 * drivers that serve one preset (a messenger account) also take `?int $presetId`.
 * Everything else is resolved from the container.
 */
interface CapabilityDriverFactoryInterface
{
    /**
     * @param class-string<CapabilityProviderInterface> $class
     * @param array<string, mixed>                      $config
     */
    public function make(string $class, array $config, ?int $presetId = null): CapabilityProviderInterface;
}
