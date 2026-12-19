<?php

declare(strict_types=1);

namespace App\Services\Sandbox;

use App\Contracts\Sandbox\SandboxBackendInterface;
use App\Exceptions\Sandbox\SandboxException;

/**
 * The sandbox backends DepthNet knows about, and which one owns an id.
 */
class SandboxBackendRegistry
{
    /** @var array<string, SandboxBackendInterface> */
    private array $backends = [];

    /**
     * @param iterable<SandboxBackendInterface> $backends
     */
    public function __construct(iterable $backends, private readonly string $defaultKey = 'docker')
    {
        foreach ($backends as $backend) {
            $this->backends[$backend->key()] = $backend;
        }
    }

    /** @return array<string, SandboxBackendInterface> */
    public function all(): array
    {
        return $this->backends;
    }

    /** @return array<string, SandboxBackendInterface> */
    public function enabled(): array
    {
        return array_filter($this->backends, fn (SandboxBackendInterface $b) => $b->isEnabled());
    }

    public function get(string $key): SandboxBackendInterface
    {
        return $this->backends[$key]
            ?? throw new SandboxException("Unknown sandbox backend '{$key}'");
    }

    public function default(): SandboxBackendInterface
    {
        return $this->get($this->defaultKey);
    }

    /**
     * The backend that owns $sandboxId. Non-default backends are asked first
     * (they recognise their own prefix); the default owns everything else.
     * Routing does not depend on isEnabled(): a disabled backend still answers
     * for its own ids, exactly as before this split.
     */
    public function forSandbox(string $sandboxId): SandboxBackendInterface
    {
        foreach ($this->backends as $key => $backend) {
            if ($key !== $this->defaultKey && $backend->ownsSandbox($sandboxId)) {
                return $backend;
            }
        }

        return $this->default();
    }
}
