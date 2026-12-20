<?php

namespace Tests\Unit\Services\Agent\Code;

use App\Contracts\Agent\Code\LspServiceInterface;
use App\Contracts\Agent\PresetSandboxServiceInterface;
use App\Contracts\Agent\Plugins\PluginMetadataServiceInterface;
use App\Models\AiPreset;
use App\Services\Agent\Code\DTO\LspStartResult;
use App\Services\Agent\Plugins\CodePlugin;
use App\Services\Agent\Plugins\DTO\PluginExecutionContext;
use App\Services\Sandbox\DTO\SandboxInstance;
use Mockery;
use Tests\TestCase;

/**
 * An LSP that failed to start must say so, not answer "No symbols found" or
 * "No diagnostics issues found ✅" as if the code were clean.
 */
class LspDownIsReportedTest extends TestCase
{
    private function plugin(LspServiceInterface $lsp): CodePlugin
    {
        $assigned = Mockery::mock(PresetSandboxServiceInterface::class);
        $assigned->shouldReceive('getAssignedSandbox')->andReturn([
            'sandbox_id' => 'box',
            'sandbox'    => new SandboxInstance('box', 'box', 'ubuntu-lite', 'running', '', new \DateTimeImmutable()),
        ]);
        $meta = Mockery::mock(PluginMetadataServiceInterface::class);
        $meta->shouldReceive('get')->andReturn(null);
        $meta->shouldReceive('set');

        $this->app->instance(PresetSandboxServiceInterface::class, $assigned);
        $this->app->instance(PluginMetadataServiceInterface::class, $meta);
        $this->app->instance(LspServiceInterface::class, $lsp);

        return $this->app->make(CodePlugin::class);
    }

    private function context(): PluginExecutionContext
    {
        $preset = new AiPreset();
        $preset->id = 7;

        return new PluginExecutionContext($preset, [], true);
    }

    public function test_failed_start_is_reported_instead_of_empty_results(): void
    {
        $lsp = Mockery::mock(LspServiceInterface::class);
        $lsp->shouldReceive('runningRoot')->andReturn(null);
        $lsp->shouldReceive('start')->andReturn(new LspStartResult(false, "ERROR: No project detected.\nSupported markers: pyproject.toml, requirements.txt"));
        $lsp->shouldNotReceive('symbols');
        $lsp->shouldNotReceive('diagnostics');

        $plugin = $this->plugin($lsp);

        foreach (['symbols', 'diagnostics'] as $method) {
            $out = $plugin->{$method}('calculator.py', $this->context());
            $this->assertStringStartsWith('Error: LSP is not running', $out, $method);
            $this->assertStringContainsString('No project detected', $out);
            $this->assertStringNotContainsString('✅', $out);
        }
    }
}
