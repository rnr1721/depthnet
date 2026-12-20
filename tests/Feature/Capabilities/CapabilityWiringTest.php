<?php

namespace Tests\Feature\Capabilities;

use App\Services\Agent\Capabilities\Draw\Drivers\NovitaDrawProvider;
use App\Contracts\Agent\Capabilities\CapabilityCatalogInterface;
use App\Http\Controllers\Admin\PresetCapabilityController;
use App\Models\PresetCapabilityConfig;
use App\Services\Agent\Capabilities\Embedding\Drivers\NovitaEmbeddingProvider;
use App\Services\Agent\Capabilities\Embedding\EmbeddingRegistry;
use App\Services\Agent\Capabilities\Home\Drivers\HomeAssistantProvider;
use App\Services\Agent\Capabilities\Messenger\Drivers\Telegram\TelegramMessengerProvider;
use App\Services\Agent\Capabilities\Speech\Drivers\BrowserSttProvider;
use App\Services\Agent\Capabilities\Speech\Drivers\BrowserTtsProvider;
use App\Services\Agent\Capabilities\Speech\Drivers\OpenAiCompatibleSttProvider;
use App\Services\Agent\Capabilities\Speech\Drivers\OpenAiCompatibleTtsProvider;
use App\Services\Agent\Capabilities\Vision\Drivers\ClaudeVisionProvider;
use App\Services\Agent\Capabilities\Vision\Drivers\NativeVisionProvider;
use App\Services\Agent\Capabilities\Vision\Drivers\NovitaVisionProvider;
use App\Services\Agent\Capabilities\Vision\VisionRegistry;
use Tests\TestCase;

/**
 * The container wiring of capabilities, end to end: what the capabilities
 * page lists, which classes the registries build, and that drivers get their
 * config. No database — configs are unsaved models.
 */
class CapabilityWiringTest extends TestCase
{
    private const EXPECTED = [
        'embedding' => ['novita' => NovitaEmbeddingProvider::class],
        'vision'    => [
            'novita' => NovitaVisionProvider::class,
            'claude' => ClaudeVisionProvider::class,
            'native' => NativeVisionProvider::class,
        ],
        'draw'      => ['novita' => NovitaDrawProvider::class],
        'messenger' => ['telegram' => TelegramMessengerProvider::class],
        'stt'       => [
            'browser'           => BrowserSttProvider::class,
            'openai_compatible' => OpenAiCompatibleSttProvider::class,
        ],
        'tts'       => [
            'browser'           => BrowserTtsProvider::class,
            'openai_compatible' => OpenAiCompatibleTtsProvider::class,
        ],
        'home'      => ['home_assistant' => HomeAssistantProvider::class],
    ];

    public function test_catalog_lists_capabilities_in_page_order(): void
    {
        $catalog = $this->app->make(CapabilityCatalogInterface::class);

        $this->assertSame(array_keys(self::EXPECTED), array_keys($catalog->all()));
    }

    public function test_every_capability_has_a_tester(): void
    {
        $catalog = $this->app->make(CapabilityCatalogInterface::class);

        foreach (array_keys(self::EXPECTED) as $capability) {
            $this->assertNotNull($catalog->tester($capability), "No tester for {$capability}");
        }
    }

    public function test_registries_build_each_driver_with_its_config(): void
    {
        $catalog = $this->app->make(CapabilityCatalogInterface::class);

        foreach (self::EXPECTED as $capability => $drivers) {
            $registry = $catalog->get($capability);
            $this->assertSame(array_keys($drivers), array_keys($registry->all()), $capability);

            foreach ($drivers as $driver => $class) {
                $made = $registry->makeFromConfig(new PresetCapabilityConfig([
                    'preset_id' => 7, 'capability' => $capability, 'driver' => $driver, 'config' => [],
                ]));
                $this->assertInstanceOf($class, $made, "{$capability}/{$driver}");
            }
        }
    }

