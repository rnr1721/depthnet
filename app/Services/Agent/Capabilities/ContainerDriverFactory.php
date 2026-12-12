<?php

namespace App\Services\Agent\Capabilities;

use App\Contracts\Agent\Capabilities\CapabilityDriverFactoryInterface;
use App\Contracts\Agent\Capabilities\CapabilityProviderInterface;
use Illuminate\Contracts\Container\Container;

/**
 * Builds drivers through the container: dependencies are autowired, the stored
 * config and the preset id are passed by parameter name. A parameter a driver
 * does not declare is simply not used.
 */
class ContainerDriverFactory implements CapabilityDriverFactoryInterface
{
    public function __construct(
        protected Container $container,
    ) {
    }

    public function make(string $class, array $config, ?int $presetId = null): CapabilityProviderInterface
    {
        $provider = $this->container->make($class, [
            'config'   => $config,
            'presetId' => $presetId,
        ]);

        if (!$provider instanceof CapabilityProviderInterface) {
            throw new \InvalidArgumentException(sprintf(
                '%s is not a capability provider.',
                $class,
            ));
        }

        return $provider;
    }
}
