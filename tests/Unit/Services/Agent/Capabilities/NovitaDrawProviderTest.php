<?php

namespace Tests\Unit\Services\Agent\Capabilities;

use App\Services\Agent\Capabilities\Draw\DTO\DrawRequest;
use App\Services\Agent\Capabilities\Draw\Drivers\NovitaDrawProvider;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Novita: images/generations for any catalog model, plus the routes that
 * remain of its own (Seedream 4.0, a custom queued endpoint) — and clear
 * reasons when Novita says no.
 */
class NovitaDrawProviderTest extends TestCase
{
    private const PNG_B64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    private function provider(HttpFactory $http, array $config): NovitaDrawProvider
    {
        return new NovitaDrawProvider($http, new NullLogger(), $config + ['api_key' => 'k', 'timeout' => 20]);
    }

    private function png(): string
    {
        return base64_decode(self::PNG_B64);
    }

    public function test_any_model_goes_to_images_generations_and_returns_base64(): void
    {
        $http = new HttpFactory();
        $http->fake(['api.novita.ai/openai/v1/images/generations' => HttpFactory::response([
            'data' => [['b64_json' => self::PNG_B64, 'output_format' => 'png']],
        ])]);

        $result = $this->provider($http, ['model' => 'ming-image-0.1-design'])->draw(new DrawRequest('a fox', 768, 1024));

        $this->assertTrue($result->success, (string) $result->error);
        $this->assertSame('image/png', $result->image->getMimeType());
        $body = $http->recorded()[0][0]->data();
        $this->assertSame('ming-image-0.1-design', $body['model']);
        // short side raised to 1024, aspect kept, multiples of 8
        $this->assertSame('1024x1368', $body['size']);
        $this->assertSame('b64_json', $body['response_format']);
        $this->assertFalse($body['watermark']);
        $this->assertSame('Bearer k', $http->recorded()[0][0]->header('Authorization')[0]);
    }

    public function test_url_answers_are_downloaded_and_extras_dropped_when_rejected(): void
    {
        $http = new HttpFactory();
        $calls = 0;
        $http->fake(function (Request $r) use (&$calls) {
            if (str_ends_with($r->url(), '/openai/v1/images/generations')) {
                $calls++;
                return isset($r->data()['watermark'])
                    ? HttpFactory::response(['error' => ['message' => 'unknown field watermark']], 400)
                    : HttpFactory::response(['data' => [['url' => 'https://cdn.novita.ai/x.png']]]);
            }
            return HttpFactory::response($this->png(), 200, ['Content-Type' => 'image/png']);
        });

        $result = $this->provider($http, ['model' => 'some/other-model'])->draw(new DrawRequest('a fox'));

        $this->assertTrue($result->success, (string) $result->error);
        $this->assertSame(2, $calls);
        $this->assertSame('some/other-model', $result->meta['model']);
    }

    public function test_seedream_keeps_its_own_route(): void
    {
        $http = new HttpFactory();
        $http->fake([
            'api.novita.ai/v3/seedream-4.0' => HttpFactory::response(['images' => ['https://cdn.novita.ai/s.png']]),
            'cdn.novita.ai/*' => HttpFactory::response($this->png(), 200, ['Content-Type' => 'image/png']),
        ]);

        $result = $this->provider($http, ['model' => 'seedream-4.0'])->draw(new DrawRequest('a fox', 512, 512));

        $this->assertTrue($result->success, (string) $result->error);
        $body = $http->recorded()[0][0]->data();
        $this->assertSame('1024x1024', $body['size']);
        $this->assertFalse($body['watermark']);
    }

    public function test_custom_queued_endpoint_is_polled(): void
    {
        $http = new HttpFactory();
        $http->fake([
            'api.novita.ai/v3/async/hunyuan-image-3' => HttpFactory::response(['task_id' => 't2']),
            'api.novita.ai/v3/async/task-result*' => HttpFactory::response(['task' => ['status' => 'TASK_STATUS_SUCCEED'],
                'images' => [['image_url' => 'https://cdn.novita.ai/h.png']]]),
            'cdn.novita.ai/*' => HttpFactory::response($this->png(), 200, ['Content-Type' => 'image/png']),
        ]);

        $result = $this->provider($http, ['model' => 'custom', 'custom_endpoint' => '/v3/async/hunyuan-image-3'])
            ->draw(new DrawRequest('a fox'));

        $this->assertTrue($result->success, (string) $result->error);
        $this->assertSame('/v3/async/hunyuan-image-3', $result->meta['model']);
    }

    public function test_reasons_for_retired_routes_and_bad_keys(): void
    {
        $http = new HttpFactory();
        $http->fake(['*' => HttpFactory::response('<html><head><title>503 Service Temporarily Unavailable</title></head></html>', 503)]);
        $r = $this->provider($http, ['model' => 'ming-image-0.1-design'])->draw(new DrawRequest('a fox'));
        $this->assertFalse($r->success);
        $this->assertStringContainsString('not available at Novita right now', $r->error);
        $this->assertStringNotContainsString('<html', $r->error);

        $http = new HttpFactory();
        $http->fake(['*' => HttpFactory::response(['error' => 'route not found'], 404)]);
        $r = $this->provider($http, ['model' => 'custom', 'custom_endpoint' => '/v3/async/gone'])->draw(new DrawRequest('a fox'));
        $this->assertStringContainsString('endpoint not found', $r->error);
        $this->assertStringContainsString('route not found', $r->error);

        $http = new HttpFactory();
        $http->fake(['*' => HttpFactory::response(['message' => 'bad key'], 401)]);
        $r = $this->provider($http, ['model' => 'ming-image-0.1-design'])->draw(new DrawRequest('a fox'));
        $this->assertStringContainsString('invalid or missing API key', $r->error);
    }

    public function test_model_list_puts_image_models_and_special_routes_first(): void
    {
        $http = new HttpFactory();
        $http->fake(['api.novita.ai/openai/v1/models' => HttpFactory::response(['data' => [
            ['id' => 'deepseek/deepseek-v3', 'title' => 'DeepSeek V3'],
            ['id' => 'ming-image-0.1-design', 'title' => 'Ming Image'],
            ['id' => 'qwen/qwen3-30b', 'title' => 'Qwen3'],
        ]])]);

        $ids = array_column($this->provider($http, [])->listModels(), 'id');

        $this->assertSame(['ming-image-0.1-design', 'seedream-4.0', 'custom', 'deepseek/deepseek-v3', 'qwen/qwen3-30b'], $ids);
        $this->assertSame(['seedream-4.0', 'custom'], array_column($this->provider(new HttpFactory(), ['api_key' => ''])->listModels(), 'id'));
    }

    public function test_validation(): void
    {
        $p = $this->provider(new HttpFactory(), []);
        $this->assertArrayHasKey('custom_endpoint', $p->validateConfig(['api_key' => 'k', 'model' => 'custom', 'custom_endpoint' => 'http://evil']));
        $this->assertArrayHasKey('model', $p->validateConfig(['api_key' => 'k', 'model' => 'a b; rm']));
        $this->assertSame([], $p->validateConfig(['api_key' => 'k', 'model' => 'ming-image-0.1-design']));
        $this->assertSame([], $p->validateConfig(['api_key' => 'k', 'model' => 'custom', 'custom_endpoint' => '/v3/async/hunyuan-image-3']));
    }
}
