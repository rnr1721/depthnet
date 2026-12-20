# Capabilities: how they are wired

A **capability** is something a preset can be given — embedding, vision, a messenger account, speech. Each one is configured per preset on the **Capabilities** page and served by one of several **drivers** (Novita, Claude, Telegram, ...).

User-facing docs: [Vision](vision.md) · [Draw](draw.md) · [Messenger](messenger.md) · [Text-to-Speech](text-to-speech.md) · [Home](home.md).

This page is for adding a capability or a driver.

## The pieces

| Piece | Contract | Job |
|---|---|---|
| Registry | `CapabilityRegistryInterface` (base: `AbstractCapabilityRegistry`) | Names the capability (key, label, description), holds one prototype per driver, builds configured drivers from `preset_capability_configs` |
| Driver | `CapabilityProviderInterface` (+ the capability's own interface) | Does the work; declares its config fields so the page can render a form |
| Driver factory | `CapabilityDriverFactoryInterface` (impl: `ContainerDriverFactory`) | Builds a driver from its class: dependencies autowired, stored config passed as `$config`, preset id as `$presetId` |
| Tester | `CapabilityTesterInterface` | The **Test** button; optional |
| Catalog | `CapabilityCatalogInterface` (impl: `CapabilityCatalog`) | Every capability on this instance, in page order, with its tester |
| Service | e.g. `VisionServiceInterface` | What the rest of the app uses; depends on its own registry |

Nothing outside the container wiring lists capabilities or drivers by name. The capabilities page (`PresetCapabilityController`) and the preset importer ask the catalog.

## Container tags

All wiring lives in `AiServiceProvider::CAPABILITIES` and `registerCapabilities()`:

| Tag | Holds |
|---|---|
| `capabilities` | registry classes, in page order |
| `<capability>.drivers` | driver classes of one capability, e.g. `vision.drivers` |
| `capability.testers` | tester classes |

Registries are singletons; their constructor receives `$drivers` via `giveTagged('<capability>.drivers')`.

## Adding a driver

1. Write the class. Its constructor takes `array $config = []` for the stored config and, if it serves one preset (an account session), `?int $presetId = null`. Anything else is autowired; primitives that are not part of the stored config get a contextual binding (see `TelegramMessengerProvider` and `$baseDataDir`).
2. Add the class to its capability's `drivers` list in `AiServiceProvider::CAPABILITIES`.

The prototype (built with an empty config, no preset) is used only for config fields, defaults and validation. Real instances come from `makeFromConfig()` / `makeForPreset()`. A driver that needs the preset itself implements `PresetBoundProviderInterface`.

From a composer package, tag the class in the package's own service provider instead:

```php
$this->app->tag([MyVisionProvider::class], 'vision.drivers');
```

## Adding a capability

1. A registry: extend `AbstractCapabilityRegistry`, implement `getCapability()`, `getLabel()`, `getDescription()`. Nothing else.
2. Its drivers, as above.
3. Optionally a tester implementing `CapabilityTesterInterface`.
4. Its service, depending on the registry.
5. One entry in `AiServiceProvider::CAPABILITIES`.

The page, the save/test/models/voices/auth endpoints and the importer's driver check pick it up. The catalog refuses two registries with the same key and a tester for a capability that does not exist, so wiring mistakes fail at boot rather than on the page.

## Tests

- `tests/Unit/Services/Agent/Capabilities/` — registry, catalog and factory without a container or database.
- `tests/Feature/Capabilities/CapabilityWiringTest.php` — the real wiring: page order, every driver builds with its config, the messenger driver is bound to its preset. Update its `EXPECTED` table when adding a driver or capability.
