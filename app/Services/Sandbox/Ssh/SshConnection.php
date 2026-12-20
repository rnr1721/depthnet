<?php

declare(strict_types=1);

namespace App\Services\Sandbox\Ssh;

use App\Exceptions\Sandbox\SandboxException;
use App\Models\SandboxSshHost;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * Runs commands on one SSH host with the system ssh client.
 *
 * - Only the host key pinned when the host was added is accepted
 *   (StrictHostKeyChecking=yes, our own known_hosts, a per-host alias), so a
 *   changed or spoofed host refuses to connect instead of asking.
 * - Only DepthNet's own key for this host is offered: no agent, no ~/.ssh,
 *   no system ssh_config (-F /dev/null).
 * - One master connection per host is kept for a few minutes (ControlMaster),
 *   so an agent's stream of small commands doesn't pay a handshake each.
 *
 * The decrypted key and known_hosts live in a private runtime directory
 * (0700, files 0600) because ssh only reads keys from files.
 */
class SshConnection
{
    public function __construct(
        private readonly SandboxSshHost $host,
        private readonly string $runtimeDir,
        private readonly int $connectTimeout = 10,
        private readonly int $controlPersist = 300,
    ) {
    }

    /**
     * @param  string|resource|null $stdin  bytes or an open stream fed to the command
     * @return array{exit_code:int, output:string, error:string}
     * @throws SandboxException          when ssh itself cannot connect
     * @throws ProcessTimedOutException  when the local process outlives $timeout
     */
    public function run(string $remoteCommand, int $timeout, mixed $stdin = null): array
    {
        $process = new Process(
            [...$this->baseArgs(), '-T', '--', $this->destination(), $remoteCommand],
            null,
            ['SSH_AUTH_SOCK' => false, 'SSH_AGENT_PID' => false],
            $stdin,
            (float) max(1, $timeout),
        );
        $process->run();

        $exit  = (int) $process->getExitCode();
        $error = $process->getErrorOutput();

        if ($exit === 255 && self::isConnectionError($error)) {
            $reason = preg_match('/Host key verification failed|IDENTIFICATION HAS CHANGED/i', $error)
                ? "the host's key does not match the one pinned when it was added. If the machine was "
                    . "reinstalled, re-pin it (php artisan sandbox:ssh pin {$this->host->name}); otherwise "
                    . 'something else may be answering at that address'
                : self::firstLine($error);

            throw new SandboxException(
                "SSH connection to {$this->host->target()} failed: " . $reason,
                255,
                null,
                $this->host->sandboxId(),
            );
        }

        return ['exit_code' => $exit, 'output' => $process->getOutput(), 'error' => $error];
    }

    /** Drop the master connection (ssh -O exit); harmless when there is none. */
    public function close(): void
    {
        $process = new Process([...$this->baseArgs(), '-O', 'exit', '--', $this->destination()], null, null, null, 10.0);
        $process->run();
    }

