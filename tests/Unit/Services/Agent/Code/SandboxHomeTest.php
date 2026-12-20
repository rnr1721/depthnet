<?php

namespace Tests\Unit\Services\Agent\Code;

use App\Contracts\Agent\PresetSandboxServiceInterface;
use App\Contracts\Agent\Plugins\PluginMetadataServiceInterface;
use App\Contracts\Sandbox\SandboxManagerInterface;
use App\Models\AiPreset;
use App\Services\Agent\Code\LspService;
use App\Services\Agent\Code\WorkspaceTopologyService;
use App\Services\Sandbox\DTO\ExecutionResult;
use App\Services\Sandbox\DTO\SandboxInstance;
use Mockery;
use Tests\TestCase;

/**
 * The sandbox home comes from the backend, not from a literal
 * /home/sandbox-user — an SSH sandbox's home is wherever that user lives.
 */
class SandboxHomeTest extends TestCase
{
    /** @var string[] */
    private array $commands = [];

    private function manager(string $home): SandboxManagerInterface
    {
        $m = Mockery::mock(SandboxManagerInterface::class);
        $m->shouldReceive('getHomeDirectory')->andReturn($home);
        $m->shouldReceive('executeCommand')->andReturnUsing(function ($id, $cmd) {
            $this->commands[] = $cmd;
            // realpath echo-back: return the last quoted argument
            preg_match_all("/'([^']*)'/", $cmd, $m);
            return new ExecutionResult(output: end($m[1]) ?: 'ok', error: '', exitCode: 0, executionTime: 0.0);
        });

        return $m;
    }

    private function preset(): AiPreset
    {
        $p = new AiPreset();
        $p->id = 7;

        return $p;
    }

    public function test_topology_expands_tilde_to_the_backend_home(): void
    {
        $assigned = Mockery::mock(PresetSandboxServiceInterface::class);
        $assigned->shouldReceive('getAssignedSandbox')->andReturn([
            'sandbox_id' => 'ssh:laptop',
            'sandbox'    => new SandboxInstance('ssh:laptop', 'laptop', 'ssh', 'running', '', new \DateTimeImmutable()),
        ]);
        $meta = Mockery::mock(PluginMetadataServiceInterface::class);
        $meta->shouldReceive('get')->andReturn(null);

        $topology = new WorkspaceTopologyService(
            $this->manager('/home/ada'),
            $assigned,
            $meta,
            $this->app->make(\App\Contracts\Agent\Code\ProjectAdapterRegistryInterface::class),
            $this->app->make('log'),
        );

        $this->assertSame('/home/ada/project', $topology->normalizePath($this->preset(), '~/project'));
        $this->assertSame('/home/ada', $topology->getWorkspaceRoot($this->preset()));
    }

    public function test_lsp_runner_is_looked_up_in_the_backend_home(): void
    {
        $lsp = new LspService($this->manager('/home/ada'), $this->app->make('log'));

        $lsp->start('ssh:laptop', 'ada', 3);

        $this->assertStringContainsString("'/home/ada/.local/bin/lsp-runner'", implode("\n", $this->commands));
        $this->assertStringNotContainsString('/home/sandbox-user', implode("\n", $this->commands));
    }

    public function test_lsp_runner_on_path_wins_over_the_home_copy(): void
    {
        $m = Mockery::mock(SandboxManagerInterface::class);
        $m->shouldReceive('getHomeDirectory')->andReturn('/home/sandbox-user');
        $m->shouldReceive('executeCommand')->andReturnUsing(function ($id, $cmd) {
            $this->commands[] = $cmd;
            $out = str_starts_with($cmd, 'command -v lsp-runner') ? '/usr/local/bin/lsp-runner' : 'ok';
            return new ExecutionResult(output: $out, error: '', exitCode: 0, executionTime: 0.0);
        });

        (new LspService($m, $this->app->make('log')))->start('box', 'sandbox-user', 3);

        $this->assertStringContainsString("'/usr/local/bin/lsp-runner'", implode("\n", $this->commands));
        $this->assertStringNotContainsString('.local/bin/lsp-runner', implode("\n", $this->commands));
    }
}
