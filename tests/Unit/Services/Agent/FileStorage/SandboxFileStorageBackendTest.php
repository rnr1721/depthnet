<?php

namespace Tests\Unit\Services\Agent\FileStorage;

use App\Contracts\Agent\PresetSandboxServiceInterface;
use App\Contracts\Sandbox\SandboxManagerInterface;
use App\Models\AiPreset;
use App\Models\File;
use App\Services\Agent\FileStorage\SandboxFileStorageService;
use App\Services\Sandbox\DTO\SandboxInstance;
use Illuminate\Http\UploadedFile;
use Mockery;
use Tests\TestCase;

/**
 * Sandbox file storage talks to the sandbox manager, not to /shared: files
 * reach an SSH host as well as a Docker home.
 */
class SandboxFileStorageBackendTest extends TestCase
{
    private function storage(SandboxManagerInterface $manager, string $id = 'ssh:box'): SandboxFileStorageService
    {
        $assigned = Mockery::mock(PresetSandboxServiceInterface::class);
        $assigned->shouldReceive('getAssignedSandbox')->andReturn([
            'sandbox_id' => $id,
            'sandbox'    => new SandboxInstance($id, 'box', 'ssh', 'running', '', new \DateTimeImmutable()),
        ]);

        return new SandboxFileStorageService($assigned, $manager, $this->app->make('log'));
    }

    private function preset(): AiPreset
    {
        $p = new AiPreset();
        $p->id = 3;

        return $p;
    }

    private function file(string $path, int $size): File
    {
        $f = new File();
        $f->id = 41;
        $f->storage_path = $path;
        $f->size = $size;
        $f->setRelation('preset', $this->preset());

        return $f;
    }

    public function test_store_puts_the_upload_through_the_manager_with_a_free_name(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'up');
        file_put_contents($tmp, 'data');

        $m = Mockery::mock(SandboxManagerInterface::class);
        $m->shouldReceive('pathExists')->with('ssh:box', 'projects/p/files/a.txt')->andReturn(true);
        $m->shouldReceive('pathExists')->with('ssh:box', 'projects/p/files/a (2).txt')->andReturn(false);
        $m->shouldReceive('putFile')->once()->with('ssh:box', $tmp, 'projects/p/files/a (2).txt');

        $rel = $this->storage($m)->store(new UploadedFile($tmp, 'a.txt', 'text/plain', null, true), $this->preset(), 'p');

        $this->assertSame('projects/p/files/a (2).txt', $rel);
    }

    public function test_absolute_path_is_the_file_itself_when_the_backend_mirrors_it(): void
    {
        $m = Mockery::mock(SandboxManagerInterface::class);
        $m->shouldReceive('localPath')->andReturn('/shared/sandbox-deep1/files/a.txt');
        $m->shouldNotReceive('fetchFile');

        $this->assertSame('/shared/sandbox-deep1/files/a.txt', $this->storage($m, 'deep1')->absolutePath($this->file('files/a.txt', 4)));
    }

    public function test_absolute_path_is_a_fetched_copy_when_it_does_not(): void
    {
        $m = Mockery::mock(SandboxManagerInterface::class);
        $m->shouldReceive('localPath')->andReturn(null);
        $m->shouldReceive('fetchFile')->once()->andReturnUsing(fn ($id, $rel, $local) => file_put_contents($local, 'data'));

        $storage = $this->storage($m);
        $path    = $storage->absolutePath($this->file('files/a.txt', 4));

        $this->assertSame('data', file_get_contents($path));
        $this->assertStringEndsWith('.txt', $path);
        $this->assertSame($path, $storage->absolutePath($this->file('files/a.txt', 4))); // cached, no second fetch

        $m->shouldReceive('deleteFile')->andReturn(true);
        $storage->delete($this->file('files/a.txt', 4));
        $this->assertFileDoesNotExist($path);
    }
}
