<?php

namespace App\Console\Commands;

use App\Exceptions\Sandbox\SandboxException;
use App\Models\SandboxSshHost;
use App\Services\Sandbox\SshSandboxManager;
use App\Services\Sandbox\Ssh\SshKeyTools;
use Illuminate\Console\Command;

/**
 * Register and look after SSH sandboxes until the hypervisor UI does it.
 */
class SandboxSshCommand extends Command
{
    protected $signature = 'sandbox:ssh
        {action : list | add | check | pubkey | pin | enable | disable | remove}
        {name? : sandbox name (the part after "ssh:")}
        {target? : user@host[:port] — for add}
        {--description= : what this machine is, for add}
        {--fingerprint= : SHA256:… host key fingerprint to trust without asking}
        {--yes : trust the scanned host key without asking (only on a network you trust)}';

    protected $description = 'Manage SSH hosts used as sandboxes';

    public function handle(SshKeyTools $keys, SshSandboxManager $ssh): int
    {
        try {
            return match ($this->argument('action')) {
                'list'    => $this->list(),
                'add'     => $this->add($keys),
                'check'   => $this->check($ssh),
                'pubkey'  => $this->pubkey(),
                'pin'     => $this->pin($keys, $ssh),
                'enable'  => $this->toggle(true),
                'disable' => $this->toggle(false, $ssh),
                'remove'  => $this->remove($ssh),
                default   => $this->fail('Unknown action. Use: list, add, check, pubkey, pin, enable, disable, remove'),
            };
        } catch (SandboxException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }

    private function list(): int
    {
        $hosts = SandboxSshHost::query()->orderBy('name')->get();
        if ($hosts->isEmpty()) {
            $this->line('No SSH sandboxes. Add one: php artisan sandbox:ssh add <name> <user@host[:port]>');

            return self::SUCCESS;
        }

        $this->table(
            ['Id', 'Target', 'Enabled', 'Last check', 'Description'],
            $hosts->map(fn (SandboxSshHost $h) => [
                $h->sandboxId(),
                $h->target(),
                $h->enabled ? 'yes' : 'no',
                $h->last_check_at
                    ? ($h->last_check['ok'] ?? false ? 'ok' : 'failed') . ' ' . $h->last_check_at->diffForHumans()
                    : 'never',
                (string) $h->description,
            ])->all()
        );

        if (!config('sandbox.backends.ssh.enabled')) {
            $this->warn('SANDBOX_SSH_ENABLED is off: agents won\'t see these until it is set to true.');
        }

        return self::SUCCESS;
    }

    private function add(SshKeyTools $keys): int
    {
        $name = (string) $this->argument('name');
        if (!preg_match(SandboxSshHost::NAME_PATTERN, $name)) {
            return $this->fail('Name: lowercase letters, digits and "-", up to 40 characters (e.g. "laptop", "build-vm").');
        }
        if (SandboxSshHost::query()->where('name', $name)->exists()) {
            return $this->fail("ssh:{$name} already exists.");
        }

        [$user, $host, $port] = $this->parseTarget((string) $this->argument('target'));

        if ($user === 'root') {
            return $this->fail('DepthNet does not run agents as root. Create a dedicated account on the host and use it.');
        }

        $this->line("Scanning host keys of {$host}:{$port}…");
        $hostKeys = $keys->scanHostKeys($host, $port);
        if (!$this->confirmHostKeys($keys, $hostKeys)) {
            return $this->fail('Host key not trusted; nothing saved.');
        }

        $pair = $keys->generateKeyPair("depthnet-sandbox-{$name}");

        $record = SandboxSshHost::create([
            'name'        => $name,
            'description' => $this->option('description'),
            'host'        => $host,
            'port'        => $port,
            'username'    => $user,
            'private_key' => $pair['private'],
            'public_key'  => $pair['public'],
            'host_keys'   => implode("\n", $hostKeys),
            'enabled'     => true,
        ]);

        $this->info("Added {$record->sandboxId()} ({$record->target()}).");
        $this->newLine();
        $this->installInstructions($record);

        return self::SUCCESS;
    }

    private function check(SshSandboxManager $ssh): int
    {
        $host = $this->host();
        $res  = $ssh->check($host->sandboxId());

        if ($res['account']) {
            $a = $res['account'];
            $this->line("Account: {$a['user']} (uid {$a['uid']}), home {$a['home']}" . ($a['sudo'] ? ', HAS passwordless sudo' : ''));
        }
        foreach ($res['items'] as $item) {
            $mark = $item['ok'] ? '<info>✓</info>' : ($item['required'] ? '<error>✗</error>' : '<comment>–</comment>');
            $this->line("  {$mark} {$item['label']}" . ($item['required'] ? '' : ' (recommended)'));
        }

        if (!empty($res['account']['sudo'])) {
            $this->warn('This account can sudo without a password: the agent effectively has root on that machine.');
        }

        $missing = array_filter($res['items'], fn ($i) => !$i['ok']);
        if ($missing) {
            $pkgs = array_map(fn ($i) => match ($i['key']) {
                'timeout' => 'coreutils',
                'lsp_runner' => null,
                default => $i['key'],
            }, $missing);
            $pkgs = array_filter($pkgs);
            if ($pkgs) {
                $this->line('Install on the host (Debian/Ubuntu): sudo apt install ' . implode(' ', $pkgs));
            }
            if (in_array('lsp_runner', array_column($missing, 'key'), true)) {
                $this->line('lsp-runner: sudo git clone --depth 1 https://github.com/rnr1721/lsp-runner.git /opt/lsp-runner'
                    . " && printf '#!/bin/bash\\nexec python3 /opt/lsp-runner/lsp_runner.py \"\$@\"\\n' | sudo tee /usr/local/bin/lsp-runner >/dev/null"
                    . ' && sudo chmod 755 /usr/local/bin/lsp-runner');
            }
        }

        if ($res['ok']) {
            $this->info("{$host->sandboxId()} is ready.");

            return self::SUCCESS;
        }

        $this->error((string) $res['error']);
        if (str_contains((string) $res['error'], 'Permission denied')) {
            $this->newLine();
            $this->installInstructions($host);
        }

        return self::FAILURE;
    }

    private function pubkey(): int
    {
        $this->line($this->host()->public_key);

        return self::SUCCESS;
    }

    /** Re-pin after a legitimate host key change (reinstall, new VM). */
    private function pin(SshKeyTools $keys, SshSandboxManager $ssh): int
    {
        $host = $this->host();

        $this->line('Pinned now:');
        foreach ($keys->fingerprints(preg_split('/\R/', trim($host->host_keys)) ?: []) as $type => $fp) {
            $this->line("  {$type}  {$fp}");
        }

        $this->line("Scanning {$host->host}:{$host->port}…");
        $scanned = $keys->scanHostKeys($host->host, $host->port);
        if (!$this->confirmHostKeys($keys, $scanned)) {
            return $this->fail('Kept the old pin.');
        }

        $host->forceFill(['host_keys' => implode("\n", $scanned)])->save();
        $ssh->stopSandbox($host->sandboxId()); // a kept-open connection was made under the old pin
        $this->info("Re-pinned {$host->sandboxId()}.");

        return self::SUCCESS;
    }

    private function toggle(bool $on, ?SshSandboxManager $ssh = null): int
    {
        $host = $this->host();
        $host->forceFill(['enabled' => $on])->save();
        if (!$on && $ssh) {
            $ssh->stopSandbox($host->sandboxId());
        }
        $this->info($host->sandboxId() . ($on ? ' enabled.' : ' disabled.'));

        return self::SUCCESS;
    }

    private function remove(SshSandboxManager $ssh): int
    {
        $host = $this->host();
        if (!$this->confirm("Forget {$host->sandboxId()}? Nothing on the machine is touched; remove DepthNet's key from its authorized_keys yourself.", false)) {
            return self::FAILURE;
        }

        try {
            $ssh->forget($host->sandboxId());
        } catch (\Throwable) {
            // nothing open, nothing on disk — fine
        }
        $host->delete();
        $this->info('Removed. Key to delete from the host\'s ~/.ssh/authorized_keys: ' . $host->public_key);

        return self::SUCCESS;
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    private function host(): SandboxSshHost
    {
        $name = (string) $this->argument('name');
        $name = str_starts_with($name, SandboxSshHost::ID_PREFIX) ? substr($name, strlen(SandboxSshHost::ID_PREFIX)) : $name;

        return SandboxSshHost::query()->where('name', $name)->first()
            ?? throw new SandboxException("No SSH sandbox named '{$name}'. See: php artisan sandbox:ssh list");
    }

    /** @return array{0:string,1:string,2:int} */
    private function parseTarget(string $target): array
    {
        if (!preg_match('/^([^@\s]+)@(\[[0-9A-Fa-f:.]+\]|[^:\s\[\]]+)(?::(\d{1,5}))?$/', $target, $m)) {
            throw new SandboxException('Target: user@host or user@host:port (IPv6: user@[::1]:22).');
        }

        $user = $m[1];
        $host = trim($m[2], '[]');
        $port = isset($m[3]) && $m[3] !== '' ? (int) $m[3] : 22;

        if (!preg_match(SandboxSshHost::USER_PATTERN, $user)) {
            throw new SandboxException("Unusual user name '{$user}': lowercase letters, digits, '_', '.', '-'.");
        }
        if (!preg_match(SandboxSshHost::HOST_PATTERN, $host)) {
            throw new SandboxException("Invalid host '{$host}'.");
        }
        if ($port < 1 || $port > 65535) {
            throw new SandboxException("Invalid port {$port}.");
        }

        return [$user, $host, $port];
    }

    /** @param string[] $hostKeys */
    private function confirmHostKeys(SshKeyTools $keys, array $hostKeys): bool
    {
        $fps = $keys->fingerprints($hostKeys);

        $this->line('Host key fingerprints:');
        foreach ($fps as $type => $fp) {
            $this->line("  {$type}  {$fp}");
        }

        if ($want = $this->option('fingerprint')) {
            if (in_array($want, $fps, true)) {
                return true;
            }
            $this->error("None of them is {$want}.");

            return false;
        }
        if ($this->option('yes')) {
            return true;
        }

        $this->line('Compare on the machine itself: for f in /etc/ssh/ssh_host_*_key.pub; do ssh-keygen -lf "$f"; done');

        return $this->confirm('Do they match? Trust this host?', false);
    }

    private function installInstructions(SandboxSshHost $h): void
    {
        $u = $h->username;
        $this->line("On {$h->host}, as an admin, give DepthNet its own account (skip adduser if '{$u}' exists):");
        $this->line("  sudo adduser --disabled-password --gecos '' {$u}");
        $this->line("  sudo -u {$u} sh -c 'mkdir -p ~/.ssh && chmod 700 ~/.ssh && touch ~/.ssh/authorized_keys && chmod 600 ~/.ssh/authorized_keys'");
        $this->line("  echo 'restrict {$h->public_key}' | sudo -u {$u} tee -a ~{$u}/.ssh/authorized_keys >/dev/null");
        $this->line('  sudo apt install tmux python3 git        # recommended');
        $this->line("Don't add that account to sudo. Then: php artisan sandbox:ssh check {$h->name}");
        if (!config('sandbox.backends.ssh.enabled')) {
            $this->warn('Set SANDBOX_SSH_ENABLED=true in .env so agents can use it.');
        }
    }
}
