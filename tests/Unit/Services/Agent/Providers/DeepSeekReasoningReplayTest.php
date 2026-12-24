<?php

namespace Tests\Unit\Services\Agent\Providers;

use App\Contracts\Agent\AiModelRequestInterface;
use App\Contracts\Agent\ShortcodeManagerServiceInterface;
use App\Models\AiPreset;
use App\Services\Agent\Providers\DeepSeekModel;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

/**
 * Thinking mode 400s when an earlier tool-call turn carries no
 * reasoning_content. The provider replays such turns as plain text and
 * retries once instead of failing the cycle.
 */
class DeepSeekReasoningReplayTest extends TestCase
{
    private function request(): AiModelRequestInterface
    {
        $preset = Mockery::mock(AiPreset::class);
        $preset->shouldReceive('getId')->andReturn(999999);
        $preset->shouldReceive('getSystemPrompt')->andReturn('sys');
        $preset->shouldReceive('getDesk')->andReturn('');

        $shortcodes = Mockery::mock(ShortcodeManagerServiceInterface::class);
        $shortcodes->shouldReceive('processShortcodes')->andReturnUsing(fn ($t) => $t);

        $call = ['id' => 'call_1', 'type' => 'function', 'function' => ['name' => 'memory', 'arguments' => '{}']];

        $request = Mockery::mock(AiModelRequestInterface::class);
        $request->shouldReceive('getPreset')->andReturn($preset);
        $request->shouldReceive('getShortcodeManager')->andReturn($shortcodes);
        $request->shouldReceive('setResolvedSystemPrompt');
        $request->shouldReceive('getResolvedSystemPrompt')->andReturn('sys');
        $request->shouldReceive('getAdditionalParam')->andReturnUsing(fn ($k, $d = null) => $d);
        $request->shouldReceive('getContext')->andReturn([
            ['role' => 'user', 'content' => 'hi'],
            // A tool-call turn saved without reasoning_content.
            ['role' => 'command', 'content' => '', 'metadata' => [
                'tool_calls_raw' => json_encode(['tool_calls' => [$call]]),
            ]],
            ['role' => 'result', 'content' => '', 'metadata' => [
                'tool_results' => [['tool_call_id' => 'call_1', 'content' => 'remembered']],
            ]],
            ['role' => 'user', 'content' => 'and now?'],
        ]);

        return $request;
    }

    private function model(): DeepSeekModel
    {
        return new DeepSeekModel(
            $this->app->make(HttpFactory::class),
            $this->app->make('log'),
            $this->app->make('cache'),
            ['api_key' => 'test', 'model' => 'deepseek-flash', 'server_url' => 'https://api.deepseek.test/chat/completions'],
        );
    }

    public function test_reasonless_tool_turns_are_replayed_as_text_and_the_call_succeeds(): void
    {
        config(['ai.global.retry.delays_ms' => []]);

        Http::fakeSequence('api.deepseek.test/*')
            ->push(['error' => ['message' => 'The `reasoning_content` in the thinking mode must be passed back to the API.']], 400)
            ->push([
                'choices' => [['finish_reason' => 'stop', 'message' => ['role' => 'assistant', 'content' => 'all good']]],
                'usage'   => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2],
            ], 200);

        $response = $this->model()->generate($this->request());

        $this->assertFalse($response->isError());
        $this->assertStringContainsString('all good', $response->getResponse());

        $sent = Http::recorded()->map(fn ($pair) => $pair[0])->values();
        $this->assertCount(2, $sent);

        /** @var Request $retry */
        $retry    = $sent[1];
        $messages = $retry->data()['messages'];

        foreach ($messages as $m) {
            $this->assertArrayNotHasKey('tool_calls', $m, 'no structured tool call left without reasoning');
            $this->assertNotSame('tool', $m['role'], 'no orphan tool message');
        }
        $this->assertTrue(collect($messages)->contains(fn ($m) => ($m['content'] ?? '') === 'remembered'));

        // The first attempt still sent the structured form.
        $this->assertTrue(collect($sent[0]->data()['messages'])->contains(fn ($m) => isset($m['tool_calls'])));
    }

    public function test_other_400s_are_not_retried(): void
    {
        config(['ai.global.retry.delays_ms' => []]);

        Http::fakeSequence('api.deepseek.test/*')
            ->push(['error' => ['message' => 'Invalid model']], 400);

        $response = $this->model()->generate($this->request());

        $this->assertTrue($response->isError());
        $this->assertCount(1, Http::recorded());
    }
}
