<?php

namespace App\Services\Agent\Capabilities;

use App\Contracts\Agent\Capabilities\CapabilityDriverFactoryInterface;
use App\Contracts\Agent\Capabilities\CapabilityProviderInterface;
use App\Contracts\Agent\Capabilities\CapabilityRegistryInterface;
use App\Contracts\Agent\Capabilities\PresetBoundProviderInterface;
use App\Models\AiPreset;
use App\Models\PresetCapabilityConfig;

/**
 * Abstract base for all capability registries.
 *
 * Holds one prototype per driver (config fields, defaults, validation) and
 * builds configured instances through CapabilityDriverFactoryInterface. It never
 * constructs a driver itself, so a new driver is added by tagging its class
 * '<capability>.drivers' in the container — no registry changes.
 *
 * Subclasses only describe the capability: key, label, description.
 */
abstract class AbstractCapabilityRegistry implements CapabilityRegistryInterface
{
    /** @var array<string, CapabilityProviderInterface> */
    protected array $providers = [];

    /**
     * @param iterable<CapabilityProviderInterface> $drivers prototypes, usually $app->tagged('<capability>.drivers')
     */
    public function __construct(
        protected CapabilityDriverFactoryInterface $factory,
        iterable $drivers = [],
    ) {
        foreach ($drivers as $driver) {
            $this->register($driver);
        }
    }

    // -------------------------------------------------------------------------
    // CapabilityRegistryInterface
    // -------------------------------------------------------------------------

    public function register(CapabilityProviderInterface $provider): static
    {
        $this->providers[$provider->getDriverName()] = $provider;
        return $this;
    }

    public function has(string $driverName): bool
    {
        return isset($this->providers[$driverName]);
    }

    public function all(): array
    {
        return $this->providers;
    }

    public function makeForPreset(AiPreset $preset): CapabilityProviderInterface
    {
        $config = PresetCapabilityConfig::forPreset($preset->id)
            ->forCapability($this->getCapability())
            ->active()
            ->first();

        if ($config === null) {
            throw new \RuntimeException(sprintf(
                "No active %s capability config found for preset #%d (%s).",
                $this->getCapability(),
                $preset->id,
                $preset->getName(),
            ));
        }

        $provider = $this->makeFromConfig($config);

        // Providers that depend on the preset itself (native vision uses the
        // preset's own engine) get it bound here. Config alone isn't enough.
        if ($provider instanceof PresetBoundProviderInterface) {
            $provider = $provider->forPreset($preset);
        }

        return $provider;
    }

    /**
     * The config's preset id is passed through: drivers that own a per-preset
     * session (a messenger account) need it; the rest ignore it.
     */
    public function makeFromConfig(PresetCapabilityConfig $config): CapabilityProviderInterface
    {
        return $this->build(
            $config->driver,
            $config->config ?? [],
            $config->preset_id !== null ? (int) $config->preset_id : null,
        );
    }

    public function isAvailableForPreset(AiPreset $preset): bool
    {
        $config = PresetCapabilityConfig::forPreset($preset->id)
            ->forCapability($this->getCapability())
            ->active()
            ->first();

        return $config !== null && $this->has($config->driver);
    }

    // -------------------------------------------------------------------------
    // Internals
    // -------------------------------------------------------------------------

    /**
     * @param array<string, mixed> $config
     */
    protected function build(string $driverName, array $config, ?int $presetId): CapabilityProviderInterface
    {
        if (!$this->has($driverName)) {
            throw new \RuntimeException(sprintf(
                "Capability driver '%s' is not registered for %s. Available: [%s].",
                $driverName,
                $this->getCapability(),
                implode(', ', array_keys($this->providers)),
            ));
        }

        return $this->factory->make(get_class($this->providers[$driverName]), $config, $presetId);
    }
}