    /** Close the master and delete this host's key and known_hosts copies. */
    public function forget(): void
    {
        $this->close();

        $dir = rtrim($this->runtimeDir, '/');
        foreach ([...(glob("{$dir}/key-{$this->host->name}-*") ?: []), "{$dir}/known_hosts-{$this->host->name}"] as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
    }

    private function destination(): string
    {
        // Validated on input too; checked again here because it lands in argv.
        if (!preg_match(SandboxSshHost::USER_PATTERN, $this->host->username)
            || !preg_match(SandboxSshHost::HOST_PATTERN, $this->host->host)) {
            throw new SandboxException("Invalid SSH target for {$this->host->name}", 0, null, $this->host->sandboxId());
        }

        return $this->host->username . '@' . $this->host->host;
    }

    /** @return string[] */
    private function baseArgs(): array
    {
        $dir = $this->ensureRuntimeDir();

        return [
            'ssh',
            '-F', '/dev/null',
            '-i', $this->keyFile($dir),
            '-p', (string) $this->host->port,
            '-o', 'IdentitiesOnly=yes',
            '-o', 'IdentityAgent=none',
            '-o', 'BatchMode=yes',
            '-o', 'PasswordAuthentication=no',
            '-o', 'KbdInteractiveAuthentication=no',
            '-o', 'StrictHostKeyChecking=yes',
            '-o', 'UserKnownHostsFile=' . $this->knownHostsFile($dir),
            '-o', 'GlobalKnownHostsFile=/dev/null',
            '-o', 'HostKeyAlias=' . $this->alias(),
            '-o', 'UpdateHostKeys=no',
            '-o', 'ConnectTimeout=' . $this->connectTimeout,
            '-o', 'ServerAliveInterval=15',
            '-o', 'ServerAliveCountMax=3',
            '-o', 'ControlMaster=auto',
            '-o', 'ControlPath=' . $dir . '/cm-%C',
            '-o', 'ControlPersist=' . $this->controlPersist,
            '-o', 'ForwardAgent=no',
            '-o', 'ForwardX11=no',
            '-o', 'ClearAllForwardings=yes',
            '-o', 'LogLevel=ERROR',
        ];
    }

    private function alias(): string
    {
        return 'depthnet-sandbox-' . $this->host->name;
    }

    private function ensureRuntimeDir(): string
    {
        $dir = rtrim($this->runtimeDir, '/');

        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new SandboxException("Cannot create SSH runtime directory {$dir}");
        }
        @chmod($dir, 0700);

        return $dir;
    }

    /** The key file is named after its content: a re-keyed host gets a new file. */
    private function keyFile(string $dir): string
    {
        $key  = rtrim((string) $this->host->private_key) . "\n";
        $path = "{$dir}/key-{$this->host->name}-" . substr(hash('sha256', $key), 0, 12);

        $this->writePrivate($path, $key);

        return $path;
    }

    private function knownHostsFile(string $dir): string
    {
        $lines = [];
        foreach (preg_split('/\R/', (string) $this->host->host_keys) ?: [] as $line) {
            $line = trim($line);
            if ($line !== '' && !str_starts_with($line, '#')) {
                $lines[] = $this->alias() . ' ' . $line;
            }
        }

        if ($lines === []) {
            throw new SandboxException(
                "No pinned host key for {$this->host->name}: re-pin it (php artisan sandbox:ssh pin {$this->host->name})",
                0,
                null,
                $this->host->sandboxId(),
            );
        }

        $content = implode("\n", $lines) . "\n";
        $path    = "{$dir}/known_hosts-{$this->host->name}";

        $this->writePrivate($path, $content);

        return $path;
    }

    private function writePrivate(string $path, string $content): void
    {
        if (is_file($path) && @file_get_contents($path) === $content) {
            return;
        }

        $tmp = $path . '.tmp-' . bin2hex(random_bytes(4));
        $old = umask(0077);
        try {
            if (@file_put_contents($tmp, $content) === false || !@rename($tmp, $path)) {
                @unlink($tmp);
                throw new SandboxException("Cannot write {$path}");
            }
        } finally {
            umask($old);
        }
        @chmod($path, 0600);
    }

    private static function isConnectionError(string $stderr): bool
    {
        return (bool) preg_match(
            '/(ssh:|Host key verification failed|REMOTE HOST IDENTIFICATION HAS CHANGED|Permission denied|'
            . 'Connection (refused|timed out|closed)|No route to host|Could not resolve|kex_exchange|'
            . 'Load key|Control socket|mux_client)/i',
            $stderr
        );
    }

    private static function firstLine(string $text): string
    {
        foreach (preg_split('/\R/', trim($text)) ?: [] as $line) {
            $line = trim($line);
            if ($line !== '' && !str_starts_with($line, '@@@')) {
                return $line;
            }
        }

        return 'unknown error';
    }
}
