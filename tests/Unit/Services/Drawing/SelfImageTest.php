<?php

namespace Tests\Unit\Services\Drawing;

use App\Contracts\Agent\AgentJobServiceFactoryInterface;
use App\Contracts\Agent\Capabilities\VisionServiceInterface;
use App\Contracts\Agent\PlaceholderServiceInterface;
use App\Contracts\Agent\ShortcodeScopeResolverServiceInterface;
use App\Models\AgentDrawing;
use App\Models\AiPreset;
use App\Models\PresetSelfImage;
use App\Services\Agent\Capabilities\Vision\DTO\ImageData;
use App\Services\Agent\Capabilities\Vision\NativeImageIntake;
use App\Services\Agent\Drawing\DrawingStore;
use App\Services\Agent\Drawing\PictureViewer;
use App\Services\Agent\Drawing\SelfImageService;
use App\Services\Agent\Plugins\AgentPlugin;
use App\Services\Agent\Plugins\DTO\PluginExecutionContext;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Facade;
use League\Flysystem\Filesystem as Flysystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use Mockery;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Only the agent chooses its self-image, only from its own drawings; an
 * admin can take it down and the agent learns that when it looks.
 */
class SelfImageTest extends TestCase
{
    private string $dir;
    private DrawingStore $drawings;
    private SelfImageService $service;
    private Repository $cache;
    private AiPreset $preset;

    protected function setUp(): void
    {
        $capsule = new Capsule();
        $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $capsule->setAsGlobal();
        $capsule->bootEloquent();
        $app = new \Illuminate\Container\Container();
        $app->instance('db', $capsule->getDatabaseManager());
        $app->instance('db.schema', Capsule::schema());
        Facade::setFacadeApplication($app);

        Capsule::schema()->create('ai_presets', fn (Blueprint $t) => $t->id());
        foreach (['2026_12_20_220000_create_agent_drawings_table', '2026_12_20_230000_create_preset_self_images_table'] as $m) {
            (require __DIR__ . "/../../../../database/migrations/{$m}.php")->up();
        }
        Capsule::table('ai_presets')->insert([['id' => 7], ['id' => 8]]);
        $this->preset = new AiPreset();
        $this->preset->id = 7;

        $this->dir = sys_get_temp_dir() . '/dn-self-' . uniqid();
        mkdir($this->dir);
        $disk = new FilesystemAdapter(new Flysystem($a = new LocalFilesystemAdapter($this->dir)), $a, ['root' => $this->dir]);
        $this->drawings = new DrawingStore($disk, new AgentDrawing());
        $this->cache = new Repository(new ArrayStore());
        $this->service = new SelfImageService($disk, $this->cache, new PresetSelfImage());
    }

    protected function tearDown(): void
    {
        Mockery::close();
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private function drawing(int $presetId, int $w = 300, int $h = 200): AgentDrawing
    {
        $img = imagecreatetruecolor($w, $h);
        imagefill($img, 0, 0, imagecolorallocate($img, 232, 23, 138));
        ob_start();
        imagepng($img);
        $png = ob_get_clean();

        return $this->drawings->save($presetId, ImageData::fromBinary($png, 'image/png'), ['source' => 'svg']);
    }

    private function plugin(): AgentPlugin
    {
        $vision = Mockery::mock(VisionServiceInterface::class);
        $vision->shouldReceive('isAvailable')->andReturn(true);
        $intake = Mockery::mock(NativeImageIntake::class);
        $intake->shouldReceive('capture')->andReturnUsing(fn ($i, string $name) => ['name' => $name]);

        return new AgentPlugin(
            Mockery::mock(AgentJobServiceFactoryInterface::class),
            new NullLogger(),
            Mockery::mock(ShortcodeScopeResolverServiceInterface::class),
            Mockery::mock(PlaceholderServiceInterface::class),
            $this->service,
            $this->drawings,
            new PictureViewer($vision, $intake, new NullLogger()),
        );
    }

    private function ctx(bool $allowed = true): PluginExecutionContext
    {
        return new PluginExecutionContext($this->preset, ['allow_self_image' => $allowed, 'log_actions' => false], true);
    }

    public function test_agent_sets_its_own_drawing_and_sees_it(): void
    {
        $d = $this->drawing(7);
        $plugin = $this->plugin();

        $out = $plugin->selfImage("set {$d->id} | the light I think in", $this->ctx());
        $this->assertStringContainsString("Picture #{$d->id} is now your self-image", $out);
        $this->assertStringContainsString('the light I think in', $out);

        $seen = $plugin->selfImage('', $this->ctx());
        $this->assertStringContainsString('attached to your next input as "self-image.png"', $seen);
        $this->assertStringContainsString('Your self-image, since', $plugin->getPluginExecutionMeta()['native_images'][0]['description']);

        $this->assertSame('the light I think in', $this->service->summary(7)['caption']);
    }

    public function test_only_own_drawings_and_only_when_enabled(): void
    {
        $foreign = $this->drawing(8);
        $plugin = $this->plugin();

        $this->assertStringContainsString("you have no picture #{$foreign->id}", $plugin->selfImage("set {$foreign->id}", $this->ctx()));
        $this->assertStringContainsString('not enabled', $plugin->selfImage('set 1', $this->ctx(false)));

        $this->expectException(\RuntimeException::class);
        $this->service->set(7, $foreign, null);
    }

    public function test_replacing_clearing_history_and_admin_removal(): void
    {
        $plugin = $this->plugin();
        $a = $this->drawing(7);
        $b = $this->drawing(7);

        $plugin->selfImage("set {$a->id}", $this->ctx());
        $plugin->selfImage("set {$b->id}", $this->ctx());
        $this->assertSame($b->id, $this->service->current(7)->drawing_id);

        $this->assertTrue($this->service->clear(7, PresetSelfImage::ENDED_ADMIN));
        $this->assertNull($this->service->summary(7), 'summary cache must drop on change');

        $out = $plugin->selfImage('', $this->ctx());
        $this->assertStringContainsString('removed by an administrator', $out);

        $hist = $plugin->selfImage('history', $this->ctx());
        $this->assertStringContainsString('removed by an administrator', $hist);
        $this->assertStringContainsString('replaced', $hist);

        $this->assertStringContainsString('no self-image to take down', $plugin->selfImage('clear', $this->ctx()));
    }

    public function test_square_thumbnails_and_the_copy_outlives_the_drawing(): void
    {
        $d = $this->drawing(7, 300, 200);
        $image = $this->service->set(7, $d, null);

        $thumb = $this->service->picture($image, 128);
        $this->assertSame('image/png', $thumb['mime']);
        $this->assertSame([128, 128], array_slice(getimagesizefromstring($thumb['bytes']), 0, 2));

        unlink($this->dir . '/' . $d->file);
        $this->assertNotNull($this->service->picture($image), 'self-image keeps its own copy');
    }
}
