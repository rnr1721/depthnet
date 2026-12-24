<?php

namespace Tests\Unit\Services\Agent\Providers;

use App\Contracts\Agent\AiModelRequestInterface;
use App\Contracts\Agent\ShortcodeManagerServiceInterface;
use App\Models\AiPreset;
use App\Services\Agent\Providers\DeepSeekModel;
use App\Services\Agent\Providers\NovitaModel;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

/**
 * Thinking / reasoning-effort selectors: sent only when chosen, with the
 * exact field names the APIs expect, and extra_body still wins.
 */
class ThinkingControlsTest extends TestCase
{
    private function request(): AiModelRequestInterface
    {
        $preset = Mockery::mock(AiPreset::class);
        $preset->shouldReceive('getId')->andReturn(999999);
        $preset->shouldReceive('getSystemPrompt')->andReturn('sys');
        $preset->shouldReceive('getDesk')->andReturn('');

        $shortcodes = Mockery::mock(ShortcodeManagerServiceInterface::class);
        $shortcodes->shouldReceive('processShortcodes')->andReturnUsing(fn ($t) => $t);

        $request = Mockery::mock(AiModelRequestInterface::class);
        $request->shouldReceive('getPreset')->andReturn($preset);
        $request->shouldReceive('getShortcodeManager')->andReturn($shortcodes);
        $request->shouldReceive('setResolvedSystemPrompt');
        $request->shouldReceive('getResolvedSystemPrompt')->andReturn('sys');
        $request->shouldReceive('getAdditionalParam')->andReturnUsing(fn ($k, $d = null) => $d);
        $request->shouldReceive('getContext')->andReturn([['role' => 'user', 'content' => 'hi']]);

        return $request;
    }

    private function ok(): array
    {
        return [
            'choices' => [['finish_reason' => 'stop', 'message' => ['role' => 'assistant', 'content' => 'ok']]],
            'usage'   => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2],
        ];
    }

    private function sentBody(): array
    {
        return Http::recorded()->first()[0]->data();
    }

    private function deepseek(array $config): array
    {
        Http::fake(['api.deepseek.test/*' => Http::response($this->ok(), 200)]);
        (new DeepSeekModel(
            $this->app->make(HttpFactory::class),
            $this->app->make('log'),
            $this->app->make('cache'),
            ['api_key' => 'test', 'model' => 'deepseek-v4-pro', 'server_url' => 'https://api.deepseek.test/chat/completions'] + $config,
        ))->generate($this->request());

        return $this->sentBody();
    }

    private function novita(array $config): array
    {
        Http::fake(['api.novita.test/*' => Http::response($this->ok(), 200)]);
        (new NovitaModel(
            $this->app->make(HttpFactory::class),
            $this->app->make('log'),
            $this->app->make('cache'),
            ['api_key' => 'test', 'model' => 'qwen/qwen3.8-flash', 'server_url' => 'https://api.novita.test/openai/v1/chat/completions'] + $config,
        ))->generate($this->request());

        return $this->sentBody();
    }

    public function test_deepseek_sends_nothing_when_not_set(): void
    {
        $body = $this->deepseek([]);

        $this->assertArrayNotHasKey('thinking', $body);
        $this->assertArrayNotHasKey('reasoning_effort', $body);
    }

    public function test_deepseek_sends_thinking_and_effort_when_chosen(): void
    {
        $body = $this->deepseek(['thinking' => 'enabled', 'reasoning_effort' => 'max']);

        $this->assertSame(['type' => 'enabled'], $body['thinking']);
        $this->assertSame('max', $body['reasoning_effort']);
    }

    public function test_deepseek_extra_body_overrides_the_selectors(): void
    {
        $body = $this->deepseek(['reasoning_effort' => 'high', 'extra_body' => '{"reasoning_effort": "max"}']);

        $this->assertSame('max', $body['reasoning_effort']);
    }

    public function test_deepseek_rejects_unknown_values(): void
    {
        $model  = new DeepSeekModel($this->app->make(HttpFactory::class), $this->app->make('log'), $this->app->make('cache'), []);
        $errors = $model->validateConfig(['api_key' => 'x', 'model' => 'm', 'thinking' => 'maybe', 'reasoning_effort' => 'extreme']);

        $this->assertArrayHasKey('thinking', $errors);
        $this->assertArrayHasKey('reasoning_effort', $errors);
    }

    public function test_deepseek_defaults_are_v4(): void
    {
        $model  = new DeepSeekModel($this->app->make(HttpFactory::class), $this->app->make('log'), $this->app->make('cache'), []);
        $fields = $model->getConfigFields();

        $this->assertSame(DeepSeekModel::MAX_OUTPUT_TOKENS, $fields['max_tokens']['max']);
        $this->assertStringContainsString('1M', $model->getDescription());
        $this->assertSame('deepseek-v4-pro', $model->getRecommendedPresets()[0]['config']['model']);
    }

    public function test_novita_sends_nothing_when_not_set(): void
    {
        $this->assertArrayNotHasKey('enable_thinking', $this->novita([]));
    }

    public function test_novita_disabled_thinking_is_a_real_boolean(): void
    {
        $this->assertFalse($this->novita(['enable_thinking' => 'false'])['enable_thinking']);
    }

    public function test_novita_enabled_thinking_is_a_real_boolean(): void
    {
        $this->assertTrue($this->novita(['enable_thinking' => 'true'])['enable_thinking']);
    }

    public function test_thinking_flag_normalisation(): void
    {
        $this->assertNull(NovitaModel::thinkingFlag(''));
        $this->assertNull(NovitaModel::thinkingFlag(null));
        $this->assertTrue(NovitaModel::thinkingFlag('true'));
        $this->assertFalse(NovitaModel::thinkingFlag(false));
    }
}
