<?php

namespace Tests\Feature\Sandbox;

use App\Exceptions\Sandbox\SandboxException;
use App\Models\SandboxSshHost;
use App\Services\Sandbox\Ssh\SshConnection;
use App\Services\Sandbox\Ssh\SshConnector;
use App\Services\Sandbox\Ssh\SshHostService;
use App\Services\Sandbox\Ssh\SshKeyTools;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\TestCase;

/**
 * What gets pinned is what this server scanned: a scan token is bound to its
 * host and port, used once, and a browser can't hand in keys of its own.
 */
class SshHostServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (!extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('pdo_sqlite is not available.');
        }
        config([
            'database.connections.ssh_host_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'database.default' => 'ssh_host_test',
            'cache.default' => 'array',
        ]);
        DB::purge('ssh_host_test');
        DB::setDefaultConnection('ssh_host_test');
        (require database_path('migrations/2026_12_19_200000_create_sandbox_ssh_hosts_table.php'))->up();

        $keys = Mockery::mock(SshKeyTools::class);
        $keys->shouldReceive('scanHostKeys')->andReturn(['ssh-ed25519 AAAASCANNED']);
        $keys->shouldReceive('fingerprints')->andReturn(['ED25519' => 'SHA256:abc']);
        $keys->shouldReceive('generateKeyPair')->andReturn(['private' => "PRIV\n", 'public' => 'ssh-ed25519 AAAAPUB depthnet']);
        $this->app->instance(SshKeyTools::class, $keys);

        $conn = Mockery::mock(SshConnection::class);
        $conn->shouldReceive('close', 'forget');
        $connector = Mockery::mock(SshConnector::class);
        $connector->shouldReceive('connection')->andReturn($conn);
        $this->app->instance(SshConnector::class, $connector);
    }

    private function service(): SshHostService
    {
        return $this->app->make(SshHostService::class);
    }

    public function test_scan_token_pins_the_scanned_keys_once_and_only_for_that_host(): void
    {
        $svc  = $this->service();
        $scan = $svc->scan('10.0.0.5', 2222);

        $this->assertSame(['ED25519' => 'SHA256:abc'], $scan['fingerprints']);

        try {
            $svc->scannedKeys($scan['token'], '10.0.0.6', 2222);
            $this->fail('a token for one host must not pin another');
        } catch (SandboxException) {
        }

        $scan = $svc->scan('10.0.0.5', 2222);
        $this->assertSame(['ssh-ed25519 AAAASCANNED'], $svc->scannedKeys($scan['token'], '10.0.0.5', 2222));

        $this->expectException(SandboxException::class);
        $svc->scannedKeys($scan['token'], '10.0.0.5', 2222); // used up
    }

    public function test_register_refuses_root_and_bad_names(): void
    {
        $svc = $this->service();

        foreach ([['box', 'root'], ['Bad Name', 'agent'], ['box', '-oProxy']] as [$name, $user]) {
            try {
                $svc->register($name, $user, '10.0.0.5', 22, ['ssh-ed25519 AAAA']);
                $this->fail("{$name}/{$user} should be refused");
            } catch (SandboxException) {
            }
        }
        $this->assertSame(0, SandboxSshHost::count());
    }

    public function test_presented_host_never_carries_the_private_key(): void
    {
        $svc  = $this->service();
        $host = $svc->register('box', 'agent', '10.0.0.5', 22, ['ssh-ed25519 AAAA'], 'test');

        $shown = json_encode($svc->present($host));

        $this->assertStringNotContainsString('PRIV', $shown);
        $this->assertStringNotContainsString('private', $shown);
        $this->assertStringContainsString('AAAAPUB', $shown);
        $this->assertStringContainsString("restrict ssh-ed25519 AAAAPUB depthnet", implode("\n", $svc->setupCommands($host)));
    }
}
