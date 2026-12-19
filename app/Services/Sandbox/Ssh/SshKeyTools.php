<?php

declare(strict_types=1);

namespace App\Services\Sandbox\Ssh;

use App\Exceptions\Sandbox\SandboxException;
use App\Models\SandboxSshHost;
use Symfony\Component\Process\Process;

/**
 * Key material for SSH sandboxes: DepthNet's own key pair per host, and the
 * host's public keys to pin (trust on first use, confirmed by the admin).
 */
class SshKeyTools
{
    /**
     * A fresh ed25519 key pair. The private key never leaves DepthNet; the
     * public key goes into the host's ~/.ssh/authorized_keys.
     *
     * @return array{private:string, public:string}
     */
    public function generateKeyPair(string $comment): array
    {
        $dir = sys_get_temp_dir() . '/depthnet-keygen-' . bin2hex(random_bytes(6));
        if (!@mkdir($dir, 0700)) {
            throw new SandboxException('Cannot create a temporary directory for ssh-keygen');
        }

        try {
            $process = new Process(
                ['ssh-keygen', '-q', '-t', 'ed25519', '-N', '', '-C', $comment, '-f', "{$dir}/key"],
                null, null, null, 30.0
            );
            $process->run();

            if (!$process->isSuccessful() || !is_file("{$dir}/key") || !is_file("{$dir}/key.pub")) {
                throw new SandboxException('ssh-keygen failed: ' . trim($process->getErrorOutput() ?: 'is openssh-client installed?'));
            }

            return [
                'private' => (string) file_get_contents("{$dir}/key"),
                'public'  => trim((string) file_get_contents("{$dir}/key.pub")),
            ];
        } finally {
            @unlink("{$dir}/key");
            @unlink("{$dir}/key.pub");
            @rmdir($dir);
        }
    }

    /**
     * The host's public keys as "type base64" lines (host name dropped).
     *
     * @return string[]
     */
    public function scanHostKeys(string $host, int $port = 22): array
    {
        if (!preg_match(SandboxSshHost::HOST_PATTERN, $host)) {
            throw new SandboxException("Invalid host: {$host}");
        }

        $process = new Process(['ssh-keyscan', '-T', '8', '-p', (string) $port, '--', $host], null, null, null, 30.0);
        $process->run();

        $keys = [];
        foreach (preg_split('/\R/', $process->getOutput()) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            $parts = preg_split('/\s+/', $line);
            if (count($parts) >= 3 && preg_match('/^(ssh-|ecdsa-|sk-)/', $parts[1])) {
                $keys[] = $parts[1] . ' ' . $parts[2];
            }
        }

        if ($keys === []) {
            $err = trim($process->getErrorOutput());
            throw new SandboxException("No SSH host keys from {$host}:{$port}" . ($err !== '' ? " ({$err})" : ''));
        }

        return array_values(array_unique($keys));
    }

    /**
     * "SHA256:…" fingerprints keyed by key type, as `ssh-keygen -lf` prints
     * them — what the admin compares with `ssh-keygen -lf /etc/ssh/ssh_host_*.pub`
     * on the machine itself.
     *
     * @param  string[] $keys "type base64" lines
     * @return array<string, string>
     */
    public function fingerprints(array $keys): array
    {
        $out = [];
        foreach ($keys as $key) {
            $process = new Process(['ssh-keygen', '-l', '-f', '-'], null, null, $key . "\n", 10.0);
            $process->run();

            if (preg_match('/(SHA256:\S+).*\(([^)]+)\)\s*$/', trim($process->getOutput()), $m)) {
                $out[$m[2]] = $m[1];
            }
        }

        return $out;
    }
}
