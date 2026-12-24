<?php

namespace Tests\Unit\Services\Agent\Terminal;

use App\Contracts\Agent\PlaceholderServiceInterface;
use App\Contracts\Agent\Plugins\PluginMetadataServiceInterface;
use App\Contracts\Agent\ShortcodeScopeResolverServiceInterface;
use App\Contracts\Agent\Terminal\TerminalServiceInterface;
use App\Contracts\Agent\PresetSandboxServiceInterface;
use App\Models\AiPreset;
use App\Services\Agent\Plugins\DTO\PluginExecutionContext;
use App\Services\Agent\Plugins\TerminalPlugin;
use Mockery;
use Mockery\MockInterface;
use Psr\Log\NullLogger;
use Tests\TestCase;

/** With the monitor switched off in the settings the agent never hears of it. */
class TerminalMonitorSettingTest extends TestCase
{
    private AiPreset $preset;
    private MockInterface $metadata;
    private MockInterface $terminal;

    /** @var callable|null the registered [[terminal_screen]] */
    private $placeholder = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preset     = new AiPreset();
        $this->preset->id = 7;
        $this->metadata   = Mockery::mock(PluginMetadataServiceInterface::class);
        $this->terminal   = Mockery::mock(TerminalServiceInterface::class);
    }

    private function plugin(): TerminalPlugin
    {
        $sandboxes = Mockery::mock(PresetSandboxServiceInterface::class);
        $sandboxes->shouldReceive('getAssignedSandbox')
            ->andReturn(['sandbox_id' => 'box', 'sandbox' => (object) ['status' => 'running']]);

        $scopes = Mockery::mock(ShortcodeScopeResolverServiceInterface::class);
        $scopes->shouldReceive('preset')->andReturn('preset:7');

        $placeholders = Mockery::mock(PlaceholderServiceInterface::class);
        $placeholders->shouldReceive('registerDynamic')
            ->andReturnUsing(function (string $name, string $about, callable $fn) use ($placeholders) {
                $this->placeholder = $fn;

                return $placeholders;
            });

        return new TerminalPlugin($this->terminal, $sandboxes, $this->metadata, $scopes, $placeholders, new NullLogger());
    }

    private function context(array $config): PluginExecutionContext
    {
        return new PluginExecutionContext($this->preset, $config, true);
    }

    private function everythingTheAgentIsTold(array $config): string
    {
        $plugin = $this->plugin();

        return implode("\n", [
            $plugin->getDescription($config),
            implode("\n", $plugin->getInstructions($config)),
            json_encode($plugin->getToolSchema($config)),
        ]);
    }

    public function test_by_default_nothing_changes(): void
    {
        foreach ([[], ['allow_monitor' => true], ['allow_monitor' => '1']] as $config) {
            $told = $this->everythingTheAgentIsTold($config);
            $this->assertStringContainsString('terminal_screen', $told);
            $this->assertStringContainsString('[terminal on]', $told);
            $this->assertContains('on', $this->plugin()->getToolSchema($config)['parameters']['properties']['method']['enum']);
        }
    }

    public function test_switched_off_it_is_not_mentioned_anywhere(): void
    {
        foreach ([false, 0, '0', ''] as $off) {
            $told = $this->everythingTheAgentIsTold(['allow_monitor' => $off]);
            $this->assertStringNotContainsStringIgnoringCase('monitor', $told);
            $this->assertStringNotContainsString('terminal_screen', $told);
        }

        $this->assertSame(
            ['execute', 'send', 'screen', 'status', 'reset'],
            $this->plugin()->getToolSchema(['allow_monitor' => false])['parameters']['properties']['method']['enum']
        );
    }

    public function test_switching_it_on_is_refused_and_points_to_screen(): void
    {
        $this->metadata->shouldNotReceive('set');

        $answer = $this->plugin()->on('', $this->context(['allow_monitor' => false]));

        $this->assertStringStartsWith('Error:', $answer);
        $this->assertStringContainsString('screen', $answer);
    }

    public function test_a_monitor_left_on_stops_showing_the_screen(): void
    {
        $this->metadata->shouldReceive('get')->andReturn(true);
        $this->terminal->shouldReceive('captureScreen')->once()->andReturn('hello');
        $this->terminal->shouldReceive('sessionExists')->andReturn(true);
        $plugin = $this->plugin();

        $plugin->registerShortcodes($this->context(['allow_monitor' => false]));
        $this->assertSame('', ($this->placeholder)());
        $this->assertStringNotContainsString('Monitor', $plugin->status('', $this->context(['allow_monitor' => false])));

        $plugin->registerShortcodes($this->context([]));
        $this->assertStringContainsString('hello', ($this->placeholder)());
        $this->assertStringContainsString('Monitor', $plugin->status('', $this->context([])));
    }
}
