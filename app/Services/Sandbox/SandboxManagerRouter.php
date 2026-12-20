<?php

declare(strict_types=1);

namespace App\Services\Sandbox;

use App\Contracts\Sandbox\SandboxManagerInterface;
use App\Services\Sandbox\DTO\ExecutionResult;
use App\Services\Sandbox\DTO\SandboxInstance;

/**
 * SandboxManagerInterface for the whole app, over several backends.
 *
 * Calls about one sandbox go to the backend that owns its id; listings merge
 * the enabled backends; creation and type/stat queries go to the default
 * backend. With Docker as the only backend this is a transparent pass-through.
 */
class SandboxManagerRouter implements SandboxManagerInterface
{
    public function __construct(private readonly SandboxBackendRegistry $backends)
    {
    }

    public function registry(): SandboxBackendRegistry
    {
        return $this->backends;
    }

    public function createSandbox(?string $type = null, ?string $name = null, ?string $ports = null): SandboxInstance
    {
        return $this->backends->default()->createSandbox($type, $name, $ports);
    }

    public function startSandbox(string $sandboxId): bool
    {
        return $this->backends->forSandbox($sandboxId)->startSandbox($sandboxId);
    }

    public function stopSandbox(string $sandboxId, ?int $timeout = null): bool
    {
        return $this->backends->forSandbox($sandboxId)->stopSandbox($sandboxId, $timeout);
    }

    public function executeCommand(
        string $sandboxId,
        string $command,
        string $user = 'sandbox-user',
        ?int $timeout = null
    ): ExecutionResult {
        return $this->backends->forSandbox($sandboxId)->executeCommand($sandboxId, $command, $user, $timeout);
    }

    public function resetSandbox(string $sandboxId, ?string $type = null): SandboxInstance
    {
        return $this->backends->forSandbox($sandboxId)->resetSandbox($sandboxId, $type);
    }

    public function destroySandbox(string $sandboxId): bool
    {
        return $this->backends->forSandbox($sandboxId)->destroySandbox($sandboxId);
    }

    public function getSandbox(string $sandboxId): ?SandboxInstance
    {
        return $this->backends->forSandbox($sandboxId)->getSandbox($sandboxId);
    }

    public function listSandboxes(bool $includeAll = false): array
    {
        $enabled = $this->backends->enabled();

        // Nothing enabled: keep the old behaviour of asking the default backend.
        if ($enabled === []) {
            return $this->backends->default()->listSandboxes($includeAll);
        }

        $all = [];
        foreach ($enabled as $backend) {
            $all = array_merge($all, $backend->listSandboxes($includeAll));
        }

        return $all;
    }

    public function sandboxExists(string $sandboxId): bool
    {
        return $this->backends->forSandbox($sandboxId)->sandboxExists($sandboxId);
    }

    public function cleanupAll(): int
    {
        $count = 0;
        foreach ($this->backends->enabled() ?: [$this->backends->default()] as $backend) {
            $count += $backend->cleanupAll();
        }

        return $count;
    }

    public function getSandboxTypes(?string $path = null): array
    {
        return $this->backends->default()->getSandboxTypes($path);
    }

    public function getStats(array $currentList = []): array
    {
        return $this->backends->default()->getStats($currentList);
    }

    public function getCurrentContainer(): ?string
    {
        return $this->backends->default()->getCurrentContainer();
    }

    public function getHomeDirectory(string $sandboxId): string
    {
        return $this->backends->forSandbox($sandboxId)->getHomeDirectory($sandboxId);
    }

    public function putDirectory(string $sandboxId, string $localDir, string $remotePath, array $excludeNames = []): void
    {
        $this->backends->forSandbox($sandboxId)->putDirectory($sandboxId, $localDir, $remotePath, $excludeNames);
    }

    public function pathExists(string $sandboxId, string $remotePath): bool
    {
        return $this->backends->forSandbox($sandboxId)->pathExists($sandboxId, $remotePath);
    }

    public function probe(string $sandboxId): array
    {
        return $this->backends->forSandbox($sandboxId)->probe($sandboxId);
    }

    public function putFile(string $sandboxId, string $localFile, string $remotePath): void
    {
        $this->backends->forSandbox($sandboxId)->putFile($sandboxId, $localFile, $remotePath);
    }

    public function fetchFile(string $sandboxId, string $remotePath, string $localFile): void
    {
        $this->backends->forSandbox($sandboxId)->fetchFile($sandboxId, $remotePath, $localFile);
    }

    public function deleteFile(string $sandboxId, string $remotePath): bool
    {
        return $this->backends->forSandbox($sandboxId)->deleteFile($sandboxId, $remotePath);
    }

    public function localPath(string $sandboxId, string $remotePath): ?string
    {
        return $this->backends->forSandbox($sandboxId)->localPath($sandboxId, $remotePath);
    }
}