    public function test_stored_config_reaches_the_driver(): void
    {
        $made = $this->app->make(VisionRegistry::class)->makeFromConfig(new PresetCapabilityConfig([
            'preset_id' => 1, 'capability' => 'vision', 'driver' => 'native', 'config' => ['visible_turns' => 3],
        ]));

        $this->assertSame(3, (fn () => $this->visibleTurns)->call($made));
    }

    public function test_messenger_driver_is_bound_to_the_configs_preset(): void
    {
        config(['messenger.telegram.data_dir' => '/tmp/tg-test']);
        $this->app->forgetInstance(\App\Services\Agent\Capabilities\Messenger\MessengerRegistry::class);

        $catalog = $this->app->make(CapabilityCatalogInterface::class);
        $made    = $catalog->get('messenger')->makeFromConfig(new PresetCapabilityConfig([
            'preset_id' => 7, 'capability' => 'messenger', 'driver' => 'telegram', 'config' => ['api_hash' => 'h'],
        ]));

        $this->assertSame(7, (fn () => $this->presetId)->call($made));
        $this->assertSame('h', (fn () => $this->apiHash)->call($made));
        $this->assertSame('/tmp/tg-test', (fn () => $this->baseDataDir)->call($made));
    }

    public function test_prototypes_are_unbound(): void
    {
        $prototype = $this->app->make(CapabilityCatalogInterface::class)->get('messenger')->all()['telegram'];

        $this->assertNull((fn () => $this->presetId)->call($prototype));
    }

    public function test_registries_are_singletons_shared_with_services(): void
    {
        $catalog = $this->app->make(CapabilityCatalogInterface::class);

        $this->assertSame($this->app->make(EmbeddingRegistry::class), $catalog->get('embedding'));
    }

    public function test_controller_resolves(): void
    {
        $this->assertInstanceOf(
            PresetCapabilityController::class,
            $this->app->make(PresetCapabilityController::class),
        );
    }

    public function test_home_driver_gets_its_config(): void
    {
        $made = $this->app->make(CapabilityCatalogInterface::class)->get('home')->makeFromConfig(new PresetCapabilityConfig([
            'preset_id' => 1, 'capability' => 'home', 'driver' => 'home_assistant',
            'config'    => ['ha_url' => 'http://ha:8123', 'token' => 't', 'sensors' => 'temp=sensor.t'],
        ]));

        $this->assertSame(['temp'], array_keys($made->settings()->sensors));
    }

    public function test_home_service_and_formatter_resolve(): void
    {
        $this->assertInstanceOf(
            \App\Services\Agent\Capabilities\Home\HomeService::class,
            $this->app->make(\App\Contracts\Agent\Capabilities\HomeServiceInterface::class),
        );
        $this->assertInstanceOf(
            \App\Services\Agent\Capabilities\Home\Format\HomeFormatter::class,
            $this->app->make(\App\Services\Agent\Capabilities\Home\Format\HomeFormatter::class),
        );
    }

    public function test_core_home_plugin_is_registered_under_the_local_plugins_name(): void
    {
        $plugin = $this->app->make(\App\Contracts\Agent\PluginRegistryInterface::class)->get('home');

        $this->assertInstanceOf(\App\Services\Agent\Plugins\HomePlugin::class, $plugin);
    }

    public function test_home_poller_resolves_with_tagged_classifiers(): void
    {
        $this->app->make(\App\Services\Agent\Capabilities\Home\Events\HomePoller::class);
        $router = $this->app->make(\App\Services\Agent\Capabilities\Home\Events\HomeEventRouter::class);

        $classifiers = (fn () => $this->classifiers)->call($router);
        $this->assertSame(
            ['UnavailableClassifier', 'WakeOnClassifier', 'MotionClassifier', 'DefaultClassifier'],
            array_map('class_basename', $classifiers),
        );
    }
}
