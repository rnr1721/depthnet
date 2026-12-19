<?php

declare(strict_types=1);

namespace App\Contracts\Sandbox;

use App\Services\Sandbox\DTO\SandboxBackendInfo;

/**
 * One way of providing sandboxes (Docker containers, SSH hosts, ...).
 *
 * The rest of DepthNet talks to SandboxManagerInterface; the router behind it
 * picks the backend that owns a sandbox id. Ids are namespaced: a backend
 * other than the default claims ids with its own "key:" prefix ("ssh:laptop"),
 * the default backend owns the rest — so existing Docker ids keep working.
 */
interface SandboxBackendInterface extends SandboxManagerInterface
{
    /** Stable key, also the id prefix for non-default backends ("ssh"). */
    public function key(): string;

    /** Enabled in configuration: shown in listings and offered for creation. */
    public function isEnabled(): bool;

    /** Whether this backend owns the given sandbox id. */
    public function ownsSandbox(string $sandboxId): bool;

    public function info(): SandboxBackendInfo;
}
