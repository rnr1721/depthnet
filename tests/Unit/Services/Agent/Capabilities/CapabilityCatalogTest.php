<?php

namespace Tests\Unit\Services\Agent\Capabilities;

use App\Contracts\Agent\Capabilities\CapabilityRegistryInterface;
use App\Contracts\Agent\Capabilities\CapabilityTesterInterface;
use App\Services\Agent\Capabilities\CapabilityCatalog;
use Mockery;
use PHPUnit\Framework\TestCase;

class CapabilityCatalogTest extends TestCase
{
    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function test_keeps_tag_order_and_keys_by_capability(): void
    {
        $catalog = new CapabilityCatalog([$this->registry('vision'), $this->registry('embedding')]);

        $this->assertSame(['vision', 'embedding'], array_keys($catalog->all()));
        $this->assertTrue($catalog->has('vision'));
        $this->assertFalse($catalog->has('home'));
        $this->assertSame('embedding', $catalog->get('embedding')->getCapability());
        $this->assertNull($catalog->get('home'));
    }

    public function test_testers_are_optional_and_found_by_capability(): void
    {
        $tester  = $this->tester('vision');
        $catalog = new CapabilityCatalog([$this->registry('vision'), $this->registry('stt')], [$tester]);

        $this->assertSame($tester, $catalog->tester('vision'));
        $this->assertNull($catalog->tester('stt'));
        $this->assertNull($catalog->tester('home'));
    }

    public function test_accepts_generators(): void
    {
        $gen = (function () { yield $this->registry('tts'); })();

        $this->assertSame(['tts'], array_keys((new CapabilityCatalog($gen))->all()));
    }

    public function test_duplicate_capability_is_a_wiring_error(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage("Capability 'vision' is registered twice");

        new CapabilityCatalog([$this->registry('vision'), $this->registry('vision')]);
    }

    public function test_tester_for_unregistered_capability_is_a_wiring_error(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage("capability 'home', which is not registered");

        new CapabilityCatalog([$this->registry('vision')], [$this->tester('home')]);
    }

    public function test_two_testers_for_one_capability_is_a_wiring_error(): void
    {
        $this->expectException(\LogicException::class);

        new CapabilityCatalog([$this->registry('vision')], [$this->tester('vision'), $this->tester('vision')]);
    }

    private function registry(string $capability): CapabilityRegistryInterface
    {
        $r = Mockery::mock(CapabilityRegistryInterface::class);
        $r->shouldReceive('getCapability')->andReturn($capability);
        return $r;
    }

    private function tester(string $capability): CapabilityTesterInterface
    {
        $t = Mockery::mock(CapabilityTesterInterface::class);
        $t->shouldReceive('getCapability')->andReturn($capability);
        return $t;
    }
}
