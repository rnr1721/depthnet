<?php

namespace App\Services\Agent\Capabilities;

use App\Contracts\Agent\Capabilities\CapabilityCatalogInterface;
use App\Contracts\Agent\Capabilities\CapabilityRegistryInterface;
use App\Contracts\Agent\Capabilities\CapabilityTesterInterface;

/**
 * Collects the registries tagged 'capabilities' and the testers tagged
 * 'capability.testers'. Order of the tag is the order on the page.
 */
class CapabilityCatalog implements CapabilityCatalogInterface
{
    /** @var array<string, CapabilityRegistryInterface> */
    protected array $registries = [];

    /** @var array<string, CapabilityTesterInterface> */
    protected array $testers = [];

    /**
     * @param iterable<CapabilityRegistryInterface> $registries
     * @param iterable<CapabilityTesterInterface>   $testers
     */
    public function __construct(iterable $registries, iterable $testers = [])
    {
        foreach ($registries as $registry) {
            $key = $registry->getCapability();
            if (isset($this->registries[$key])) {
                throw new \LogicException(sprintf(
                    "Capability '%s' is registered twice (%s and %s).",
                    $key,
                    get_class($this->registries[$key]),
                    get_class($registry),
                ));
            }
            $this->registries[$key] = $registry;
        }

        foreach ($testers as $tester) {
            $key = $tester->getCapability();
            if (!isset($this->registries[$key])) {
                throw new \LogicException(sprintf(
                    "Tester %s is for capability '%s', which is not registered.",
                    get_class($tester),
                    $key,
                ));
            }
            if (isset($this->testers[$key])) {
                throw new \LogicException(sprintf("Capability '%s' has two testers.", $key));
            }
            $this->testers[$key] = $tester;
        }
    }

    public function all(): array
    {
        return $this->registries;
    }

    public function has(string $capability): bool
    {
        return isset($this->registries[$capability]);
    }

    public function get(string $capability): ?CapabilityRegistryInterface
    {
        return $this->registries[$capability] ?? null;
    }

    public function tester(string $capability): ?CapabilityTesterInterface
    {
        return $this->testers[$capability] ?? null;
    }
}
