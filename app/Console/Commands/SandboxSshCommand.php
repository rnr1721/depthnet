<?php

namespace App\Console\Commands;

use App\Exceptions\Sandbox\SandboxException;
use App\Models\SandboxSshHost;
use App\Services\Sandbox\Ssh\SshHostService;
use App\Services\Sandbox\SshSandboxManager;
use Illuminate\Console\Command;

/**
 * SSH sandboxes from the console — the same operations as the hypervisor UI.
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

    public function handle(SshHostService $hosts, SshSandboxManager $ssh): int
    {
        try {
            return match ($this->argument('action')) {
                'list'    => $this->list(),
                'add'     => $this->add($hosts),
                'check'   => $this->check($hosts, $ssh),
                'pubkey'  => $this->pubkey($hosts),
                'pin'     => $this->pin($hosts),
                'enable'  => $this->toggle($hosts, true),
                'disable' => $this->toggle($hosts, false),
                'remove'  => $this->remove($hosts),
                default   => $this->fail('Unknown action. Use: list, add, check, pubkey, pin, enable, disable, remove'),
            };
        } catch (SandboxException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }

    private function list(): int
    {
        $all = SandboxSshHost::query()->orderBy('name')->get();
        if ($all->isEmpty()) {
            $this->line('No SSH sandboxes. Add one: php artisan sandbox:ssh add <name> <user@host[:port]>');

            return self::SUCCESS;
        }

        $this->table(
            ['Id', 'Target', 'Enabled', 'Last check', 'Description'],
            $all->map(fn (SandboxSshHost $h) => [
                $h->sandboxId(),
                $h->target(),
                $h->enabled ? 'yes' : 'no',
                $h->last_check_at
                    ? (($h->last_check['ok'] ?? false) ? 'ok' : 'failed') . ' ' . $h->last_check_at->diffForHumans()
                    : 'never',
                (string) $h->description,
            ])->all()
        );
        $this->warnIfOff();

        return self::SUCCESS;
    }

    private function add(SshHostService $hosts): int
    {
        [$user, $host, $port] = $this->parseTarget((string) $this->argument('target'));

        $this->line("Scanning host keys of {$host}:{$port}…");
        $scan = $hosts->scan($host, $port);
        if (!$this->confirmFingerprints($scan['fingerprints'])) {
            return $this->fail('Host key not trusted; nothing saved.');
        }

        $record = $hosts->register(
            (string) $this->argument('name'),
            $user,
            $host,
            $port,
            $hosts->scannedKeys($scan['token'], $host, $port),
            $this->option('description'),
        );

        $this->info("Added {$record->sandboxId()} ({$record->target()}).");
        $this->newLine();
        $this->setup($hosts, $record);

        return self::SUCCESS;
    }

    private function check(SshHostService $hosts, SshSandboxManager $ssh): int
    {
        $host = $hosts->find((string) $this->argument('name'));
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
        foreach ($hosts->installHints($res) as $hint) {
            $this->line("Install on the host: {$hint}");
        }

        if ($res['ok']) {
            $this->info("{$host->sandboxId()} is ready.");

            return self::SUCCESS;
        }

        $this->error((string) $res['error']);
        if (str_contains((string) $res['error'], 'Permission denied')) {
            $this->newLine();
            $this->setup($hosts, $host);
        }

        return self::FAILURE;
    }

    private function pubkey(SshHostService $hosts): int
    {
        $this->line($hosts->find((string) $this->argument('name'))->public_key);

        return self::SUCCESS;
    }

    /** Re-pin after a legitimate host key change (reinstall, new VM). */
    private function pin(SshHostService $hosts): int
    {
        $host = $hosts->find((string) $this->argument('name'));

        $this->line('Pinned now:');
        foreach ($hosts->pinnedFingerprints($host) as $type => $fp) {
            $this->line("  {$type}  {$fp}");
        }

        $this->line("Scanning {$host->host}:{$host->port}…");
        $scan = $hosts->scan($host->host, $host->port);
        if (!$this->confirmFingerprints($scan['fingerprints'])) {
            return $this->fail('Kept the old pin.');
        }

        $hosts->repin($host, $hosts->scannedKeys($scan['token'], $host->host, $host->port));
        $this->info("Re-pinned {$host->sandboxId()}.");

        return self::SUCCESS;
    }

    private function toggle(SshHostService $hosts, bool $on): int
    {
        $host = $hosts->find((string) $this->argument('name'));
        $hosts->setEnabled($host, $on);
        $this->info($host->sandboxId() . ($on ? ' enabled.' : ' disabled.'));

        return self::SUCCESS;
    }

    private function remove(SshHostService $hosts): int
    {
        $host = $hosts->find((string) $this->argument('name'));
        if (!$this->confirm("Forget {$host->sandboxId()}? Nothing on the machine is touched; remove DepthNet's key from its authorized_keys yourself.", false)) {
            return self::FAILURE;
        }

        $hosts->forget($host);
        $this->info('Removed. Key to delete from the host\'s ~/.ssh/authorized_keys: ' . $host->public_key);

        return self::SUCCESS;
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    /** @return array{0:string,1:string,2:int} */
    private function parseTarget(string $target): array
    {
        if (!preg_match('/^([^@\s]+)@(\[[0-9A-Fa-f:.]+\]|[^:\s\[\]]+)(?::(\d{1,5}))?$/', $target, $m)) {
            throw new SandboxException('Target: user@host or user@host:port (IPv6: user@[::1]:22).');
        }

        return [$m[1], trim($m[2], '[]'), isset($m[3]) && $m[3] !== '' ? (int) $m[3] : 22];
    }

    /** @param array<string,string> $fps */
    private function confirmFingerprints(array $fps): bool
    {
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

    private function setup(SshHostService $hosts, SandboxSshHost $h): void
    {
        $this->line("On {$h->host}, as an admin, give DepthNet its own account (skip adduser if '{$h->username}' exists):");
        foreach ($hosts->setupCommands($h) as $cmd) {
            $this->line("  {$cmd}");
        }
        $this->line("Don't add that account to sudo. Then: php artisan sandbox:ssh check {$h->name}");
        $this->warnIfOff();
    }

    private function warnIfOff(): void
    {
        if (!config('sandbox.backends.ssh.enabled')) {
            $this->warn('SANDBOX_SSH_ENABLED is off: set it to true in .env so agents can use these hosts.');
        }
    }
}
