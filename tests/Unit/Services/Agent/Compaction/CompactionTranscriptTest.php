<?php

namespace Tests\Unit\Services\Agent\Compaction;

use App\Contracts\Agent\CommandInstructionBuilderInterface;
use App\Contracts\Agent\ContextModeResolverInterface;
use App\Contracts\Agent\Journal\JournalServiceInterface;
use App\Contracts\Agent\Memory\MemoryServiceInterface;
use App\Contracts\Agent\Models\AIModelEngineInterface;
use App\Contracts\Agent\Models\PresetRegistryInterface;
use App\Contracts\Agent\Models\PresetServiceInterface;
use App\Contracts\Agent\PluginRegistryInterface;
use App\Contracts\Agent\Plugins\PluginMetadataServiceInterface;
use App\Contracts\Agent\ShortcodeManagerServiceInterface;
use App\Models\AiPreset;
use App\Models\Message;
use App\Services\Agent\CommandParser;
use App\Services\Agent\Compaction\CompactionService;
use App\Services\Agent\ToolCallParser;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Facade;
use Mockery;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * compact() end to end over real rows (SQLite): the compressor input carries
 * the tool results in both persistence modes, including the result of the
 * very last turn, and the recap carries the ledger (and, in work mode, the
 * verbatim last steps) next to the retold part.
 */
class CompactionTranscriptTest extends TestCase
{
    private const PRESET = 7;
    private const COMPRESSOR = 9;

    private ?string $compressorInput = null;

    protected function setUp(): void
    {
        $capsule = new Capsule();
        $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $capsule->setAsGlobal();
        $capsule->bootEloquent();
        $app = new \Illuminate\Container\Container();
        $app->instance('db', $capsule->getDatabaseManager());
        Facade::setFacadeApplication($app);

        Capsule::schema()->create('messages', function (Blueprint $t) {
            $t->id();
            $t->string('role');
            $t->text('content');
            $t->unsignedBigInteger('from_user_id')->nullable();
            $t->unsignedBigInteger('preset_id')->nullable();
            $t->boolean('is_visible_to_user')->default(true);
            $t->boolean('compacted')->default(false);
            $t->json('metadata')->nullable();
            $t->text('system_prompt')->nullable();
            $t->timestamps();
        });
    }

    protected function tearDown(): void
    {
        Mockery::close();
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
    }

    private function add(string $role, string $content, array $metadata = []): Message
    {
        return Message::create([
            'role' => $role, 'content' => $content, 'preset_id' => self::PRESET,
            'is_visible_to_user' => true, 'metadata' => $metadata,
        ]);
    }

    private const WORK_COMPRESSOR = 10;

    private ?int $usedCompressor = null;

    /** @var array<string,mixed> plugin metadata, "ns.key" => value */
    public array $meta = [];

    private function service(bool $extended, bool $workActive = true): CompactionService
    {
        $compressor = new AiPreset();
        $compressor->forceFill(['id' => self::COMPRESSOR, 'is_active' => true]);
        $work = new AiPreset();
        $work->forceFill(['id' => self::WORK_COMPRESSOR, 'is_active' => $workActive]);

        $presets = Mockery::mock(PresetServiceInterface::class);
        $presets->shouldReceive('findById')->with(self::COMPRESSOR)->andReturn($compressor);
        $presets->shouldReceive('findById')->with(self::WORK_COMPRESSOR)->andReturn($work);

        $engine = Mockery::mock(AIModelEngineInterface::class);
        $engine->shouldReceive('generate')->andReturnUsing(function ($request) {
            $this->usedCompressor  = $request->preset->getId();
            $this->compressorInput = $request->context[0]['content'];
            $response = Mockery::mock(\App\Contracts\Agent\AiModelResponseInterface::class);
            $response->shouldReceive('isError')->andReturn(false);
            $response->shouldReceive('getResponse')->andReturn('I read my note and looked at the uptime code.');
            return $response;
        });
        $registry = Mockery::mock(PresetRegistryInterface::class);
        $registry->shouldReceive('createInstance')->andReturn($engine);

        $journal = Mockery::mock(JournalServiceInterface::class);
        $journal->shouldReceive('addEntry')->andReturn(['success' => true]);

        $mode = Mockery::mock(ContextModeResolverInterface::class);
        $mode->shouldReceive('isExtended')->andReturn($extended);

        return new CompactionService(
            new Message(),
            $presets,
            $registry,
            $journal,
            Mockery::mock(MemoryServiceInterface::class),
            Mockery::mock(CommandInstructionBuilderInterface::class),
            Mockery::mock(ShortcodeManagerServiceInterface::class),
            $this->metadataFake(),
            $mode,
            Mockery::mock(PluginRegistryInterface::class)->shouldIgnoreMissing(),
            new NullLogger(),
            new CommandParser(),
            new ToolCallParser(new NullLogger()),
        );
    }

    private function preset(?int $work = null): AiPreset
    {
        $p = new AiPreset();
        $p->forceFill(['id' => self::PRESET, 'compressor_preset_id' => self::COMPRESSOR, 'compressor_extended_preset_id' => $work]);
        return $p;
    }

    public function metadataFake(): PluginMetadataServiceInterface
    {
        $m = Mockery::mock(PluginMetadataServiceInterface::class);
        $m->shouldReceive('get')->andReturnUsing(fn ($p, $ns, $k, $d = null) => $this->meta["{$ns}.{$k}"] ?? $d);
        $m->shouldReceive('set')->andReturnUsing(function ($p, $ns, $k, $v) { $this->meta["{$ns}.{$k}"] = $v; return true; });
        $m->shouldReceive('remove')->andReturnUsing(function ($p, $ns, $k) { unset($this->meta["{$ns}.{$k}"]); return true; });
        return $m;
    }

