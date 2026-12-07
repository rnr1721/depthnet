# Local plugins

Your own plugins for this installation. Everything in this folder except
this README and `.gitkeep` is git-ignored, so `git pull` never touches it
and nothing here ends up in a commit.

Use it for things tied to your setup (your Home Assistant entities, a
private API, an experiment). If a plugin is useful to others, publish it
as a composer package instead (see `config/ai.php` → `plugins.composer`).

## Rules

- Namespace: `App\Services\Agent\Plugins\Local`
- Only files named `*Plugin.php` directly in this folder are registered.
  Put helper classes in subfolders (`Local/Camera/Client.php` →
  `App\Services\Agent\Plugins\Local\Camera\Client`) — they are autoloaded
  but not treated as plugins.
- The class must implement `App\Contracts\Agent\CommandPluginInterface`
  and be instantiable. Constructor dependencies are resolved by the
  container, like for built-in plugins.
- A plugin with a parse error or an unresolvable dependency is skipped
  and logged. A class that doesn't satisfy the interface (missing method,
  incompatible signature) is a fatal PHP error and takes the app down —
  check with `php -l` and `php artisan tinker` before restarting workers.
  ```
check with `php -l Local/YourPlugin.php` and `php artisan tinker --execute='app(App\Services\Agent\Plugins\Local\YourPlugin::class);'` before restarting workers.
  ```
- `getName()` must not clash with a built-in plugin unless you mean to
  replace it.
- Can be hidden globally with `config("ai.plugins.<name>.available")`,
  where `<name>` is the class name without `Plugin`, lowercased.


## Minimal example

`Local/PingPlugin.php`:

```php
<?php

namespace App\Services\Agent\Plugins\Local;

use App\Contracts\Agent\CommandPluginInterface;
use App\Services\Agent\Plugins\DTO\PluginExecutionContext;
use App\Services\Agent\Plugins\Traits\PluginConfigTrait;
use App\Services\Agent\Plugins\Traits\PluginExecutionMetaTrait;
use App\Services\Agent\Plugins\Traits\PluginMethodTrait;

class PingPlugin implements CommandPluginInterface
{
    use PluginMethodTrait;        // command routing: [ping time][/ping] → time()
    use PluginConfigTrait;        // config fields, tool schema, flags
    use PluginExecutionMetaTrait; // side-channel meta

    public function getName(): string
    {
        return 'ping';
    }

    public function getDescription(array $config = []): string
    {
        return 'Connectivity check and current server time.';
    }

    public function getInstructions(array $config = []): array
    {
        return [
            'Ping: [ping]hello[/ping]',
            'Server time: [ping time][/ping]',
        ];
    }

    // [ping]content[/ping]
    public function execute(string $content, PluginExecutionContext $context): string
    {
        if (!$context->enabled) {
            return 'Error: Ping plugin is disabled.';
        }
        return 'pong: ' . trim($content);
    }

    // [ping time][/ping] — every public method with
    // (string $content, PluginExecutionContext $context): string is a command
    public function time(string $content, PluginExecutionContext $context): string
    {
        return now()->toDateTimeString();
    }

    // Default "enabled" for new presets (planned; not applied yet).
    public function getDefaultConfig(): array
    {
        return ['enabled' => false];
    }

    public function getSelfClosingTags(): array { return ['time']; }
    public function canBeMerged(): bool { return false; }
    public function getMergeSeparator(): ?string { return null; }
    public function getCustomSuccessMessage(): ?string { return null; }
    public function getCustomErrorMessage(): ?string { return null; }
}
```

Read config with `$context->get('key', $default)`, never from `$this`:
the plugin instance is shared between presets.

For richer tool_calls arguments override `getToolSchema()`; for stateful
plugins (browser-like, terminal-like) return `true` from
`needsLongContext()`. See built-in plugins in `../` for examples.

## After adding or changing a plugin

```bash
php artisan queue:restart   # workers keep the old plugin registry in memory
```

## Docker

If the code is baked into the image rather than mounted, mount this
folder as a volume — otherwise local plugins disappear on the next
image rebuild.