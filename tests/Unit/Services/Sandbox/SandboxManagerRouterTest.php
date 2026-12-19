<?php

namespace Tests\Unit\Services\Sandbox;

use App\Contracts\Sandbox\SandboxBackendInterface;
use App\Contracts\Sandbox\SandboxManagerInterface;
use App\Services\Sandbox\DockerSandboxManager;
use App\Services\Sandbox\DTO\ExecutionResult;
use App\Services\Sandbox\DTO\SandboxBackendInfo;
use App\Services\Sandbox\DTO\SandboxInstance;
use App\Services\Sandbox\SandboxBackendRegistry;
use App\Services\Sandbox\SandboxManagerRouter;
use Mockery;
use Tests\TestCase;

/**
 * Sandboxes behind one interface, several backends: each call reaches the
 * backend that owns the id; Docker owns plain ids, so nothing changes for it.
 */
class SandboxManagerRouterTest extends TestCase
{
    private function backend(string $key, bool $enabled, string $prefix = ''): SandboxBackendInterface
    {
        $b = Mockery::mock(SandboxBackendInterface::class);
        $b->shouldReceive('key')->andReturn($key);
        $b->shouldReceive('isEnabled')->andReturn($enabled);
        $b->shouldReceive('ownsSandbox')->andReturnUsing(
            fn (string $id) => $prefix === '' ? !str_contains($id, ':') : str_starts_with($id, $prefix)
        );

        return $b;
    }

    private function sandboxInstance(string $id): SandboxInstance
    {
        return new SandboxInstance($id, $id, 'ubuntu-lite', 'running', 'img', new \DateTimeImmutable());
    }

    public function test_calls_reach_the_backend_that_owns_the_id(): void
    {
        $docker = $this->backend('docker', true);
        $ssh    = $this->backend('ssh', true, 'ssh:');

        $docker->shouldReceive('executeCommand')->once()->with('depthnet-sandbox-ada', 'ls', 'sandbox-user', null)
            ->andReturn(Mockery::mock(ExecutionResult::class));
        $ssh->shouldReceive('executeCommand')->once()->with('ssh:laptop', 'ls', 'sandbox-user', null)
            ->andReturn(Mockery::mock(ExecutionResult::class));

        $router = new SandboxManagerRouter(new SandboxBackendRegistry([$docker, $ssh], 'docker'));

        $router->executeCommand('depthnet-sandbox-ada', 'ls');
        $router->executeCommand('ssh:laptop', 'ls');
        $this->addToAssertionCount(2);
    }

    public function test_listing_merges_enabled_backends_only(): void
    {
        $docker = $this->backend('docker', true);
        $ssh    = $this->backend('ssh', false, 'ssh:');
        $docker->shouldReceive('listSandboxes')->andReturn([$this->sandboxInstance('a')]);
        $ssh->shouldNotReceive('listSandboxes');

        $router = new SandboxManagerRouter(new SandboxBackendRegistry([$docker, $ssh], 'docker'));

        $this->assertCount(1, $router->listSandboxes());
    }

    public function test_nothing_enabled_keeps_asking_the_default_as_before(): void
    {
        $docker = $this->backend('docker', false);
        $docker->shouldReceive('listSandboxes')->once()->andReturn([]);

        (new SandboxManagerRouter(new SandboxBackendRegistry([$docker], 'docker')))->listSandboxes();
        $this->addToAssertionCount(1);
    }

    public function test_creation_goes_to_the_default_backend(): void
    {
        $docker = $this->backend('docker', true);
        $ssh    = $this->backend('ssh', true, 'ssh:');
        $docker->shouldReceive('createSandbox')->once()->andReturn($this->sandboxInstance('new'));
        $ssh->shouldNotReceive('createSandbox');

        $router = new SandboxManagerRouter(new SandboxBackendRegistry([$docker, $ssh], 'docker'));

        $this->assertSame('new', $router->createSandbox('ubuntu-lite')->id);
    }

    public function test_the_app_resolves_the_router_with_docker_as_default(): void
    {
        $manager = $this->app->make(SandboxManagerInterface::class);

        $this->assertInstanceOf(SandboxManagerRouter::class, $manager);
        $docker = $manager->registry()->default();
        $this->assertInstanceOf(DockerSandboxManager::class, $docker);
        $this->assertTrue($docker->ownsSandbox('depthnet-sandbox-ada'));
        $this->assertFalse($docker->ownsSandbox('ssh:laptop'));
        $this->assertSame(SandboxBackendInfo::ISOLATION_CONTAINER, $docker->info()->isolation);
    }

    public function test_docker_security_notes_follow_the_dangerous_flags(): void
    {
        config(['sandbox.backends.docker.security.privileged' => true]);

        $notes = $this->app->make(DockerSandboxManager::class)->info()->securityNotes;

        $this->assertNotEmpty(array_filter($notes['watch'], fn ($w) => str_contains($w, 'PRIVILEGED')));
    }
}
