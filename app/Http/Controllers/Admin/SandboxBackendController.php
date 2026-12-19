<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Contracts\Sandbox\SandboxManagerInterface;
use App\Exceptions\Sandbox\SandboxException;
use App\Http\Controllers\Controller;
use App\Models\SandboxSshHost;
use App\Services\Sandbox\SandboxBackendRegistry;
use App\Services\Sandbox\Ssh\SshHostService;
use App\Services\Sandbox\SshSandboxManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Hypervisor: what each sandbox backend is, and the SSH hosts.
 */
class SandboxBackendController extends Controller
{
    public function __construct(
        private readonly SandboxManagerInterface $sandboxManager,
        private readonly SshHostService $hosts,
        private readonly SshSandboxManager $ssh,
    ) {
    }

    /** Every backend with its description, security notes and state. */
    public function index(): JsonResponse
    {
        /** @var SandboxBackendRegistry $registry */
        $registry = $this->sandboxManager->registry();
        $default  = $registry->default()->key();

        $backends = [];
        foreach ($registry->all() as $key => $backend) {
            $row = $backend->info()->toArray() + [
                'enabled'    => $backend->isEnabled(),
                'default'    => $key === $default,
                'enable_env' => 'SANDBOX_' . strtoupper($key) . '_ENABLED',
            ];
            if ($key === SshSandboxManager::KEY) {
                $row['hosts'] = SandboxSshHost::query()->orderBy('name')->get()
                    ->map(fn (SandboxSshHost $h) => $this->hosts->present($h))->all();
            }
            $backends[] = $row;
        }

        return response()->json(['success' => true, 'data' => $backends]);
    }

    /** Step 1 of adding or re-pinning: read the host keys, return fingerprints and a token. */
    public function scan(Request $request): JsonResponse
    {
        $data = $request->validate([
            'host' => ['required', 'string', 'max:255'],
            'port' => ['nullable', 'integer', 'min:1', 'max:65535'],
        ]);

        return $this->guard(fn () => $this->hosts->scan($data['host'], (int) ($data['port'] ?? 22)));
    }

    /** Step 2: register with the keys scanned under the token. */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name'        => ['required', 'string', 'max:40'],
            'username'    => ['required', 'string', 'max:32'],
            'host'        => ['required', 'string', 'max:255'],
            'port'        => ['nullable', 'integer', 'min:1', 'max:65535'],
            'description' => ['nullable', 'string', 'max:1000'],
            'scan_token'  => ['required', 'string'],
        ]);

        return $this->guard(function () use ($data) {
            $port = (int) ($data['port'] ?? 22);
            $host = $this->hosts->register(
                strtolower(trim($data['name'])),
                trim($data['username']),
                $data['host'],
                $port,
                $this->hosts->scannedKeys($data['scan_token'], $data['host'], $port),
                $data['description'] ?? null,
            );

            return ['host' => $this->hosts->present($host), 'setup' => $this->hosts->setupCommands($host)];
        });
    }

    public function setup(string $name): JsonResponse
    {
        return $this->guard(fn () => ['setup' => $this->hosts->setupCommands($this->hosts->find($name))]);
    }

    public function check(string $name): JsonResponse
    {
        return $this->guard(function () use ($name) {
            $host  = $this->hosts->find($name);
            $check = $this->ssh->check($host->sandboxId());

            return [
                'check' => $check,
                'hints' => $this->hosts->installHints($check),
                'setup' => str_contains((string) $check['error'], 'Permission denied') ? $this->hosts->setupCommands($host) : [],
                'host'  => $this->hosts->present($host->fresh()),
            ];
        });
    }

    public function pin(Request $request, string $name): JsonResponse
    {
        $data = $request->validate(['scan_token' => ['required', 'string']]);

        return $this->guard(function () use ($data, $name) {
            $host = $this->hosts->find($name);
            $this->hosts->repin($host, $this->hosts->scannedKeys($data['scan_token'], $host->host, $host->port));

            return ['host' => $this->hosts->present($host->fresh())];
        });
    }

    public function toggle(Request $request, string $name): JsonResponse
    {
        $data = $request->validate(['enabled' => ['required', 'boolean']]);

        return $this->guard(function () use ($data, $name) {
            $host = $this->hosts->find($name);
            $this->hosts->setEnabled($host, (bool) $data['enabled']);

            return ['host' => $this->hosts->present($host->fresh())];
        });
    }

    public function destroy(string $name): JsonResponse
    {
        return $this->guard(function () use ($name) {
            $host = $this->hosts->find($name);
            $this->hosts->forget($host);

            return ['public_key' => $host->public_key];
        });
    }

    private function guard(callable $fn): JsonResponse
    {
        try {
            return response()->json(['success' => true, 'data' => $fn()]);
        } catch (SandboxException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }
}
