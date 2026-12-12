<?php

namespace Tests\Unit\Services\Agent\Capabilities\Home;

use App\Contracts\Agent\Capabilities\FrameSignatureInterface;
use App\Contracts\Agent\Capabilities\HomeProviderInterface;
use App\Models\AiPreset;
use App\Services\Agent\Capabilities\Home\DTO\CameraFrame;
use App\Services\Agent\Capabilities\Home\DTO\EntityState;
use App\Services\Agent\Capabilities\Home\DTO\HomeInfo;
use App\Services\Agent\Capabilities\Home\DTO\HomeSettings;
use App\Services\Agent\Capabilities\Home\HomeException;
use App\Services\Agent\Capabilities\Home\HomeRegistry;
use App\Services\Agent\Capabilities\Home\HomeTester;
use Carbon\FactoryImmutable;
use Mockery;
use PHPUnit\Framework\TestCase;

class HomeTesterTest extends TestCase
{
    protected function tearDown(): void
    {
        Mockery::close();
    }

    public function test_all_checks_pass(): void
    {
        $r = $this->runTester(new FakeHome());

        $this->assertTrue($r['success'], $r['message']);
        $this->assertStringContainsString('Home Assistant 2026.11 «Home»', $r['message']);
        $this->assertStringContainsString('3 entities found', $r['message']);
        $this->assertStringContainsString('1/1 cameras gave a frame', $r['message']);
        $this->assertStringContainsString('frames decode', $r['message']);
        $this->assertStringContainsString('history available', $r['message']);
    }

    public function test_renamed_entity_is_named(): void
    {
        $home = new FakeHome();
        unset($home->states['sensor.t']);

        $r = $this->runTester($home);

        $this->assertFalse($r['success']);
        $this->assertStringContainsStringIgnoringCase('not in Home Assistant: sensor.t', $r['message']);
        $this->assertStringContainsString('Working:', $r['message']);
    }

    public function test_frames_that_do_not_decode_point_at_gd(): void
    {
        $r = $this->runTester(new FakeHome(), decodes: false);

        $this->assertFalse($r['success']);
        $this->assertStringContainsString('cannot be decoded', $r['message']);
        $this->assertStringContainsString('JPEG support', $r['message']);
    }

    public function test_missing_recorder_fails(): void
    {
        $home = new FakeHome();
        $home->components = [];

        $this->assertStringContainsString('recorder', $this->runTester($home)['message']);
    }

    public function test_camera_error_is_reported_per_alias(): void
    {
        $home = new FakeHome();
        $home->cameraError = new HomeException(HomeException::NOT_FOUND, 'camera camera.cam not found');

        $r = $this->runTester($home);

        $this->assertStringContainsStringIgnoringCase('no frame from cam (camera camera.cam not found)', $r['message']);
    }

    public function test_no_connection_stops_early(): void
    {
        $home = new FakeHome();
        $home->pingError = new HomeException(HomeException::AUTH, 'Home Assistant rejected the token');

        $r = $this->runTester($home);

        $this->assertSame(['success' => false, 'message' => 'Home Assistant rejected the token.'], $r);
        $this->assertSame(0, $home->calls['states'] ?? 0);
    }

    public function test_empty_config_says_so(): void
    {
        $home = new FakeHome();
        $home->config = [];

        $this->assertStringContainsString('no cameras or sensors', $this->runTester($home)['message']);
    }

    public function test_inactive_config(): void
    {
        $registry = Mockery::mock(HomeRegistry::class);
        $registry->shouldReceive('isAvailableForPreset')->andReturnFalse();

        $r = (new HomeTester($registry, $this->frames(true), FactoryImmutable::getDefaultInstance()))->test(new AiPreset());

        $this->assertSame('No active home configuration for this preset.', $r['message']);
    }

    // -------------------------------------------------------------------------

    private function runTester(FakeHome $home, bool $decodes = true): array
    {
        $registry = Mockery::mock(HomeRegistry::class);
        $registry->shouldReceive('isAvailableForPreset')->andReturnTrue();
        $registry->shouldReceive('makeForPreset')->andReturn($home);

        return (new HomeTester($registry, $this->frames($decodes), FactoryImmutable::getDefaultInstance()))
            ->test(new AiPreset());
    }

    private function frames(bool $decodes): FrameSignatureInterface
    {
        $f = Mockery::mock(FrameSignatureInterface::class);
        $f->shouldReceive('signature')->andReturn($decodes ? [1, 2, 3] : null);
        return $f;
    }
}

/** In-memory hub: one camera, one sensor, one battery. */
class FakeHome implements HomeProviderInterface
{
    public array $config = [
        'cameras'   => 'cam=camera.cam',
        'sensors'   => 't=sensor.t',
        'batteries' => 'bat=sensor.bat',
    ];
    public array $states;
    public array $components = ['recorder'];
    public ?HomeException $pingError = null;
    public ?HomeException $cameraError = null;
    public array $calls = [];

    public function __construct()
    {
        foreach (['camera.cam' => 'idle', 'sensor.t' => '21', 'sensor.bat' => '80'] as $id => $v) {
            $this->states[$id] = new EntityState($id, $v);
        }
    }

    public function settings(): HomeSettings { return HomeSettings::fromConfig($this->config); }
    public function hubKey(): string { return 'fake'; }

    public function ping(): HomeInfo
    {
        if ($this->pingError) { throw $this->pingError; }
        return new HomeInfo('2026.11', 'Home', $this->components);
    }

    public function states(): array { $this->calls['states'] = ($this->calls['states'] ?? 0) + 1; return $this->states; }

    public function history(array $entityIds, \DateTimeInterface $start, \DateTimeInterface $end): array { return []; }

    public function cameraImage(string $entityId): CameraFrame
    {
        if ($this->cameraError) { throw $this->cameraError; }
        return new CameraFrame('x', 'image/jpeg', new \DateTimeImmutable());
    }

    public function callService(string $domain, string $service, array $data): void {}
    public function getDriverName(): string { return 'fake'; }
    public function getDisplayName(): string { return 'Fake'; }
    public function getConfigFields(): array { return []; }
    public function getDefaultConfig(): array { return []; }
    public function validateConfig(array $config): array { return []; }
}
