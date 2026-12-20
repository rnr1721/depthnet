<?php

namespace Tests\Feature\Sandbox;

use App\Contracts\Sandbox\SandboxManagerInterface;
use App\Exceptions\Sandbox\SandboxException;
use App\Exceptions\Sandbox\SandboxTimeoutException;
use App\Models\SandboxSshHost;
use App\Services\Sandbox\Ssh\SshConnection;
use App\Services\Sandbox\Ssh\SshConnector;
use App\Services\Sandbox\SshSandboxManager;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\TestCase;

/**
 * SSH hosts as sandboxes: routed by the "ssh:" prefix, every command run as
 * the registered account under a remote timeout, root refused, and the
 * machine never reset or destroyed from DepthNet.
 */
class SshSandboxBackendTest extends TestCase
{
    /** @var array<int, array{cmd:string, timeout:int, stdin:?string}> */
    private array $runs = [];

    /** @var array<int, array{exit_code:int, output:string, error:string}> queued answers */
    private array $answers = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (!extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('pdo_sqlite is not available.');
        }
        config([
            'database.connections.ssh_sandbox_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'database.default' => 'ssh_sandbox_test',
            'sandbox.backends.ssh.enabled' => true,
        ]);
        DB::purge('ssh_sandbox_test');
        DB::setDefaultConnection('ssh_sandbox_test');
        (require database_path('migrations/2026_12_19_200000_create_sandbox_ssh_hosts_table.php'))->up();

        $connection = Mockery::mock(SshConnection::class);
        $connection->shouldReceive('run')->andReturnUsing(function (string $cmd, int $timeout, mixed $stdin = null) {
            $this->runs[] = ['cmd' => $cmd, 'timeout' => $timeout, 'stdin' => is_resource($stdin) ? stream_get_contents($stdin) : $stdin];

            return array_shift($this->answers) ?? ['exit_code' => 0, 'output' => '', 'error' => ''];
        });
        $connection->shouldReceive('close');

        $connector = Mockery::mock(SshConnector::class);
        $connector->shouldReceive('connection')->andReturn($connection);
        $this->app->instance(SshConnector::class, $connector);

