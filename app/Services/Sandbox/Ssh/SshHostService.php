<?php

declare(strict_types=1);

namespace App\Services\Sandbox\Ssh;

use App\Exceptions\Sandbox\SandboxException;
use App\Models\SandboxSshHost;
use App\Services\Sandbox\SshSandboxManager;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Support\Str;

/**
 * Registering and looking after SSH hosts — shared by the hypervisor UI and
 * `php artisan sandbox:ssh`.
 *
 * Host keys are pinned in two steps: scan() reads them and keeps them under a
 * short-lived token, the admin compares the fingerprints, and register()/repin()
 * take the token — so what gets pinned is what this server scanned, never keys
 * sent back by a browser.
 */
class SshHostService
{
    private const SCAN_TTL = 600;

    public function __construct(
        private readonly SshKeyTools $keys,
        private readonly SshSandboxManager $ssh,
        private readonly CacheRepository $cache,
    ) {
    }

    /**
     * @return array{token:string, host:string, port:int, fingerprints:array<string,string>}
     */
    public function scan(string $host, int $port = 22): array
    {
        $host = trim($host, " []");
        $this->assertHost($host, $port);

        $keys  = $this->keys->scanHostKeys($host, $port);
        $token = Str::random(40);
        $this->cache->put("ssh_scan:{$token}", ['host' => $host, 'port' => $port, 'keys' => $keys], self::SCAN_TTL);

        return ['token' => $token, 'host' => $host, 'port' => $port, 'fingerprints' => $this->keys->fingerprints($keys)];
    }

    /** Keys scanned for exactly this host and port, from scan(). */
    public function scannedKeys(string $token, string $host, int $port): array
    {
        $scan = $this->cache->pull("ssh_scan:{$token}");
        $host = trim($host, " []");

        if (!is_array($scan) || $scan['host'] !== $host || (int) $scan['port'] !== $port) {
            throw new SandboxException('Host key scan expired or was for another host. Scan again.');
        }

        return $scan['keys'];
    }

    /** @param string[] $hostKeys */
    public function register(string $name, string $username, string $host, int $port, array $hostKeys, ?string $description = null): SandboxSshHost
    {
        $host = trim($host, " []");

        if (!preg_match(SandboxSshHost::NAME_PATTERN, $name)) {
            throw new SandboxException('Name: lowercase letters, digits and "-", up to 40 characters (e.g. "laptop", "build-vm").');
        }
        if (SandboxSshHost::query()->where('name', $name)->exists()) {
            throw new SandboxException("ssh:{$name} already exists.");
        }
        if ($username === 'root') {
            throw new SandboxException('DepthNet does not run agents as root. Create a dedicated account on the host and use it.');
        }
        if (!preg_match(SandboxSshHost::USER_PATTERN, $username)) {
            throw new SandboxException("Unusual user name '{$username}': lowercase letters, digits, '_', '.', '-'.");
        }
        $this->assertHost($host, $port);
        if ($hostKeys === []) {
            throw new SandboxException('No host key to pin.');
        }

        $pair = $this->keys->generateKeyPair("depthnet-sandbox-{$name}");

        return SandboxSshHost::create([
            'name'        => $name,
            'description' => $description !== null && trim($description) !== '' ? trim($description) : null,
            'host'        => $host,
            'port'        => $port,
            'username'    => $username,
            'private_key' => $pair['private'],
            'public_key'  => $pair['public'],
            'host_keys'   => implode("\n", $hostKeys),
            'enabled'     => true,
        ]);
    }

    /** @param string[] $hostKeys */
    public function repin(SandboxSshHost $host, array $hostKeys): void
    {
        $host->forceFill(['host_keys' => implode("\n", $hostKeys)])->save();
        $this->ssh->stopSandbox($host->sandboxId()); // a kept-open connection was made under the old pin
    }

    public function setEnabled(SandboxSshHost $host, bool $on): void
    {
        $host->forceFill(['enabled' => $on])->save();
        if (!$on) {
            $this->ssh->stopSandbox($host->sandboxId());
        }
    }

    public function forget(SandboxSshHost $host): void
    {
        try {
            $this->ssh->forget($host->sandboxId());
        } catch (\Throwable) {
            // nothing open, nothing on disk — fine
        }
        $host->delete();
    }

    /** @return array<string,string> */
    public function pinnedFingerprints(SandboxSshHost $host): array
    {
        return $this->keys->fingerprints(preg_split('/\R/', trim($host->host_keys)) ?: []);
    }

    /**
     * Commands an admin runs on the host to give DepthNet its account. Shown,
     * never run: DepthNet doesn't sudo on other people's machines.
     *
     * @return string[]
     */
    public function setupCommands(SandboxSshHost $h): array
    {
        $u = $h->username;

        return [
            "sudo adduser --disabled-password --gecos '' {$u}",
            "sudo -u {$u} sh -c 'mkdir -p ~/.ssh && chmod 700 ~/.ssh && touch ~/.ssh/authorized_keys && chmod 600 ~/.ssh/authorized_keys'",
            "echo 'restrict {$h->public_key}' | sudo -u {$u} tee -a ~{$u}/.ssh/authorized_keys >/dev/null",
            'sudo apt install tmux python3 git',
        ];
    }

    /**
     * Install commands for what a check found missing.
     *
     * @return string[]
     */
    public function installHints(array $check): array
    {
        $missing = array_column(array_filter($check['items'] ?? [], fn ($i) => !$i['ok']), 'key');
        $hints   = [];

        $pkgs = array_values(array_filter(array_map(fn ($k) => match ($k) {
            'timeout'    => 'coreutils',
            'lsp_runner' => null,
            default      => $k,
        }, $missing)));
        if ($pkgs) {
            $hints[] = 'sudo apt install ' . implode(' ', $pkgs);
        }
        if (in_array('lsp_runner', $missing, true)) {
            $hints[] = 'sudo git clone --depth 1 https://github.com/rnr1721/lsp-runner.git /opt/lsp-runner'
                . " && printf '#!/bin/bash\\nexec python3 /opt/lsp-runner/lsp_runner.py \"\$@\"\\n' | sudo tee /usr/local/bin/lsp-runner >/dev/null"
                . ' && sudo chmod 755 /usr/local/bin/lsp-runner';
        }

        return $hints;
    }

    public function find(string $name): SandboxSshHost
    {
        $name = str_starts_with($name, SandboxSshHost::ID_PREFIX) ? substr($name, strlen(SandboxSshHost::ID_PREFIX)) : $name;

        return SandboxSshHost::query()->where('name', $name)->first()
            ?? throw new SandboxException("No SSH sandbox named '{$name}'.");
    }

    /** What the UI may see about a host — never the private key. */
    public function present(SandboxSshHost $h): array
    {
        return [
            'id'            => $h->sandboxId(),
            'name'          => $h->name,
            'description'   => $h->description,
            'host'          => $h->host,
            'port'          => $h->port,
            'username'      => $h->username,
            'target'        => $h->target(),
            'enabled'       => $h->enabled,
            'public_key'    => $h->public_key,
            'fingerprints'  => $this->pinnedFingerprints($h),
            'last_check'    => $h->last_check,
            'last_check_at' => $h->last_check_at?->toIso8601String(),
        ];
    }

    private function assertHost(string $host, int $port): void
    {
        if (!preg_match(SandboxSshHost::HOST_PATTERN, $host)) {
            throw new SandboxException("Invalid host '{$host}'.");
        }
        if ($port < 1 || $port > 65535) {
            throw new SandboxException("Invalid port {$port}.");
        }
    }
}
