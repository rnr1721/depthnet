<?php

namespace Tests\Feature\Prompt;

use App\Models\AiPreset;
use App\Services\Agent\Prompt\PresetPromptService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Psr\Log\NullLogger;
use Tests\TestCase;

/** The desk is saved with the prompt, but is not part of its version history. */
class DeskStorageTest extends TestCase
{
    private AiPreset $preset;
    private PresetPromptService $service;

    protected function setUp(): void
    {
        parent::setUp();

        if (!extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('pdo_sqlite is not available.');
        }

        // Pinned: inside the app container the environment points at the real database
        config([
            'database.connections.desk_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'database.default'               => 'desk_test',
        ]);
        DB::purge('desk_test');
        DB::setDefaultConnection('desk_test');

        Schema::create('ai_presets', function (Blueprint $t) {
            $t->id();
            $t->string('name')->nullable();
            $t->unsignedBigInteger('active_prompt_id')->nullable();
            $t->timestamps();
        });
        Schema::create('users', fn (Blueprint $t) => $t->id());
        Schema::create('preset_prompts', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('preset_id');
            $t->string('code');
            $t->string('context_mode')->default('none');
            $t->text('content');
            $t->string('description')->nullable();
            $t->timestamps();
        });
        (require database_path('migrations/2026_07_08_173419_create_preset_prompt_versions_table.php'))->up();
        (require database_path('migrations/2026_12_25_090000_add_desk_to_preset_prompts_table.php'))->up();

        $this->preset  = AiPreset::findOrFail(DB::table('ai_presets')->insertGetId(['name' => 'Ada']));
        $this->service = new PresetPromptService(app('db'), new NullLogger());
    }

    public function test_changing_the_desk_makes_no_version(): void
    {
        $id = $this->service->create($this->preset, ['code' => 'default', 'content' => 'I am', 'desk' => '[[memo]]'])->getId();
        $this->assertSame('[[memo]]', $this->preset->fresh()->getDesk());

        $prompt = $this->service->update($this->preset, $id, ['desk' => '[[clock]]']);
        $this->assertSame('[[clock]]', $prompt->getDesk());
        $this->assertSame(1, $prompt->latestVersionNumber());
    }

    public function test_it_survives_edits_and_reverts_of_the_prompt(): void
    {
        $id = $this->service->create($this->preset, ['code' => 'default', 'content' => 'one', 'desk' => '[[memo]]'])->getId();

        $this->service->update($this->preset, $id, ['content' => 'two']);
        $prompt = $this->service->revertToVersion($this->preset, $id, 1);

        $this->assertSame(['one', '[[memo]]', 3], [$prompt->getContent(), $prompt->getDesk(), $prompt->latestVersionNumber()]);
        $this->assertSame('[[memo]]', $this->service->duplicate($this->preset, $id)->getDesk());
    }

    public function test_it_can_be_cleared(): void
    {
        $id = $this->service->create($this->preset, ['code' => 'default', 'content' => 'I am', 'desk' => '[[memo]]'])->getId();

        foreach ([null, '  '] as $empty) {
            $this->service->update($this->preset, $id, ['desk' => '[[memo]]']);
            $this->assertNull($this->service->update($this->preset, $id, ['desk' => $empty])->desk);
        }
    }
}
