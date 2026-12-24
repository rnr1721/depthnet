<?php

namespace Tests\Feature\Usage;

use App\Contracts\Agent\Status\AgentStatusServiceInterface;
use App\Models\AiPreset;
use App\Models\ModelUsage;
use App\Services\Agent\Plugins\DTO\PluginExecutionContext;
use App\Services\Agent\Plugins\RhythmPlugin;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Usage\Concerns\UsesUsageDatabase;
use Tests\TestCase;

/** The "last cycle" line of the rhythm snapshot. */
class RhythmTokenSenseTest extends TestCase
{
    use UsesUsageDatabase;

    private AiPreset $agent;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpUsageDatabase();
        Schema::create('messages', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('preset_id');
            $t->string('role');
            $t->timestamps();
        });
        $this->travelTo('2026-12-24 12:00:00');
        $this->agent = $this->preset('Agent');
    }

    private function cycle(int $input, int $output, array $extra = []): void
    {
        ModelUsage::create($extra + [
            'preset_id' => $this->agent->id, 'cycle_id' => (string) Str::ulid(), 'phase' => 'generate',
            'provider' => 'x', 'model' => 'x', 'input' => $input, 'output' => $output, 'created_at' => now(),
        ]);
    }

    private function usualCycles(int $n = 10): void
    {
        foreach (range(1, $n) as $i) {
            $this->cycle(40000 + $i, 1000 + $i, ['created_at' => now()->subDay()]);
        }
    }

    private function snapshot(array $config): string
    {
        return app(RhythmPlugin::class)->show('', new PluginExecutionContext($this->agent, $config, true));
    }

    public function test_off_by_default(): void
    {
        $this->usualCycles();

        $this->assertStringNotContainsString('last cycle', $this->snapshot([]));
        $this->assertStringNotContainsString('last cycle', $this->snapshot(['token_sense' => 'off']));
    }

    public static function weights(): array
    {
        return [
            [10000, 1000, 'context much lighter than usual · answer as usual'],
            [28000, 1500, 'context lighter than usual · answer heavier than usual'],
            [40000, 9000, 'context as usual · answer much heavier than usual'],
        ];
    }

    #[DataProvider('weights')]
    public function test_as_a_feeling(int $input, int $output, string $expected): void
    {
        $this->usualCycles();
        $this->cycle($input, $output);

        $snapshot = $this->snapshot(['token_sense' => 'feel']);
        $this->assertStringContainsString('last cycle: ' . $expected, $snapshot);
    }

    public function test_it_does_not_pretend_to_know_the_usual_too_early(): void
    {
        $this->assertStringNotContainsString('last cycle', $this->snapshot(['token_sense' => 'feel']));

        $this->usualCycles(5);
        $this->assertStringContainsString('not lived enough cycles', $this->snapshot(['token_sense' => 'feel']));
    }

    public function test_as_numbers(): void
    {
        $this->usualCycles();
        $this->cycle(8200, 900);
        $this->cycle(48210, 2040);

        $this->assertStringContainsString(
            'last cycle: context 48k · answer 2k tokens · today 56k in, 2.9k out',
            $this->snapshot(['token_sense' => 'numbers'])
        );
    }

    public function test_helpers_other_agents_and_the_running_cycle_do_not_count(): void
    {
        $this->cycle(20000, 500);
        $this->cycle(999000, 1, ['phase' => 'rag_query']);
        $this->cycle(999000, 1, ['preset_id' => $this->preset('Other')->id]);
        $this->cycle(999000, 1, ['phase' => 'background', 'cycle_id' => null]);

        $status = app(AgentStatusServiceInterface::class);
        $status->beginCycle($this->agent->id);
        $this->cycle(999000, 1, ['cycle_id' => $status->currentCycle()['cycle_id']]);

        $line = $this->snapshot(['token_sense' => 'numbers']);
        $status->endCycle('waiting');

        $this->assertStringContainsString('context 20k · answer 500 tokens · today 20k in, 500 out', $line);
    }

    public function test_the_agent_is_told_what_the_line_means_only_when_it_is_there(): void
    {
        $plugin = app(RhythmPlugin::class);

        $this->assertStringNotContainsString('last cycle', implode(' ', $plugin->getInstructions([])));
        $this->assertStringNotContainsString('last cycle', $plugin->getToolSchema([])['description']);
        $this->assertStringContainsString('previous cycle', implode(' ', $plugin->getInstructions(['token_sense' => 'feel'])));
        $this->assertStringContainsString('previous cycle', $plugin->getToolSchema(['token_sense' => 'numbers'])['description']);
        $this->assertArrayHasKey('token_sense', $plugin->validateConfig(['token_sense' => 'loud']));
        $this->assertSame([], $plugin->validateConfig(['token_sense' => 'feel']));
    }

    public function test_a_missing_table_only_hides_the_line(): void
    {
        Schema::drop('model_usage');

        $snapshot = $this->snapshot(['token_sense' => 'feel']);
        $this->assertStringContainsString('today', $snapshot);
        $this->assertStringNotContainsString('last cycle', $snapshot);
    }
}
