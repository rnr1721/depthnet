<?php

namespace Tests\Feature\Memory\Concerns;

use App\Contracts\Agent\Capabilities\EmbeddingServiceInterface;
use App\Models\AiPreset;
use App\Services\Agent\Capabilities\Embedding\EmbeddingService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * An isolated in-memory sqlite database with just the memory tables, and a
 * real EmbeddingService (real cosine) whose embed() answers from a map.
 *
 * The project migrations are MySQL-specific, and inside the app container
 * DB_CONNECTION=mysql comes from the environment — so the connection is
 * pinned here and the test refuses to run on anything but sqlite.
 */
trait UsesMemorySandbox
{
    protected AiPreset $preset;

    /** @var array<string, float[]> text => vector */
    protected array $queryVectors = [];

    protected ?string $fakeModel = 'test:model-a';

    protected ?float $fakeFloor = null;

    protected ?float $fakeLinkFloor = null;

    protected function setUpMemorySandbox(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('pdo_sqlite is not available.');
        }
        config([
            'database.connections.memory_search_test' => [
                'driver'   => 'sqlite',
                'database' => ':memory:',
                'prefix'   => '',
            ],
            'database.default' => 'memory_search_test',
        ]);
        DB::purge('memory_search_test');
        DB::setDefaultConnection('memory_search_test');
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->fail('Refusing to run: default connection is not sqlite.');
        }

        Schema::create('ai_presets', function (Blueprint $t) {
            $t->id();
            $t->string('name')->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        Schema::create('vector_memories', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('preset_id');
            $t->string('domain')->default('default');
            $t->text('content');
            $t->json('tfidf_vector')->nullable();
            $t->json('keywords')->nullable();
            $t->float('importance')->default(1.0);
            $t->unsignedInteger('access_count')->default(0);
            $t->timestamp('last_accessed_at')->nullable();
            $t->json('embedding')->nullable();
            $t->unsignedSmallInteger('embedding_dim')->nullable();
            $t->string('embedding_model', 191)->nullable();
            $t->timestamps();
        });
        Schema::create('agent_journal', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('preset_id');
            $t->timestamp('recorded_at');
            $t->string('type', 32)->default('observation');
            $t->string('summary', 255);
            $t->text('details')->nullable();
            $t->string('outcome', 32)->nullable();
            $t->json('tfidf_vector')->nullable();
            $t->json('embedding')->nullable();
            $t->unsignedSmallInteger('embedding_dim')->nullable();
            $t->string('embedding_model', 191)->nullable();
            $t->timestamps();
        });
        Schema::create('person_memories', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('preset_id');
            $t->string('person_name');
            $t->text('content');
            $t->integer('position')->default(0);
            $t->json('metadata')->nullable();
            $t->json('tfidf_vector')->nullable();
            $t->json('embedding')->nullable();
            $t->unsignedInteger('embedding_dim')->nullable();
            $t->string('embedding_model', 191)->nullable();
            $t->timestamps();
        });
        Schema::create('agent_skills', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('preset_id');
            $t->string('title');
            $t->text('description')->nullable();
            $t->json('tools')->nullable();
            $t->string('source', 16)->default('db');
            $t->string('source_path', 64)->nullable();
            $t->char('source_hash', 64)->nullable();
            $t->json('source_meta')->nullable();
            $t->boolean('is_experience')->default(false);
            $t->unsignedInteger('number');
            $t->timestamps();
        });
        Schema::create('agent_skill_items', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('skill_id');
            $t->unsignedInteger('number');
            $t->text('content');
            $t->json('tfidf_vector')->nullable();
            $t->json('embedding')->nullable();
            $t->unsignedSmallInteger('embedding_dim')->nullable();
            $t->string('embedding_model', 191)->nullable();
            $t->timestamps();
        });

        Schema::create('ontology_nodes', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('preset_id');
            $t->string('canonical_name', 100);
            $t->string('class', 50);
            $t->json('aliases')->nullable();
            $t->float('weight')->default(1.0);
            $t->timestamps();
        });
        Schema::create('ontology_node_properties', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('node_id');
            $t->string('key', 100);
            $t->text('value_scalar')->nullable();
            $t->unsignedBigInteger('value_node_id')->nullable();
            $t->timestamp('valid_from')->useCurrent();
            $t->timestamp('valid_until')->nullable();
        });
        Schema::create('ontology_edges', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('preset_id');
            $t->unsignedBigInteger('source_id');
            $t->unsignedBigInteger('target_id');
            $t->string('relation_type', 100);
            $t->float('weight')->default(1.0);
            $t->timestamp('valid_from')->useCurrent();
            $t->timestamp('valid_until')->nullable();
            $t->timestamp('created_at')->useCurrent();
        });
        Schema::create('messages', function (Blueprint $t) {
            $t->id();
            $t->string('role');
            $t->text('content');
            $t->unsignedBigInteger('from_user_id')->nullable();
            $t->boolean('is_visible_to_user')->default(true);
            $t->json('metadata')->nullable();
            $t->unsignedBigInteger('preset_id')->nullable();
            $t->boolean('compacted')->default(false);
            $t->text('system_prompt')->nullable();
            $t->timestamps();
        });

        $id = DB::table('ai_presets')->insertGetId(['name' => 'test']);
        $this->preset = AiPreset::query()->findOrFail($id);

        // Real EmbeddingService (real cosine). Not a Mockery partial: Mockery
        // records every call's arguments, which would hold every scanned vector.
        $embedding = (new \ReflectionClass(new class extends EmbeddingService {
            public array $vectors = [];
            public ?string $model = null;
            public ?float $floor = null;
            public ?float $linkFloor = null;
            public function __construct() {}
            public function isAvailable(AiPreset $preset): bool { return true; }
            public function embed(string $text, AiPreset $preset): ?array { return $this->vectors[$text] ?? null; }
            public function embedBatch(array $texts, AiPreset $preset): array
            {
                return array_map(fn ($t) => $this->vectors[$t] ?? null, array_values($texts));
            }
            public function modelKey(AiPreset $preset): ?string { return $this->model; }
            public function threshold(AiPreset $preset, float $default): float
            {
                return $this->floor === null ? $default : max($default, $this->floor);
            }
            public function linkThreshold(AiPreset $preset, float $default): float
            {
                return $this->linkFloor ?? $default;
            }
        }))->newInstanceWithoutConstructor();
        $embedding->vectors = &$this->queryVectors;
        $embedding->model   = &$this->fakeModel;
        $embedding->floor   = &$this->fakeFloor;
        $embedding->linkFloor = &$this->fakeLinkFloor;

        $this->app->instance(EmbeddingService::class, $embedding);
        $this->app->instance(EmbeddingServiceInterface::class, $embedding);
    }

    /** Unit vector along one axis, optionally blended with another. */
    protected function axis(int $i, int $j = -1, float $mix = 0.0, int $dim = 8): array
    {
        $v = array_fill(0, $dim, 0.0);
        $v[$i] = 1.0 - $mix;
        if ($j >= 0) {
            $v[$j] = $mix;
        }
        return $v;
    }
}
