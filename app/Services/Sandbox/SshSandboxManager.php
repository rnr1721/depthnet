<?php

declare(strict_types=1);

namespace App\Services\Sandbox;

use App\Contracts\Sandbox\SandboxBackendInterface;
use App\Exceptions\Sandbox\SandboxException;
use App\Exceptions\Sandbox\SandboxNotFoundException;
use App\Exceptions\Sandbox\SandboxTimeoutException;
use App\Models\SandboxSshHost;
use App\Services\Sandbox\DTO\ExecutionResult;
use App\Services\Sandbox\DTO\SandboxBackendInfo;
use App\Services\Sandbox\DTO\SandboxInstance;
use App\Services\Sandbox\Ssh\SshConnector;
use App\Services\Sandbox\Support\EnvironmentProbe;
use App\Services\Sandbox\Support\LocalTreeCopy;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * Sandboxes that are machines reached over SSH: a VM, a spare box, a
 * colleague's workstation with a dedicated account. Ids are "ssh:<name>".
 *
 * The machine is not DepthNet's: it is registered, not created, and never
 * reset or destroyed from here. Every command runs as the one account the
 * host was registered with — never root, and the $user argument callers pass
 * (sandbox-user, root) cannot change that.
 */
class SshSandboxManager implements SandboxBackendInterface
{
    use LocalTreeCopy;

    public const KEY = 'ssh';

    /** Above this, a directory is too big to push through one ssh pipe. */
    private const MAX_PUT_BYTES = 200 * 1024 * 1024;

    public function __construct(
        protected ConfigRepository $config,
        protected LoggerInterface $logger,
        protected SshConnector $connector,
    ) {
    }

    // ── Identity ─────────────────────────────────────────────────────────────

    public function key(): string
    {
        return self::KEY;
    }

    public function isEnabled(): bool
    {
        return (bool) $this->config->get('sandbox.backends.ssh.enabled', false);
    }

    public function ownsSandbox(string $sandboxId): bool
    {
        return str_starts_with($sandboxId, SandboxSshHost::ID_PREFIX);
    }

    public function info(): SandboxBackendInfo
    {
        return new SandboxBackendInfo(
            key: self::KEY,
            name: 'SSH host',
            description: 'An existing machine reached over SSH — a VM, a spare server, a workstation — '
                . 'used as the agent\'s sandbox through one dedicated account. For teams that already '
                . 'have machines and don\'t want Docker on the DepthNet host.',
            isolation: SandboxBackendInfo::ISOLATION_USER,
            securityNotes: [
                'pros'  => [
                    'Runs off the DepthNet host: the agent never touches DepthNet\'s files, keys or database.',
                    'Uses machines you already have; nothing to install but the account and its tools.',
                    'Host key pinned when added: a replaced or spoofed host refuses to connect.',
                    'DepthNet\'s own key per host, stored encrypted; no passwords, no agent forwarding.',
                ],
                'cons'  => [
                    'Isolation is only the Unix account: whatever that user can read, the agent can read.',
                    'No reset or snapshots: what the agent changes stays changed.',
                    'No memory or CPU limits unless the machine sets them for the account.',
                ],
                'watch' => [
                    'Use a dedicated account, never your own and never root; DepthNet refuses root.',
                    'Give that account no sudo, and no access to other users\' homes (chmod 700 on them).',
                    'Keep the host on a LAN or VPN; an agent with a shell can reach whatever the host reaches.',
                    'Anything in the account\'s home (tokens, cookies, keys) is readable by the agent.',
                ],
            ],
            requirements: [
                'required'    => ['bash', 'timeout (coreutils)', 'tar', 'a non-root account with DepthNet\'s key in ~/.ssh/authorized_keys'],
                'recommended' => ['tmux (terminal)', 'python3 (skills, lsp-runner)', 'git', 'lsp-runner (code intelligence)'],
            ],
        );
    }

    // ── Lifecycle: the machine isn't ours ────────────────────────────────────

