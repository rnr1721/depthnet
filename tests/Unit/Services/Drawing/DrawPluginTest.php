<?php

namespace Tests\Unit\Services\Drawing;

use App\Contracts\Agent\Capabilities\DrawServiceInterface;
use App\Contracts\Agent\Capabilities\VisionServiceInterface;
use App\Models\AiPreset;
use App\Services\Agent\Capabilities\Draw\DTO\DrawRequest;
use App\Services\Agent\Capabilities\Draw\DTO\DrawResult;
use App\Services\Agent\Capabilities\Vision\DTO\ImageData;
use App\Services\Agent\Capabilities\Vision\DTO\VisionResult;
use App\Services\Agent\Capabilities\Vision\NativeImageIntake;
use App\Services\Agent\Drawing\DrawingStore;
use App\Services\Agent\Drawing\SvgRasterizer;
use App\Services\Agent\Drawing\SvgSanitizer;
use App\Services\Agent\Plugins\DrawPlugin;
use App\Services\Agent\Plugins\DTO\PluginExecutionContext;
use App\Models\AgentDrawing;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Filesystem\FilesystemAdapter;
use League\Flysystem\Filesystem as Flysystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use Mockery;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * The draw tool end to end on a real (SQLite) table and a real disk: SVG is
 * rendered and kept, generated pictures are kept with their prompt, the
 * agent sees each one, and the gallery answers show / source / list.
 *
 * The app's own migrations are MySQL-only, so this builds just what it needs.
 */
class DrawPluginTest extends TestCase
{
    private const SVG = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 100 100"><circle cx="50" cy="50" r="40" fill="#e8178a"/></svg>';

    private string $dir;
    private AiPreset $preset;

