<?php

namespace Tests\Unit\Services\Sandbox;

use App\Exceptions\Sandbox\SandboxException;
use App\Models\SandboxSshHost;
use App\Services\Sandbox\Ssh\SshConnection;
use Tests\TestCase;

/**
 * What actually reaches the ssh client: only our key, only the pinned host
 * key, no agent, no config files — checked with a stand-in `ssh` on PATH
 * that records its argv.
 */
class SshConnectionTest extends TestCase
{
    private string $bin;
    private string $runtime;
    private string $oldPath;

    protected function setUp(): void
    {
        parent::setUp();

        $base          = sys_get_temp_dir() . '/sshconn-' . uniqid();
        $this->bin     = "{$base}/bin";
        $this->runtime = "{$base}/rt";
        mkdir($this->bin, 0755, true);

        file_put_contents("{$this->bin}/ssh", "#!/bin/sh\nprintf '%s\\n' \"\$@\" > \"\$(dirname \"\$0\")/argv\"\n"
            . "[ -n \"\$FAKE_SSH_FAIL\" ] && { echo 'Host key verification failed.' >&2; exit 255; }\nexit 0\n");
        chmod("{$this->bin}/ssh", 0755);

        $this->oldPath = (string) getenv('PATH');
        putenv("PATH={$this->bin}:{$this->oldPath}");
    }

    protected function tearDown(): void
    {
        putenv("PATH={$this->oldPath}");
        putenv('FAKE_SSH_FAIL');
        unset($_SERVER['FAKE_SSH_FAIL'], $_ENV['FAKE_SSH_FAIL']);
        parent::tearDown();
    }

    private function host(string $user = 'agent', string $host = '10.0.0.5'): SandboxSshHost
    {
        return (new SandboxSshHost())->forceFill([
            'name' => 'laptop', 'host' => $host, 'port' => 2200, 'username' => $user,
            'private_key' => "KEY\n", 'public_key' => 'pub', 'host_keys' => "ssh-ed25519 AAAAPIN\n",
        ]);
    }

    /** @return string[] */
    private function argv(): array
    {
        return explode("\n", trim((string) file_get_contents("{$this->bin}/argv")));
    }

    public function test_only_our_key_and_the_pinned_host_key_are_used(): void
    {
        (new SshConnection($this->host(), $this->runtime))->run('echo hi', 10);

        $argv = $this->argv();
        foreach ([
            'StrictHostKeyChecking=yes', 'BatchMode=yes', 'IdentitiesOnly=yes', 'IdentityAgent=none',
            'GlobalKnownHostsFile=/dev/null', 'HostKeyAlias=depthnet-sandbox-laptop', 'ForwardAgent=no',
        ] as $opt) {
            $this->assertContains($opt, $argv, $opt);
        }
        $this->assertSame(['-F', '/dev/null'], array_slice($argv, 0, 2));
        $this->assertSame(['--', 'agent@10.0.0.5', 'echo hi'], array_slice($argv, -3));
        $this->assertContains('2200', $argv);

        $this->assertSame(
            "depthnet-sandbox-laptop ssh-ed25519 AAAAPIN\n",
            file_get_contents("{$this->runtime}/known_hosts-laptop")
        );
        $this->assertSame('700', substr(sprintf('%o', fileperms($this->runtime)), -3));
        foreach (glob("{$this->runtime}/key-laptop-*") as $key) {
            $this->assertSame('600', substr(sprintf('%o', fileperms($key)), -3));
        }
    }

    public function test_host_key_mismatch_is_explained(): void
    {
        putenv('FAKE_SSH_FAIL=1');
        $_SERVER['FAKE_SSH_FAIL'] = $_ENV['FAKE_SSH_FAIL'] = '1';

        try {
            (new SshConnection($this->host(), $this->runtime))->run('true', 10);
            $this->fail('expected a connection error');
        } catch (SandboxException $e) {
            $this->assertStringContainsString('does not match the one pinned', $e->getMessage());
            $this->assertStringContainsString('sandbox:ssh pin laptop', $e->getMessage());
        }
    }

    public function test_option_shaped_targets_never_reach_argv(): void
    {
        $this->expectException(SandboxException::class);

        (new SshConnection($this->host('agent', '-oProxyCommand=evil'), $this->runtime))->run('true', 10);
    }
}
