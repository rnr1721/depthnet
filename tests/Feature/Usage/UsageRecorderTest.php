<?php

namespace Tests\Feature\Usage;

use App\Contracts\Agent\Status\AgentStatusServiceInterface;
use App\Contracts\Agent\Usage\UsageRecorderInterface;
use App\Models\ModelUsage;
use App\Services\Agent\Providers\Traits\RetriesTransientErrors;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Usage\Concerns\UsesUsageDatabase;
use Tests\TestCase;

/**
 * Every finished model call leaves a row: who it was made for, what it used,
 * and "unknown" stays unknown instead of turning into zero.
 */
class UsageRecorderTest extends TestCase
{
    use UsesUsageDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpUsageDatabase();
    }

    /** An engine reduced to its usage reporting. */
    private function engine(?int $presetId = null, ?float $cost = null): object
    {
        return new class ($presetId, $cost) {
            use RetriesTransientErrors;

            public string $model = 'deepseek-flash';

            public function __construct(protected ?int $requestPresetId, private ?float $cost)
            {
            }

            public function getName(): string
            {
                return 'deepseek';
            }

            public function report(array $usage): void
            {
                $this->reportUsage($usage);
            }

            protected function reportedCost(array $usage): ?float
            {
                return $this->cost;
            }
        };
    }

    public function test_a_call_inside_a_cycle_belongs_to_the_agent_not_to_its_helper(): void
    {
        $agent  = $this->preset('Agent');
        $voice  = $this->preset('Voice');
        $status = app(AgentStatusServiceInterface::class);

        $status->beginCycle($agent->id);
        $status->track('context', null, fn () => $status->track('voice', 'Voice', fn () => $this->engine($voice->id)->report([
            'prompt_tokens'           => 1000,
            'completion_tokens'       => 50,
            'prompt_cache_hit_tokens' => 900,
        ])));
        $status->track('generate', null, fn () => $this->engine($agent->id)->report([
            'prompt_tokens'     => 2000,
            'completion_tokens' => 10,
        ]));
        $status->endCycle('waiting');

        [$first, $second] = ModelUsage::orderBy('id')->get()->all();

        $this->assertSame($agent->id, $first->preset_id);
        $this->assertSame('Agent', $first->preset_name);
        $this->assertSame('voice', $first->phase);
        $this->assertSame([1000, 50, 900], [$first->input, $first->output, $first->cache_read]);

        $this->assertSame('generate', $second->phase);
        $this->assertNull($second->cache_read, 'the provider said nothing about the cache');
        $this->assertNotNull($first->cycle_id);
        $this->assertSame($first->cycle_id, $second->cycle_id);
    }

    public function test_a_call_outside_a_cycle_is_recorded_for_the_engines_preset(): void
    {
        $preset = $this->preset('Defrag');

        $this->engine($preset->id)->report(['prompt_tokens' => 10, 'completion_tokens' => 1]);

        $row = ModelUsage::sole();
        $this->assertSame($preset->id, $row->preset_id);
        $this->assertSame(ModelUsage::PHASE_BACKGROUND, $row->phase);
        $this->assertNull($row->cycle_id);
        $this->assertNull($row->cost);
    }

    public function test_anthropic_usage_counts_cached_parts_as_input(): void
    {
        $this->engine()->report([
            'input_tokens'                => 100,
            'output_tokens'               => 20,
            'cache_read_input_tokens'     => 700,
            'cache_creation_input_tokens' => 200,
        ]);

        $row = ModelUsage::sole();
        $this->assertSame([1000, 700, 200], [$row->input, $row->cache_read, $row->cache_write]);
        $this->assertNull($row->preset_id);
    }

    public function test_a_price_reported_by_the_provider_is_kept(): void
    {
        $this->engine(null, 0.0123)->report(['prompt_tokens' => 10, 'completion_tokens' => 1]);

        $row = ModelUsage::sole();
        $this->assertEqualsWithDelta(0.0123, $row->cost, 1e-9);
        $this->assertSame(ModelUsage::COST_FROM_PROVIDER, $row->cost_source);
    }

    public function test_spend_survives_a_deleted_preset(): void
    {
        $preset = $this->preset('Spawn');
        $this->engine($preset->id)->report(['prompt_tokens' => 10, 'completion_tokens' => 1]);

        DB::table('ai_presets')->delete();

        $row = ModelUsage::sole();
        $this->assertNull($row->preset_id);
        $this->assertSame('Spawn', $row->preset_name);
    }

    public function test_a_broken_table_never_breaks_the_call(): void
    {
        Schema::drop('model_usage');

        app(UsageRecorderInterface::class)->record('deepseek', 'x', [
            'input' => 1, 'output' => 1, 'reasoning' => 0, 'cache_read' => null, 'cache_write' => null,
        ]);

        $this->assertFalse(Schema::hasTable('model_usage'));
    }
}
