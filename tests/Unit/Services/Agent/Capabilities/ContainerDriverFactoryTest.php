<?php

namespace Tests\Unit\Services\Agent\Capabilities;

use App\Contracts\Agent\Capabilities\CapabilityProviderInterface;
use App\Services\Agent\Capabilities\ContainerDriverFactory;
use Illuminate\Container\Container;
use PHPUnit\Framework\TestCase;

class ContainerDriverFactoryTest extends TestCase
{
    public function test_passes_config_by_name_and_autowires_the_rest(): void
    {
        $made = (new ContainerDriverFactory(new Container()))
            ->make(ConfigOnlyDriver::class, ['api_key' => 'k'], 5);

        $this->assertInstanceOf(ConfigOnlyDriver::class, $made);
        $this->assertSame(['api_key' => 'k'], $made->config);
        $this->assertInstanceOf(SomeDependency::class, $made->dep);
    }

    public function test_preset_id_reaches_drivers_that_declare_it(): void
    {
        $made = (new ContainerDriverFactory(new Container()))
            ->make(PresetBoundDriver::class, ['x' => 1], 9);

        $this->assertSame(9, $made->presetId);
        $this->assertSame(['x' => 1], $made->config);
    }

    public function test_rejects_a_class_that_is_not_a_provider(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new ContainerDriverFactory(new Container()))->make(SomeDependency::class, []);
    }
}

class SomeDependency
{
}

trait ProviderStubs
{
    public function getDriverName(): string { return static::class; }
    public function getDisplayName(): string { return static::class; }
    public function getConfigFields(): array { return []; }
    public function getDefaultConfig(): array { return []; }
    public function validateConfig(array $config): array { return []; }
}

class ConfigOnlyDriver implements CapabilityProviderInterface
{
    use ProviderStubs;
    public function __construct(public SomeDependency $dep, public array $config = []) {}
}

class PresetBoundDriver implements CapabilityProviderInterface
{
    use ProviderStubs;
    public function __construct(public array $config = [], public ?int $presetId = null) {}
}
