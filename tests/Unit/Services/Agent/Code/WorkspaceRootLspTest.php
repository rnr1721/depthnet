<?php

namespace Tests\Unit\Services\Agent\Code;

use App\Contracts\Agent\Code\CodeServiceInterface;
use App\Contracts\Agent\Code\LspServiceInterface;
use App\Contracts\Agent\PresetSandboxServiceInterface;
use App\Contracts\Agent\Plugins\PluginMetadataServiceInterface;
use App\Models\AiPreset;
use App\Services\Agent\Code\DTO\LspLocation;
use App\Services\Agent\Code\DTO\LspStartResult;
use App\Services\Agent\Plugins\CodePlugin;
use App\Services\Agent\Plugins\DTO\PluginExecutionContext;
use App\Services\Sandbox\DTO\SandboxInstance;
use Mockery;
use Tests\TestCase;

/**
 * The workspace root (projectmap root) is one place for every code command:
 * `tree .` lists it, relative paths resolve from it, and the LSP runs on it.
 */
class WorkspaceRootLspTest extends TestCase
{
    private function plugin(LspServiceInterface $lsp, ?CodeServiceInterface $code = null): CodePlugin
    {
        $assigned = Mockery::mock(PresetSandboxServiceInterface::class);
        $assigned->shouldReceive('getAssignedSandbox')->andReturn([
            'sandbox_id' => 'box',
            'sandbox'    => new SandboxInstance('box', 'box', 'ubuntu-lite', 'running', '', new \DateTimeImmutable()),
        ]);
        $meta = Mockery::mock(PluginMetadataServiceInterface::class);
        $meta->shouldReceive('get')->andReturnUsing(
            fn ($preset, $plugin, $key) => $plugin === 'projectmap' && $key === 'workspace_root' ? '/home/sandbox-user/lsp_test' : null
        );
        $meta->shouldReceive('set');

        $this->app->instance(PresetSandboxServiceInterface::class, $assigned);
        $this->app->instance(PluginMetadataServiceInterface::class, $meta);
        $this->app->instance(LspServiceInterface::class, $lsp);
        if ($code) {
            $this->app->instance(CodeServiceInterface::class, $code);
        }

        return $this->app->make(CodePlugin::class);
    }

    private function context(): PluginExecutionContext
    {
        $preset = new AiPreset();
        $preset->id = 7;

        return new PluginExecutionContext($preset, [], true);
    }

    public function test_tree_dot_lists_the_workspace_root_not_the_home(): void
    {
        $code = Mockery::mock(CodeServiceInterface::class);
        $code->shouldReceive('tree')->once()
            ->with('box', Mockery::any(), '/home/sandbox-user/lsp_test', Mockery::any())
            ->andReturn('calculator.py');

        $out = $this->plugin(Mockery::mock(LspServiceInterface::class), $code)->tree('.', $this->context());

        $this->assertStringStartsWith('[Tree: /home/sandbox-user/lsp_test]', $out);
    }

    public function test_symbols_outline_names_kinds_and_skips_parameters(): void
    {
        $lsp = Mockery::mock(LspServiceInterface::class);
        $lsp->shouldReceive('runningRoot')->andReturn('/home/sandbox-user/lsp_test');
        $lsp->shouldReceive('symbols')->andReturn([
            new LspLocation('/w/calculator.py', 4, 1, 'add', 12, 0),
            new LspLocation('/w/calculator.py', 4, 9, 'a', 13, 12),
            new LspLocation('/w/calculator.py', 14, 1, 'Calculator', 5, 0),
            new LspLocation('/w/calculator.py', 20, 26, 'value', 13, 6),
            new LspLocation('/w/calculator.py', 18, 14, 'total', 13, 5),
        ]);
        $lsp->shouldNotReceive('start');

        $out = $this->plugin($lsp)->symbols('calculator.py', $this->context());

        $this->assertStringContainsString('add (function) — /w/calculator.py:4:1', $out);
        $this->assertStringContainsString('Calculator (class)', $out);
        $this->assertStringContainsString('total (variable)', $out);
        $this->assertStringNotContainsString(' a (', $out);
        $this->assertStringNotContainsString('value', $out);
    }

    public function test_lsp_restarts_when_the_workspace_root_moved(): void
    {
        $lsp = Mockery::mock(LspServiceInterface::class);
        $lsp->shouldReceive('runningRoot')->andReturn('/home/sandbox-user');
        $lsp->shouldReceive('stop')->once();
        $lsp->shouldReceive('start')->once()
            ->with('box', Mockery::any(), Mockery::any(), '/home/sandbox-user/lsp_test')
            ->andReturn(new LspStartResult(true, 'started', 'python', 1));
        $lsp->shouldReceive('symbols')->andReturn([]);

        $this->plugin($lsp)->symbols('calculator.py', $this->context());
    }

    public function test_a_runner_that_reports_no_root_is_left_running(): void
    {
        $lsp = Mockery::mock(LspServiceInterface::class);
        $lsp->shouldReceive('runningRoot')->andReturn('');
        $lsp->shouldNotReceive('stop');
        $lsp->shouldNotReceive('start');
        $lsp->shouldReceive('symbols')->andReturn([]);

        $this->plugin($lsp)->symbols('calculator.py', $this->context());
    }
}
