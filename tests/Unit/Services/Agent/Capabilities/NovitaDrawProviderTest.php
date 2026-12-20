<?php

namespace Tests\Unit\Services\Agent\Capabilities;

use App\Services\Agent\Capabilities\Draw\DTO\DrawRequest;
use App\Services\Agent\Capabilities\Draw\Drivers\NovitaDrawProvider;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Each Novita image model is its own endpoint with its own request and
 * answer shape; the driver must speak each one, and say clearly why when
 * something goes wrong.
 */
class NovitaDrawProviderTest extends TestCase
{
    private const PNG = "\x89PNG\r\n\x1a\nfake-png-bytes";

    private function provider(HttpFactory $http, array $config): NovitaDrawProvider
    {
        return new NovitaDrawProvider($http, new NullLogger(), $config + ['api_key' => 'k', 'timeout' => 20]);
    }

    public function test_qwen_image_posts_size_star_and_polls_task_result(): void
    {
        $http = new HttpFactory();
        $polls = 0;
        $http->fake(function (Request $r) use (&$polls) {
            if (str_ends_with($r->url(), '/v3/async/qwen-image-txt2img')) {
                return HttpFactory::response(['task_id' => 't1']);
            }
            if (str_contains($r->url(), '/v3/async/task-result')) {
                $polls++;
                return $polls < 2
                    ? HttpFactory::response(['task' => ['status' => 'TASK_STATUS_PROCESSING']])
                    : HttpFactory::response(['task' => ['status' => 'TASK_STATUS_SUCCEED'],
                        'images' => [['image_url' => 'https://cdn.novita.ai/x.png', 'image_type' => 'png']]]);
            }
            if ($r->url() === 'https://cdn.novita.ai/x.png') {
                return HttpFactory::response(self::PNG, 200, ['Content-Type' => 'image/png']);
            }
            return HttpFactory::response('unexpected ' . $r->url(), 500);
        });

        $result = $this->provider($http, ['model' => 'qwen-image'])->draw(new DrawRequest('a fox', 2000, 1000));

        $this->assertTrue($result->success, (string) $result->error);
        $this->assertSame('image/png', $result->image->getMimeType());
        // long side clamped to 1536, aspect kept, multiples of 8
        $this->assertSame([1536, 768], [$result->meta['width'], $result->meta['height']]);

        $post = collect($http->recorded())->first(fn ($p) => str_ends_with($p[0]->url(), 'qwen-image-txt2img'))[0];
        $this->assertSame('1536*768', $post['size']);
        $this->assertSame('Bearer k', $post->header('Authorization')[0]);
        $this->assertSame(2, $polls);
    }

    public function test_flux_is_synchronous_with_width_height_and_seed(): void
    {
        $http = new HttpFactory();
        $http->fake([
            'api.novita.ai/v3beta/flux-1-schnell' => HttpFactory::response(['images' => [['image_url' => 'https://cdn.novita.ai/f.png']]]),
            'cdn.novita.ai/*' => HttpFactory::response(self::PNG, 200, ['Content-Type' => 'image/png']),
        ]);

        $result = $this->provider($http, ['model' => 'flux-1-schnell'])->draw(new DrawRequest('a fox', 512, 512, 42));

        $this->assertTrue($result->success, (string) $result->error);
        $this->assertSame(42, $result->meta['seed']);
        $body = $http->recorded()[0][0]->data();
        $this->assertSame([512, 512, 1, 42], [$body['width'], $body['height'], $body['image_num'], $body['seed']]);
    }

    public function test_seedream_gets_at_least_a_megapixel_and_no_watermark(): void
    {
        $http = new HttpFactory();
        $http->fake([
            'api.novita.ai/v3/seedream-4.0' => HttpFactory::response(['images' => ['https://cdn.novita.ai/s.jpeg']]),
            'cdn.novita.ai/*' => HttpFactory::response(self::PNG, 200, ['Content-Type' => 'image/jpeg']),
        ]);

        $result = $this->provider($http, ['model' => 'seedream-4.0'])->draw(new DrawRequest('a fox', 512, 512));

        $this->assertTrue($result->success, (string) $result->error);
        $body = $http->recorded()[0][0]->data();
        $this->assertSame('1024x1024', $body['size']);
        $this->assertFalse($body['watermark']);
    }

    public function test_custom_endpoint_uses_the_given_path(): void
    {
        $http = new HttpFactory();
        $http->fake([
            'api.novita.ai/v3/async/hunyuan-image-3' => HttpFactory::response(['task_id' => 't2']),
            'api.novita.ai/v3/async/task-result*' => HttpFactory::response(['task' => ['status' => 'TASK_STATUS_SUCCEED'],
                'images' => [['image_url' => 'https://cdn.novita.ai/h.png']]]),
            'cdn.novita.ai/*' => HttpFactory::response(self::PNG, 200, ['Content-Type' => 'image/png']),
        ]);

        $result = $this->provider($http, ['model' => 'custom', 'custom_endpoint' => '/v3/async/hunyuan-image-3'])
            ->draw(new DrawRequest('a fox'));

        $this->assertTrue($result->success, (string) $result->error);
        $this->assertSame('/v3/async/hunyuan-image-3', $result->meta['model']);
    }

    public function test_failures_are_results_with_reasons(): void
    {
        $http = new HttpFactory();
        $http->fake(['*' => HttpFactory::response(['message' => 'bad key'], 401)]);
        $r = $this->provider($http, ['model' => 'qwen-image'])->draw(new DrawRequest('a fox'));
        $this->assertFalse($r->success);
        $this->assertStringContainsString('invalid or missing API key', $r->error);

        $http = new HttpFactory();
        $http->fake([
            'api.novita.ai/v3/async/qwen-image-txt2img' => HttpFactory::response(['task_id' => 't3']),
            'api.novita.ai/v3/async/task-result*' => HttpFactory::response(['task' => ['status' => 'TASK_STATUS_FAILED', 'reason' => 'nsfw']]),
        ]);
        $r = $this->provider($http, ['model' => 'qwen-image'])->draw(new DrawRequest('a fox'));
        $this->assertFalse($r->success);
        $this->assertStringContainsString('generation failed — nsfw', $r->error);

        $r = $this->provider(new HttpFactory(), ['model' => 'qwen-image', 'api_key' => ''])->draw(new DrawRequest('x'));
        $this->assertStringContainsString('API key is not set', $r->error);
    }

    public function test_validation(): void
    {
        $p = $this->provider(new HttpFactory(), []);
        $this->assertArrayHasKey('custom_endpoint', $p->validateConfig(['api_key' => 'k', 'model' => 'custom', 'custom_endpoint' => 'http://evil']));
        $this->assertArrayHasKey('model', $p->validateConfig(['api_key' => 'k', 'model' => 'dall-e']));
        $this->assertSame([], $p->validateConfig(['api_key' => 'k', 'model' => 'custom', 'custom_endpoint' => '/v3/async/hunyuan-image-3']));
    }
}