    protected function setUp(): void
    {
        $capsule = new Capsule();
        $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $capsule->setAsGlobal();
        $capsule->bootEloquent();

        // The migration uses the Schema facade.
        $app = new \Illuminate\Container\Container();
        $app->instance('db', $capsule->getDatabaseManager());
        $app->instance('db.schema', Capsule::schema());
        \Illuminate\Support\Facades\Facade::setFacadeApplication($app);

        Capsule::schema()->create('ai_presets', function (Blueprint $t) {
            $t->id();
            $t->string('name')->nullable();
        });
        $migration = require __DIR__ . '/../../../../database/migrations/2026_12_20_220000_create_agent_drawings_table.php';
        $migration->up();

        Capsule::table('ai_presets')->insert(['id' => 7, 'name' => 'Ada']);
        $this->preset = new AiPreset();
        $this->preset->id = 7;

        $this->dir = sys_get_temp_dir() . '/dn-draw-' . uniqid();
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        \Illuminate\Support\Facades\Facade::clearResolvedInstances();
        \Illuminate\Support\Facades\Facade::setFacadeApplication(null);
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private function plugin(bool $native = true, bool $vision = true, ?DrawResult $generated = null): DrawPlugin
    {
        $disk = new FilesystemAdapter(new Flysystem($a = new LocalFilesystemAdapter($this->dir)), $a, ['root' => $this->dir]);
        $store = new DrawingStore($disk, new AgentDrawing());

        $draw = Mockery::mock(DrawServiceInterface::class);
        $draw->shouldReceive('isAvailable')->andReturn($generated !== null);
        $draw->shouldReceive('describeProvider')->andReturn('Novita AI · qwen-image');
        $draw->shouldReceive('draw')->andReturnUsing(fn (DrawRequest $r) => $generated);

        $visionSvc = Mockery::mock(VisionServiceInterface::class);
        $visionSvc->shouldReceive('isAvailable')->andReturn($vision);
        $visionSvc->shouldReceive('describeResult')->andReturn(VisionResult::ok('a pink circle'));

        $intake = Mockery::mock(NativeImageIntake::class);
        $intake->shouldReceive('capture')->andReturnUsing(fn (ImageData $i, string $name) => $native ? ['name' => $name, 'file' => 'x.png'] : null);

        $viewer = new \App\Services\Agent\Drawing\PictureViewer($visionSvc, $intake, new NullLogger());

        return new DrawPlugin(new NullLogger(), $draw, new SvgRasterizer(new SvgSanitizer(), new NullLogger()), $store, $viewer);
    }

    private function ctx(array $config = []): PluginExecutionContext
    {
        return new PluginExecutionContext($this->preset, $config + ['allow_generate' => true, 'allow_svg' => true, 'svg_size' => 512], true);
    }

    public function test_svg_is_rendered_kept_and_shown_natively(): void
    {
        if (!(new SvgRasterizer(new SvgSanitizer(), new NullLogger()))->isAvailable()) {
            $this->markTestSkipped('No SVG renderer installed.');
        }
        $plugin = $this->plugin();

        $out = $plugin->svg(self::SVG, $this->ctx());

        $this->assertStringContainsString('picture #1 512×512', $out);
        $this->assertStringContainsString('attached to your next input as "drawing-1.png"', $out);

        $meta = $plugin->getPluginExecutionMeta();
        $this->assertSame('drawing-1.png', $meta['native_images'][0]['name']);
        $this->assertStringContainsString('Your picture #1 (drawn in SVG)', $meta['native_images'][0]['description']);

        $row = AgentDrawing::find(1);
        $this->assertSame('svg', $row->source);
        $this->assertStringContainsString('<circle', $row->svg);
        $this->assertFileExists($this->dir . '/' . $row->file);

        $this->assertStringContainsString('```svg', $plugin->source('1', $this->ctx()));
        $this->assertStringContainsString('#1  svg', $plugin->list('', $this->ctx()));
    }

    public function test_bad_svg_returns_a_reason(): void
    {
        $out = $this->plugin()->svg('<svg xmlns="http://www.w3.org/2000/svg"><rect></svg>', $this->ctx());
        $this->assertStringStartsWith('Error: the SVG could not be parsed', $out);
        $this->assertSame(0, AgentDrawing::count());
    }

    public function test_generated_picture_keeps_its_prompt_and_is_described_without_native_vision(): void
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
        $generated = DrawResult::ok(ImageData::fromBinary($png, 'image/png'), ['model' => 'qwen-image']);
        $plugin = $this->plugin(native: false, generated: $generated);

        $out = $plugin->generate('a fox in snow | portrait', $this->ctx());

        $this->assertStringContainsString('Generated with Novita AI · qwen-image — picture #1', $out);
        $this->assertStringContainsString('What it shows: a pink circle', $out);
        $row = AgentDrawing::find(1);
        $this->assertSame('a fox in snow', $row->prompt);
        $this->assertSame('generated:qwen-image', $row->source);
        $this->assertStringContainsString('from the prompt', $plugin->source('1', $this->ctx()));
    }

    public function test_tells_plainly_what_is_missing(): void
    {
        $plugin = $this->plugin(vision: false);
        $this->assertStringContainsString('no image model is set up', $plugin->generate('a fox', $this->ctx()));
        $this->assertStringContainsString('off for this preset', $plugin->svg(self::SVG, $this->ctx(['allow_svg' => false])));
        $this->assertStringContainsString('you have no picture #9', $plugin->show('9', $this->ctx()));
        $this->assertSame('You have not made any pictures yet.', $plugin->list('', $this->ctx()));

        if ((new SvgRasterizer(new SvgSanitizer(), new NullLogger()))->isAvailable()) {
            $this->assertStringContainsString('You cannot see it: no vision', $plugin->svg(self::SVG, $this->ctx()));
        }
    }

    public function test_size_after_the_last_pipe_only(): void
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
        $plugin = $this->plugin(generated: DrawResult::ok(ImageData::fromBinary($png, 'image/png')));

        $plugin->generate('a sign saying "A | B"', $this->ctx());
        $this->assertSame('a sign saying "A | B"', AgentDrawing::find(1)->prompt);
    }
}
