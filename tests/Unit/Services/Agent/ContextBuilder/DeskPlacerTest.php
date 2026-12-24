<?php

namespace Tests\Unit\Services\Agent\ContextBuilder;

use App\Contracts\Agent\AiModelRequestInterface;
use App\Contracts\Agent\ShortcodeManagerServiceInterface;
use App\Models\AiPreset;
use App\Models\Message;
use App\Models\PresetPrompt;
use App\Services\Agent\ContextBuilder\DeskPlacer;
use App\Services\Agent\Providers\Traits\AiModelPromptTrait;
use Mockery;
use Psr\Log\NullLogger;
use Tests\TestCase;

/** The desk: data shown at the end of the request instead of the system prompt. */
class DeskPlacerTest extends TestCase
{
    private array $values = ['[[clock]]' => '10:00', '[[memo]]' => 'buy milk', '[[nothing]]' => ''];

    private function preset(string $content, ?string $desk): AiPreset
    {
        $preset     = new AiPreset();
        $preset->id = 7;
        $preset->setRelation('activePrompt', new PresetPrompt(['content' => $content, 'desk' => $desk]));

        return $preset;
    }

    private function shortcodes(): ShortcodeManagerServiceInterface
    {
        $m = Mockery::mock(ShortcodeManagerServiceInterface::class);
        $m->shouldReceive('processShortcodes')->andReturnUsing(fn (string $text) => strtr($text, $this->values));

        return $m;
    }

    private function place(array $context, ?string $desk): array
    {
        return (new DeskPlacer($this->shortcodes(), new NullLogger()))->place($context, $this->preset('I am', $desk));
    }

    private function turn(string $role, string $content, array $metadata = []): array
    {
        return ['role' => $role, 'content' => $content, 'metadata' => $metadata];
    }

    public function test_no_desk_changes_nothing(): void
    {
        $context = [$this->turn('user', 'goal', ['source' => Message::SOURCE_GOAL]), $this->turn('user', 'hi')];

        foreach ([null, '', "  \n"] as $empty) {
            $this->assertSame(['context' => $context, 'desk' => ''], $this->place($context, $empty));
        }
    }

    public function test_it_lies_before_the_last_turn_and_takes_the_goal_along(): void
    {
        $placed = $this->place([
            $this->turn('user', 'THE GOAL', ['source' => Message::SOURCE_GOAL]),
            $this->turn('user', 'a skill', ['source' => Message::SOURCE_SKILL]),
            $this->turn('user', 'do it'),
            $this->turn('assistant', 'done'),
            $this->turn('user', 'thanks'),
        ], "Time: [[clock]]\nMemo: [[memo]]");

        $contents = array_column($placed['context'], 'content');
        $this->assertSame(['a skill', 'do it', 'done', $placed['desk'], 'thanks'], $contents);
        $this->assertStringContainsString("THE GOAL\n\nTime: 10:00\nMemo: buy milk", $placed['desk']);
        $this->assertSame(Message::SOURCE_DESK, $placed['context'][3]['metadata']['source']);
    }

    public function test_the_history_stays_the_same_when_the_data_changes(): void
    {
        $history = [$this->turn('user', 'one'), $this->turn('assistant', 'two'), $this->turn('user', 'three')];
        $before  = $this->place($history, '[[clock]]')['context'];

        $this->values['[[clock]]'] = '10:01';
        $after = $this->place([...$history, $this->turn('assistant', 'four'), $this->turn('user', 'five')], '[[clock]]')['context'];

        $this->assertSame(array_slice($before, 0, 2), array_slice($after, 0, 2));
    }

    public function test_a_tool_call_is_not_torn_from_its_result(): void
    {
        $placed = $this->place([$this->turn('command', '', ['tool_calls_raw' => '{}']), $this->turn('result', 'ok')], '[[memo]]');

        $this->assertSame(['command', 'result', 'user'], array_column($placed['context'], 'role'));
    }

    public function test_an_empty_desk_is_not_shown(): void
    {
        $context = [$this->turn('user', 'hi')];

        $this->assertSame(['context' => $context, 'desk' => ''], $this->place($context, '[[nothing]]'));
    }

    public function test_a_failing_placeholder_leaves_the_context_alone(): void
    {
        $broken = Mockery::mock(ShortcodeManagerServiceInterface::class);
        $broken->shouldReceive('processShortcodes')->andThrow(new \RuntimeException('boom'));
        $context = [$this->turn('user', 'hi')];

        $this->assertSame(
            ['context' => $context, 'desk' => null],
            (new DeskPlacer($broken, new NullLogger()))->place($context, $this->preset('I am', '[[memo]]'))
        );
    }

    /** The agent takes it as an optional argument: unbound, it would silently get null. */
    public function test_it_is_bound_in_the_container(): void
    {
        $this->assertTrue($this->app->bound(DeskPlacer::class));
    }

    // ── The system prompt side ───────────────────────────────────────────────

    /** @return array{0: string, 1: string} what goes to the provider, what people see */
    private function systemPrompt(?string $desk, array $params): array
    {
        $seen    = '';
        $request = Mockery::mock(AiModelRequestInterface::class);
        $request->shouldReceive('getPreset')->andReturn($this->preset('I am ', $desk));
        $request->shouldReceive('getShortcodeManager')->andReturn($this->shortcodes());
        $request->shouldReceive('getAdditionalParam')->andReturnUsing(fn ($key, $default = null) => $params[$key] ?? $default);
        $request->shouldReceive('setResolvedSystemPrompt')->andReturnUsing(function (string $text) use (&$seen) {
            $seen = $text;
        });

        $engine = new class () {
            use AiModelPromptTrait;

            public array $config = [];

            public function run(AiModelRequestInterface $request): string
            {
                return $this->prepareMessage($request);
            }

            private function dumpPrompt(int $presetId, string $prompt): void
            {
            }
        };

        return [$engine->run($request), $seen];
    }

    public function test_the_system_prompt_does_not_repeat_a_placed_desk(): void
    {
        $this->assertSame(['I am ', "I am \n\nDESK TEXT"], $this->systemPrompt('[[memo]]', ['desk' => 'DESK TEXT']));
        $this->assertSame(['I am ', 'I am '], $this->systemPrompt('[[nothing]]', ['desk' => '']));
        $this->assertSame(['I am ', 'I am '], $this->systemPrompt(null, []));
    }

    public function test_a_caller_that_knows_nothing_of_the_desk_still_gets_its_data(): void
    {
        $this->assertSame("I am \n\nbuy milk", $this->systemPrompt('[[memo]]', [])[0]);
        $this->assertSame('other', $this->systemPrompt('[[memo]]', ['system_prompt_override' => 'other'])[0]);
    }
}
