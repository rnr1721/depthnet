<?php

namespace App\Http\Controllers;

use App\Contracts\Agent\Console\PluginConsoleServiceInterface;
use App\Contracts\Auth\AuthServiceInterface;
use App\Contracts\Chat\PresetAccessServiceInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Psr\Log\LoggerInterface;

/**
 * "Console" tab in chat (admin only, see routes/web.php): run plugin commands
 * by hand as the selected preset — no model, no chat history.
 */
class ChatConsoleController extends Controller
{
    public function __construct(
        protected PluginConsoleServiceInterface $console,
        protected PresetAccessServiceInterface $presetAccess,
        protected AuthServiceInterface $auth,
        protected LoggerInterface $logger,
    ) {
    }

    /**
     * GET chat/console/plugins?preset_id=
     */
    public function plugins(Request $request): JsonResponse
    {
        $preset = $this->presetAccess->resolve((int) $request->input('preset_id', 0));

        return response()->json([
            'preset_id'   => $preset->getId(),
            'preset_name' => $preset->getName(),
            'result_mode' => $preset->getAgentResultMode(),
            'plugins'     => $this->console->describe($preset),
        ]);
    }

    /**
     * POST chat/console/run
     *   {preset_id, input}                    — tag syntax, one or more commands
     *   {preset_id, plugin, method?, content?} — one command, no parsing
     */
    public function run(Request $request): JsonResponse
    {
        $data = $request->validate([
            'preset_id' => ['required', 'integer'],
            'input'     => ['nullable', 'string', 'max:100000', 'required_without:plugin'],
            'plugin'    => ['nullable', 'string', 'max:64', 'regex:/^[a-z][a-z0-9_]*$/'],
            'method'    => ['nullable', 'string', 'max:128'],
            'content'   => ['nullable', 'string', 'max:100000'],
        ]);

        $preset = $this->presetAccess->resolve((int) $data['preset_id']);

        // Browser, terminal, LSP can be slow. The web server / php-fpm timeouts
        // still apply on top of this.
        @set_time_limit(max(30, (int) config('ai.console.time_limit', 180)));

        $single = !empty($data['plugin']);
        $user   = $this->auth->getCurrentUser();

        // Audit: visible in the Log tab next to the console.
        $this->logger->info('Console: run', [
            'user_id'   => $user?->id,
            'preset_id' => $preset->getId(),
            'command'   => $single
                ? trim($data['plugin'] . ' ' . ($data['method'] ?? ''))
                : mb_substr((string) $data['input'], 0, 500),
        ]);

        $started = hrtime(true);

        $result = $single
            ? $this->console->runSingle(
                $preset,
                (string) $data['plugin'],
                (string) ($data['method'] ?? ''),
                (string) ($data['content'] ?? '')
            )
            : $this->console->run($preset, (string) $data['input']);

        return response()->json($result + [
            'duration_ms' => (int) round((hrtime(true) - $started) / 1e6),
        ]);
    }
}