    public function test_work_mode_uses_its_own_compressor_normal_mode_the_main_one(): void
    {
        $this->add('user', 'Привет');
        $this->add('assistant', 'Привет!');
        $this->service(true)->compact($this->preset(self::WORK_COMPRESSOR));
        $this->assertSame(self::WORK_COMPRESSOR, $this->usedCompressor);

        $this->add('user', 'Ещё');
        $this->add('assistant', 'Да.');
        $this->service(false)->compact($this->preset(self::WORK_COMPRESSOR));
        $this->assertSame(self::COMPRESSOR, $this->usedCompressor);
    }

    public function test_inactive_work_compressor_falls_back_to_the_main_one(): void
    {
        $this->add('user', 'Привет');
        $this->add('assistant', 'Привет!');

        $this->assertNotNull($this->service(true, false)->compact($this->preset(self::WORK_COMPRESSOR)));
        $this->assertSame(self::COMPRESSOR, $this->usedCompressor);
    }

    public function test_fold_resets_the_notice(): void
    {
        $this->meta = ['compaction.notice_given' => true, 'compaction.notice_pending' => 'x'];
        $this->add('user', 'Привет');
        $this->add('assistant', 'Привет!');

        $this->service(true)->compact($this->preset());

        $this->assertSame([], $this->meta);
    }

    private function toolCall(string $command, string $id): void
    {
        $raw = json_encode(['tool_calls' => [[
            'id' => $id, 'type' => 'function',
            'function' => ['name' => 'terminal', 'arguments' => json_encode(['method' => 'execute', 'content' => $command])],
        ]]]);
        $this->add('command', $raw, ['tool_calls_raw' => $raw]);
    }

    private function toolResult(string $output, string $id): void
    {
        $this->add('result', "```system_command_results\n\n⚡ SUCCESS: terminal \n\n{$output}\n\n```", [
            'tool_results' => [['tool_call_id' => $id, 'content' => $output, 'is_error' => false]],
        ]);
    }

    public function test_tool_calls_mode_fold_sees_results_and_quotes_last_steps(): void
    {
        $this->add('user', 'Continue', ['kind' => Message::KIND_CONTINUE]);
        $this->toolCall('cat ~/notes/honest_audit_decision.md', 'a');
        $this->toolResult('Eugene handed the project back to me.', 'a');
        $this->toolCall('cat ~/notes/honest_audit_decision.md', 'b');
        $this->toolResult('Eugene handed the project back to me.', 'b');
        $this->toolCall("grep -n 'return null' src/update.ts", 'c');
        $this->toolResult('199:    return null;', 'c'); // result of the LAST turn — past the fold range

        $recap = $this->service(true)->compact($this->preset());

        $this->assertNotNull($recap);
        $this->assertStringContainsString('Eugene handed the project back to me.', $this->compressorInput);
        $this->assertStringContainsString('199:    return null;', $this->compressorInput);
        $this->assertStringNotContainsString('USER: Continue', $this->compressorInput);

        $body = $recap->content;
        $this->assertStringContainsString('I read my note and looked at the uptime code.', $body);
        $this->assertStringContainsString('- terminal: cat ~/notes/honest_audit_decision.md ×2', $body);
        $this->assertStringContainsString('My last 2 step(s) before the fold, verbatim', $body);
        $this->assertStringContainsString('199:    return null;', $body);

        // Marking is unchanged: everything up to the last agent turn is folded,
        // the trailing result row stays out of the range (as before).
        $this->assertSame(0, Message::where('compacted', false)->where('role', 'command')->count());
        $this->assertSame(1, Message::where('compacted', false)->where('role', 'result')->count());
    }

    public function test_tag_mode_fold_reads_system_result_rows(): void
    {
        $this->add('assistant', "Checking.\n[terminal]ls ~/work[/terminal]");
        $this->add('system', "```system_command_results\n\n⚡ SUCCESS: terminal \n\nhonesty-sample\n\n```");
        $this->add('user', 'What did you find?');
        $this->add('assistant', "Let me check the notes.\n[terminal]ls ~/notes[/terminal]");
        $this->add('system', "```system_command_results\n\n⚡ SUCCESS: terminal \n\nhonest_audit_decision.md\n\n```");

        $recap = $this->service(false)->compact($this->preset());

        $this->assertStringContainsString('RESULT: ⚡ SUCCESS: terminal', $this->compressorInput);
        $this->assertStringContainsString('honesty-sample', $this->compressorInput);
        $this->assertStringContainsString('honest_audit_decision.md', $this->compressorInput);

        // Normal (subjective) mode: ledger yes, verbatim steps no.
        $this->assertStringContainsString('- terminal: ls ~/work', $recap->content);
        $this->assertStringNotContainsString('verbatim', $recap->content);
    }

    public function test_conversation_without_actions_gets_a_plain_recap(): void
    {
        $this->add('user', 'Как ты?');
        $this->add('assistant', 'Думаю про окно.');

        $recap = $this->service(true)->compact($this->preset());

        $this->assertStringNotContainsString('Recorded by the system', $recap->content);
        $this->assertStringNotContainsString('verbatim', $recap->content);
    }
}