    public function createSandbox(?string $type = null, ?string $name = null, ?string $ports = null): SandboxInstance
    {
        throw new SandboxException(
            'SSH sandboxes are machines you register, not ones DepthNet creates: '
            . 'php artisan sandbox:ssh add <name> <user@host[:port]>'
        );
    }

    /** "Start" = make sure the host answers. */
    public function startSandbox(string $sandboxId): bool
    {
        $host = $this->host($sandboxId);
        $res  = $this->connector->connection($host)->run('true', 20);

        return $res['exit_code'] === 0;
    }

    /** "Stop" = drop the kept-open connection. The machine keeps running. */
    public function stopSandbox(string $sandboxId, ?int $timeout = null): bool
    {
        $this->connector->connection($this->host($sandboxId))->close();

        return true;
    }

    /** Before a host is unregistered: no open connection, no key left on disk. */
    public function forget(string $sandboxId): void
    {
        $this->connector->connection($this->host($sandboxId))->forget();
    }

    public function resetSandbox(string $sandboxId, ?string $type = null): SandboxInstance
    {
        $this->host($sandboxId);

        throw new SandboxException(
            "An SSH sandbox can't be reset: it is a real machine, not a container. Clean it up on the host itself.",
            0,
            null,
            $sandboxId,
        );
    }

    public function destroySandbox(string $sandboxId): bool
    {
        $this->host($sandboxId);

        throw new SandboxException(
            'DepthNet never deletes anything on an SSH host. To stop using it: php artisan sandbox:ssh remove '
            . SandboxSshHost::nameFromId($sandboxId),
            0,
            null,
            $sandboxId,
        );
    }

    /** Never touches SSH hosts. */
    public function cleanupAll(): int
    {
        return 0;
    }

    // ── Listing ──────────────────────────────────────────────────────────────

    public function getSandbox(string $sandboxId): ?SandboxInstance
    {
        $name = SandboxSshHost::nameFromId($sandboxId);
        $host = $name !== null ? SandboxSshHost::query()->where('name', $name)->first() : null;

        return $host ? $this->instance($host) : null;
    }

    public function listSandboxes(bool $includeAll = false): array
    {
        $query = SandboxSshHost::query()->orderBy('name');
        if (!$includeAll) {
            $query->where('enabled', true);
        }

        return $query->get()->map(fn (SandboxSshHost $h) => $this->instance($h))->all();
    }

    public function sandboxExists(string $sandboxId): bool
    {
        $name = SandboxSshHost::nameFromId($sandboxId);

        return $name !== null && SandboxSshHost::query()->where('name', $name)->exists();
    }

    public function getSandboxTypes(?string $path = null): array
    {
        return [];
    }

    public function getStats(array $currentList = []): array
    {
        $list    = $currentList ?: $this->listSandboxes(true);
        $running = count(array_filter($list, fn (SandboxInstance $s) => $s->status === 'running'));

        return ['total' => count($list), 'running' => $running, 'stopped' => count($list) - $running];
    }

    public function getCurrentContainer(): ?string
    {
        return null;
    }

    // ── Commands ─────────────────────────────────────────────────────────────

    /**
     * $user is not honoured: an SSH sandbox has exactly one account. Callers
     * asking for root (package installs) get the account's own permissions and
     * the ordinary "permission denied" if that's not enough.
     */
    public function executeCommand(
        string $sandboxId,
        string $command,
        string $user = 'sandbox-user',
        ?int $timeout = null
    ): ExecutionResult {
        $host    = $this->host($sandboxId);
        $timeout = $timeout ?? (int) $this->config->get('sandbox.sandbox.default_timeout', 30);

        if (!$host->enabled) {
            throw new SandboxException("SSH sandbox '{$host->name}' is disabled", 0, null, $sandboxId);
        }
        if ((int) ($host->last_check['account']['uid'] ?? -1) === 0) {
            throw new SandboxException(
                "SSH sandbox '{$host->name}' logs in as root; DepthNet does not run agents as root.",
                0,
                null,
                $sandboxId,
            );
        }

        $remote = sprintf('timeout -k 5 %d bash -c %s', max(1, $timeout), escapeshellarg($command));
        $start  = microtime(true);

        try {
            $res = $this->connector->connection($host)->run($remote, $timeout + 20);
        } catch (ProcessTimedOutException) {
            throw new SandboxTimeoutException('command execution', $timeout, $sandboxId);
        }

        if ($res['exit_code'] === 124) {
            throw new SandboxTimeoutException('command execution', $timeout, $sandboxId);
        }

        return new ExecutionResult(
            output: $res['output'],
            error: $res['error'],
            exitCode: $res['exit_code'],
            executionTime: microtime(true) - $start,
            timedOut: false,
        );
    }

