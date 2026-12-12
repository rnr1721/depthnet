<?php

namespace Tests\Unit\Services\Agent\Capabilities;

use App\Contracts\Agent\Capabilities\CapabilityDriverFactoryInterface;
use App\Contracts\Agent\Capabilities\CapabilityProviderInterface;
use App\Models\PresetCapabilityConfig;
use App\Services\Agent\Capabilities\AbstractCapabilityRegistry;
use PHPUnit\Framework\TestCase;

/**
 * The base registry keeps prototypes and delegates construction to the
 * factory. No container, no database.
 */
class AbstractCapabilityRegistryTest extends TestCase
{
    public function test_registers_prototypes_from_iterable_in_order(): void
    {
        $registry = $this->registry(new RecordingFactory(), $this->prototypes('alpha', 'beta'));

        $this->assertTrue($registry->has('alpha'));
        $this->assertTrue($registry->has('beta'));
        $this->assertFalse($registry->has('gamma'));
        $this->assertSame(['alpha', 'beta'], array_keys($registry->all()));
    }

    public function test_make_from_config_passes_class_config_and_preset_id_to_factory(): void
    {
        $factory  = new RecordingFactory();
        $registry = $this->registry($factory, $this->prototypes('alpha'));

        $config = new PresetCapabilityConfig([
            'preset_id' => 42, 'capability' => 'fake', 'driver' => 'alpha', 'config' => ['api_key' => 'k'],
        ]);
        $made = $registry->makeFromConfig($config);

        $this->assertInstanceOf(FakeProvider::class, $made);
        $this->assertSame([[FakeProvider::class, ['api_key' => 'k'], 42]], $factory->calls);
    }

    public function test_null_config_becomes_empty_array(): void
    {
        $factory  = new RecordingFactory();
        $registry = $this->registry($factory, $this->prototypes('alpha'));

        $registry->makeFromConfig(new PresetCapabilityConfig([
            'preset_id' => 1, 'capability' => 'fake', 'driver' => 'alpha', 'config' => null,
        ]));

        $this->assertSame([], $factory->calls[0][1]);
    }

    public function test_unknown_driver_names_the_available_ones(): void
    {
        $registry = $this->registry(new RecordingFactory(), $this->prototypes('alpha', 'beta'));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("'nope' is not registered for fake. Available: [alpha, beta]");

        $registry->makeFromConfig(new PresetCapabilityConfig([
            'preset_id' => 1, 'capability' => 'fake', 'driver' => 'nope',
        ]));
    }

    public function test_register_after_construction_still_works(): void
    {
        $registry = $this->registry(new RecordingFactory(), []);
        $registry->register(new FakeProvider('late'));

        $this->assertTrue($registry->has('late'));
    }

    // -------------------------------------------------------------------------

    private function registry(CapabilityDriverFactoryInterface $factory, iterable $drivers): AbstractCapabilityRegistry
    {
        return new class ($factory, $drivers) extends AbstractCapabilityRegistry {
            public function getCapability(): string { return 'fake'; }
            public function getLabel(): string { return 'Fake'; }
            public function getDescription(): string { return 'For tests.'; }
        };
    }

    /** A generator, like $app->tagged() returns. */
    private function prototypes(string ...$names): \Generator
    {
        foreach ($names as $name) {
            yield new FakeProvider($name);
        }
    }
}

class FakeProvider implements CapabilityProviderInterface
{
    public function __construct(public string $name = 'fake', public array $config = []) {}
    public function getDriverName(): string { return $this->name; }
    public function getDisplayName(): string { return ucfirst($this->name); }
    public function getConfigFields(): array { return []; }
    public function getDefaultConfig(): array { return []; }
    public function validateConfig(array $config): array { return []; }
}

class RecordingFactory implements CapabilityDriverFactoryInterface
{
    /** @var list<array{0: string, 1: array, 2: ?int}> */
    public array $calls = [];

    public function make(string $class, array $config, ?int $presetId = null): CapabilityProviderInterface
    {
        $this->calls[] = [$class, $config, $presetId];
        return new FakeProvider('made', $config);
    }
}