        SandboxSshHost::create([
            'name' => 'laptop', 'host' => '10.0.0.5', 'port' => 22, 'username' => 'agent',
            'private_key' => "-----BEGIN OPENSSH PRIVATE KEY-----\nx\n-----END OPENSSH PRIVATE KEY-----",
            'public_key' => 'ssh-ed25519 AAAA depthnet', 'host_keys' => 'ssh-ed25519 AAAA', 'enabled' => true,
        ]);
    }

    private function manager(): SandboxManagerInterface
    {
        return $this->app->make(SandboxManagerInterface::class);
    }

    public function test_ssh_ids_are_routed_to_the_ssh_backend_and_listed(): void
    {
        $this->assertInstanceOf(
            SshSandboxManager::class,
            $this->manager()->registry()->forSandbox('ssh:laptop')
        );

        $ids = array_map(fn ($s) => $s->id, $this->manager()->listSandboxes());
        $this->assertContains('ssh:laptop', $ids);
        $this->assertTrue($this->manager()->sandboxExists('ssh:laptop'));
        $this->assertFalse($this->manager()->sandboxExists('ssh:other'));
    }

    public function test_command_runs_under_a_remote_timeout_and_ignores_the_requested_user(): void
    {
        $this->answers[] = ['exit_code' => 3, 'output' => "it's me\n", 'error' => 'warn'];

        $res = $this->manager()->executeCommand('ssh:laptop', "echo \"it's me\"", 'root', 15);

        $this->assertSame(3, $res->exitCode);
        $this->assertSame("it's me\n", $res->output);
        $this->assertSame("timeout -k 5 15 bash -c 'echo \"it'\\''s me\"'", $this->runs[0]['cmd']);
        $this->assertGreaterThan(15, $this->runs[0]['timeout']);
    }

    public function test_remote_timeout_becomes_a_timeout_exception(): void
    {
        $this->answers[] = ['exit_code' => 124, 'output' => '', 'error' => ''];

        $this->expectException(SandboxTimeoutException::class);
        $this->manager()->executeCommand('ssh:laptop', 'sleep 100', 'sandbox-user', 2);
    }

    public function test_a_root_account_is_refused_once_check_has_seen_it(): void
    {
        $this->answers[] = ['exit_code' => 0, 'error' => '', 'output' => implode("\n", [
            'uid=0', 'user=toor', 'home=/root', 'sudo=0',
            'has_bash=1', 'has_timeout=1', 'has_tar=1', 'has_tmux=1', 'has_python3=1', 'has_git=1', 'has_lsp_runner=0',
        ])];

        $res = $this->manager()->registry()->get('ssh')->check('ssh:laptop');

        $this->assertFalse($res['ok']);
        $this->assertStringContainsString('root', (string) $res['error']);
        $this->assertSame('stopped', $this->manager()->getSandbox('ssh:laptop')->status);

        $this->expectException(SandboxException::class);
        $this->manager()->executeCommand('ssh:laptop', 'id');
    }

    public function test_check_reports_missing_required_tools_and_learns_the_home(): void
    {
        $this->answers[] = ['exit_code' => 0, 'error' => '', 'output' => implode("\n", [
            'uid=1001', 'user=agent', 'home=/srv/agent', 'sudo=0',
            'has_bash=1', 'has_timeout=1', 'has_tar=0', 'has_tmux=0', 'has_python3=1', 'has_git=1', 'has_lsp_runner=0',
        ])];

        $res = $this->manager()->registry()->get('ssh')->check('ssh:laptop');

        $this->assertFalse($res['ok']);
        $this->assertSame('Missing on the host: tar', $res['error']);
        $this->assertTrue(collect($res['items'])->firstWhere('key', 'python3')['ok']);
        $this->assertSame('/srv/agent', $this->manager()->getHomeDirectory('ssh:laptop'));
    }

    public function test_disabled_host_runs_nothing(): void
    {
        SandboxSshHost::where('name', 'laptop')->update(['enabled' => false]);

        try {
            $this->manager()->executeCommand('ssh:laptop', 'id');
            $this->fail('expected a refusal');
        } catch (SandboxException $e) {
            $this->assertStringContainsString('disabled', $e->getMessage());
        }
        $this->assertSame([], $this->runs);
        $this->assertSame([], $this->manager()->registry()->get('ssh')->listSandboxes());
    }

    public function test_the_machine_is_never_reset_destroyed_or_cleaned(): void
    {
        foreach (['resetSandbox', 'destroySandbox'] as $method) {
            try {
                $this->manager()->{$method}('ssh:laptop');
                $this->fail("{$method} should refuse");
            } catch (SandboxException) {
            }
        }
        $this->assertSame(0, $this->manager()->registry()->get('ssh')->cleanupAll());
        $this->assertSame([], $this->runs);
    }

    public function test_put_directory_streams_a_tar_and_refuses_escapes(): void
    {
        $src = sys_get_temp_dir() . '/ssh-put-' . uniqid();
        mkdir("{$src}/scripts", 0755, true);
        file_put_contents("{$src}/SKILL.md", '# s');
        symlink('/etc/passwd', "{$src}/link");

        $this->manager()->putDirectory('ssh:laptop', $src, '.skills/demo');

        $this->assertStringStartsWith('bash -c ', $this->runs[0]['cmd']);
        $this->assertStringContainsString('.skills/demo', $this->runs[0]['cmd']);
        $this->assertStringContainsString('SKILL.md', (string) $this->runs[0]['stdin']);
        $this->assertStringNotContainsString('link', (string) $this->runs[0]['stdin']);

        $this->expectException(SandboxException::class);
        $this->manager()->putDirectory('ssh:laptop', $src, '../outside');
    }

    public function test_private_key_is_stored_encrypted(): void
    {
        $raw = DB::table('sandbox_ssh_hosts')->where('name', 'laptop')->value('private_key');

        $this->assertStringNotContainsString('PRIVATE KEY', $raw);
        $this->assertStringContainsString('PRIVATE KEY', SandboxSshHost::where('name', 'laptop')->first()->private_key);
    }
}