    // ── Files & environment ──────────────────────────────────────────────────

    public function getHomeDirectory(string $sandboxId): string
    {
        $host = $this->host($sandboxId);

        if ($host->home) {
            return $host->home;
        }

        try {
            $res  = $this->connector->connection($host)->run('printf %s "$HOME"', 20);
            $home = trim($res['output']);
            if ($res['exit_code'] === 0 && str_starts_with($home, '/')) {
                $host->forceFill(['home' => rtrim($home, '/') ?: '/'])->save();

                return $host->home;
            }
        } catch (\Throwable $e) {
            $this->logger->warning('SSH sandbox: cannot read $HOME', ['sandbox' => $sandboxId, 'error' => $e->getMessage()]);
        }

        return '/home/' . $host->username;
    }

    /**
     * The tree goes through one ssh pipe as a tar stream and is swapped into
     * place on the host, so a reader there sees the old or the new tree.
     */
    public function putDirectory(string $sandboxId, string $localDir, string $remotePath, array $excludeNames = []): void
    {
        $host     = $this->host($sandboxId);
        $localDir = rtrim($localDir, '/');
        $rel      = EnvironmentProbe::relativePath($remotePath, $sandboxId);

        if (!is_dir($localDir)) {
            throw new SandboxException("Source directory not found: {$localDir}", 0, null, $sandboxId);
        }

        // Stage locally with the same rules as the Docker backend (no symlinks,
        // excluded names dropped, exec bit kept), then tar the stage.
        $stage = sys_get_temp_dir() . '/depthnet-put-' . bin2hex(random_bytes(6));
        try {
            $this->copyTree($localDir, $stage, array_flip($excludeNames));

            $tar = new Process(['tar', '-C', $stage, '-cf', '-', '.'], null, null, null, 120.0);
            $tar->run();
            if (!$tar->isSuccessful()) {
                throw new SandboxException('tar failed: ' . trim($tar->getErrorOutput()), 0, null, $sandboxId);
            }
            $stream = $tar->getOutput();
        } finally {
            $this->removeTree($stage);
        }

        if (strlen($stream) > self::MAX_PUT_BYTES) {
            throw new SandboxException("Directory too large to deliver over SSH: {$localDir}", 0, null, $sandboxId);
        }

        $target = escapeshellarg($rel);
        $script = <<<SH
set -e
cd "\$HOME"
target={$target}
parent=\$(dirname "\$target"); base=\$(basename "\$target")
mkdir -p "\$parent"
tmp=\$(mktemp -d "\$parent/.\$base.tmp-XXXXXX")
old="\$parent/.\$base.old-\$\$"
trap 'rm -rf "\$tmp" "\$old"' EXIT
tar -xf - -C "\$tmp" --no-same-owner
chmod 755 "\$tmp"
if [ -e "\$target" ] || [ -L "\$target" ]; then mv "\$target" "\$old"; fi
mv "\$tmp" "\$target"
SH;

        $res = $this->connector->connection($host)->run('bash -c ' . escapeshellarg($script), 300, $stream);
        if ($res['exit_code'] !== 0) {
            throw new SandboxException(
                "Delivering {$rel} to {$host->name} failed: " . trim($res['error'] ?: $res['output']),
                0,
                null,
                $sandboxId,
            );
        }

        $this->logger->info('Directory delivered to SSH sandbox', ['sandbox_id' => $sandboxId, 'remote' => $rel]);
    }

