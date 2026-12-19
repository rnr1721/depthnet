<?php

declare(strict_types=1);

namespace App\Services\Sandbox\DTO;

/**
 * What a sandbox backend says about itself — for the hypervisor UI and, later,
 * for the agent's own tool descriptions (where am I working, how careful to be).
 */
final class SandboxBackendInfo
{
    public const ISOLATION_CONTAINER = 'container';
    public const ISOLATION_VM        = 'vm';
    public const ISOLATION_USER      = 'user';
    public const ISOLATION_NONE      = 'none';

    /**
     * @param string                                                   $key           backend key, e.g. "docker"
     * @param string                                                   $name          human name
     * @param string                                                   $description   what it is and when to choose it
     * @param string                                                   $isolation     one of the ISOLATION_* constants
     * @param array{pros: string[], cons: string[], watch: string[]}   $securityNotes
     * @param array{required: string[], recommended: string[]}         $requirements  what must exist inside a sandbox
     */
    public function __construct(
        public readonly string $key,
        public readonly string $name,
        public readonly string $description,
        public readonly string $isolation,
        public readonly array $securityNotes = ['pros' => [], 'cons' => [], 'watch' => []],
        public readonly array $requirements = ['required' => [], 'recommended' => []],
    ) {
    }

    public function toArray(): array
    {
        return [
            'key'            => $this->key,
            'name'           => $this->name,
            'description'    => $this->description,
            'isolation'      => $this->isolation,
            'security_notes' => $this->securityNotes,
            'requirements'   => $this->requirements,
        ];
    }
}
