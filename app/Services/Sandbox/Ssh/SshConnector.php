<?php

declare(strict_types=1);

namespace App\Services\Sandbox\Ssh;

use App\Models\SandboxSshHost;
use Illuminate\Contracts\Config\Repository as ConfigRepository;

/**
 * Hands out SshConnection objects; the seam tests replace.
 */
class SshConnector
{
    public function __construct(private readonly ConfigRepository $config)
    {
    }

    public function connection(SandboxSshHost $host): SshConnection
    {
        $dir = (string) $this->config->get('sandbox.backends.ssh.runtime_dir', '')
            ?: sys_get_temp_dir() . '/depthnet-ssh-' . (function_exists('posix_getuid') ? posix_getuid() : 'u');

        return new SshConnection(
            $host,
            $dir,
            (int) $this->config->get('sandbox.backends.ssh.connect_timeout', 10),
            (int) $this->config->get('sandbox.backends.ssh.control_persist', 300),
        );
    }
}