    public function pathExists(string $sandboxId, string $remotePath): bool
    {
        try {
            $rel = EnvironmentProbe::relativePath($remotePath, $sandboxId);
            $res = $this->connector->connection($this->host($sandboxId))
                ->run('test -e "$HOME"/' . escapeshellarg($rel) . ' && echo yes', 20);

            return trim($res['output']) === 'yes';
        } catch (\Throwable) {
            return false;
        }
    }

    public function putFile(string $sandboxId, string $localFile, string $remotePath): void
    {
        $host = $this->host($sandboxId);
        $rel  = EnvironmentProbe::relativePath($remotePath, $sandboxId);

        if (!is_file($localFile) || ($in = @fopen($localFile, 'rb')) === false) {
            throw new SandboxException("Source file not found: {$localFile}", 0, null, $sandboxId);
        }
        if (filesize($localFile) > self::MAX_PUT_BYTES) {
            fclose($in);
            throw new SandboxException('File too large to deliver over SSH', 0, null, $sandboxId);
        }

        $script = 'set -e; cd "$HOME"; t=' . escapeshellarg($rel) . '; d=$(dirname "$t"); mkdir -p "$d"; '
            . 'tmp=$(mktemp "$d/.$(basename "$t").tmp-XXXXXX"); trap \'rm -f "$tmp"\' EXIT; '
            . 'cat > "$tmp"; chmod 644 "$tmp"; mv -f "$tmp" "$t"';

        try {
            $res = $this->connector->connection($host)->run('bash -c ' . escapeshellarg($script), 600, $in);
        } finally {
            if (is_resource($in)) {
                fclose($in);
            }
        }

        if ($res['exit_code'] !== 0) {
            throw new SandboxException("Writing {$rel} on {$host->name} failed: " . trim($res['error']), 0, null, $sandboxId);
        }
    }

    public function fetchFile(string $sandboxId, string $remotePath, string $localFile): void
    {
        $host = $this->host($sandboxId);
        $rel  = EnvironmentProbe::relativePath($remotePath, $sandboxId);

        $script = 'cd "$HOME" && f=' . escapeshellarg($rel) . ' && [ -f "$f" ] && '
            . '[ "$(wc -c < "$f")" -le ' . self::MAX_PUT_BYTES . ' ] && cat "$f"';
        $res = $this->connector->connection($host)->run('bash -c ' . escapeshellarg($script), 600);

        if ($res['exit_code'] !== 0) {
            throw new SandboxException("Cannot read {$rel} on {$host->name}", 0, null, $sandboxId);
        }
        if (@file_put_contents($localFile, $res['output']) === false) {
            throw new SandboxException("Cannot write {$localFile}", 0, null, $sandboxId);
        }
    }

    public function deleteFile(string $sandboxId, string $remotePath): bool
    {
        $rel = EnvironmentProbe::relativePath($remotePath, $sandboxId);
        $res = $this->connector->connection($this->host($sandboxId))->run(
            'bash -c ' . escapeshellarg('cd "$HOME" && f=' . escapeshellarg($rel)
                . ' && if [ -d "$f" ] && [ ! -L "$f" ]; then exit 1; fi && rm -f -- "$f"'),
            30
        );

        return $res['exit_code'] === 0;
    }

    /** Nothing is mirrored locally: read with fetchFile(). */
    public function localPath(string $sandboxId, string $remotePath): ?string
    {
        return null;
    }

    public function probe(string $sandboxId): array
    {
        $result = $this->executeCommand($sandboxId, EnvironmentProbe::script(), 'sandbox-user', 20);
        if ($result->exitCode !== 0 && trim($result->output) === '') {
            throw new SandboxException('Probe failed: ' . trim($result->error), 0, null, $sandboxId);
        }

        return EnvironmentProbe::parse($result->output);
    }

    // ── Requirements check ───────────────────────────────────────────────────

    /** What check() looks for: key => [label, required]. */
    public const CHECKS = [
        'bash'       => ['bash', true],
        'timeout'    => ['timeout (coreutils)', true],
        'tar'        => ['tar', true],
        'tmux'       => ['tmux — terminal', false],
        'python3'    => ['python3 — skills, lsp-runner', false],
        'git'        => ['git', false],
        'lsp_runner' => ['lsp-runner — code intelligence', false],
    ];

    /**
     * Connect, refuse root, look for the tools. Plain sh, so a host without
     * bash still gets a readable answer. Saves the result on the host.
     *
     * @return array{ok:bool, error:?string, account:array, items:array<int, array{key:string,label:string,required:bool,ok:bool}>}
     */
    public function check(string $sandboxId): array
    {
        $host   = $this->host($sandboxId);
        $script = 'echo "uid=$(id -u)"; echo "user=$(id -un)"; echo "home=$HOME"; '
            . 'echo "sudo=$(sudo -n true >/dev/null 2>&1 && echo 1 || echo 0)"; '
            . 'for c in bash timeout tar tmux python3 git lsp-runner; do '
            . 'k=$(echo "$c" | tr - _); if command -v "$c" >/dev/null 2>&1; then echo "has_$k=1"; else echo "has_$k=0"; fi; done';

        $result = ['ok' => false, 'error' => null, 'account' => [], 'items' => []];

        try {
            $res = $this->connector->connection($host)->run('sh -c ' . escapeshellarg($script), 30);
            $kv  = EnvironmentProbe::parse($res['output']);

            if (!isset($kv['uid'])) {
                $result['error'] = 'Unexpected answer from the host: ' . trim($res['error'] ?: $res['output']);
            } else {
                $result['account'] = [
                    'user' => $kv['user'] ?? '',
                    'uid'  => (int) $kv['uid'],
                    'home' => $kv['home'] ?? '',
                    'sudo' => ($kv['sudo'] ?? '0') === '1',
                ];

                foreach (self::CHECKS as $key => [$label, $required]) {
                    $result['items'][] = [
                        'key'      => $key,
                        'label'    => $label,
                        'required' => $required,
                        'ok'       => ($kv["has_{$key}"] ?? '0') === '1',
                    ];
                }

                if ((int) $kv['uid'] === 0) {
                    $result['error'] = 'The account is root. DepthNet refuses to run agents as root: '
                        . 'create a dedicated user and register that instead.';
                } else {
                    $missing = array_column(array_filter($result['items'], fn ($i) => $i['required'] && !$i['ok']), 'label');
                    $result['ok'] = $missing === [];
                    if ($missing) {
                        $result['error'] = 'Missing on the host: ' . implode(', ', $missing);
                    }
                }

                if (str_starts_with($result['account']['home'], '/')) {
                    $host->home = rtrim($result['account']['home'], '/') ?: '/';
                }
            }
        } catch (SandboxException $e) {
            $result['error'] = $e->getMessage();
        } catch (ProcessTimedOutException) {
            $result['error'] = 'The host did not answer in time.';
        }

        $host->forceFill(['last_check' => $result, 'last_check_at' => now()])->save();

        return $result;
    }

    // ── Internals ────────────────────────────────────────────────────────────

    private function host(string $sandboxId): SandboxSshHost
    {
        $name = SandboxSshHost::nameFromId($sandboxId);
        $host = $name !== null ? SandboxSshHost::query()->where('name', $name)->first() : null;

        if (!$host) {
            throw new SandboxNotFoundException("Sandbox '{$sandboxId}' not found");
        }

        return $host;
    }

    private function instance(SandboxSshHost $host): SandboxInstance
    {
        $root = (int) ($host->last_check['account']['uid'] ?? -1) === 0;

        return new SandboxInstance(
            id: $host->sandboxId(),
            name: $host->name,
            type: self::KEY,
            status: $host->enabled && !$root ? 'running' : 'stopped',
            image: $host->target(),
            createdAt: \DateTimeImmutable::createFromInterface($host->created_at ?? now()),
            metadata: [
                'backend'     => self::KEY,
                'host'        => $host->host,
                'port'        => $host->port,
                'username'    => $host->username,
                'description' => $host->description,
                'enabled'     => $host->enabled,
                'last_check'  => $host->last_check,
                'ports'       => [],
            ],
        );
    }
}
