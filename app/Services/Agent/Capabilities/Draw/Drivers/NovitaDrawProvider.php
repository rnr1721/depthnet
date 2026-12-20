<?php

namespace App\Services\Agent\Capabilities\Draw\Drivers;

use App\Contracts\Agent\Capabilities\DrawProviderInterface;
use App\Services\Agent\Capabilities\Draw\DTO\DrawRequest;
use App\Services\Agent\Capabilities\Draw\DTO\DrawResult;
use App\Services\Agent\Capabilities\Vision\DTO\ImageData;
use Illuminate\Http\Client\Factory as HttpFactory;
use Psr\Log\LoggerInterface;

/**
 * Novita AI image generation.
 *
 * Unlike its chat/VLM models, Novita's image models have no common list:
 * each one is its own endpoint with its own parameters and answer shape
 * (sync or async, size as "W*H", "WxH" or width/height, URLs as objects or
 * strings). So the model field is a select of endpoints checked against
 * Novita's docs, each with its adapter, plus "custom": any async endpoint
 * that takes { prompt, size: "W*H" } and answers through task-result — the
 * shape most new models share (e.g. /v3/async/hunyuan-image-3).
 *
 * Async flow: POST → { task_id } → poll GET /v3/async/task-result until
 * task.status is TASK_STATUS_SUCCEED (images[].image_url) or _FAILED
 * (task.reason). Image links expire; the picture is downloaded right away.
 *
 * Config keys:
 *   api_key          — Novita API key
 *   model            — key of MODELS
 *   custom_endpoint  — path for "custom", e.g. /v3/async/hunyuan-image-3
 *   timeout          — seconds to wait for a picture (async polling included)
 *   base_url         — default https://api.novita.ai
 */
class NovitaDrawProvider implements DrawProviderInterface
{
    public const DRIVER = 'novita';

    /**
     * kind: how the request body is built and the answer read.
     * min/max: pixel range per side the model accepts.
     */
    public const MODELS = [
        'qwen-image' => [
            'label' => 'Qwen-Image — 20B, good at text inside pictures',
            'path'  => '/v3/async/qwen-image-txt2img',
            'kind'  => 'async_star',
            'min'   => 256,
            'max'   => 1536,
        ],
        'flux-1-schnell' => [
            'label' => 'FLUX.1 [schnell] — fast and cheap',
            'path'  => '/v3beta/flux-1-schnell',
            'kind'  => 'flux_sync',
            'min'   => 64,
            'max'   => 2048,
        ],
        'seedream-4.0' => [
            'label' => 'Seedream 4.0 — high quality, at least 1024×1024',
            'path'  => '/v3/seedream-4.0',
            'kind'  => 'seedream_sync',
            'min'   => 1024,
            'max'   => 4096,
        ],
        'custom' => [
            'label' => 'Custom async endpoint (prompt + size "W*H")',
            'path'  => null,
            'kind'  => 'async_star',
            'min'   => 256,
            'max'   => 2048,
        ],
    ];

    /** Largest picture we download, bytes. */
    private const MAX_IMAGE_BYTES = 20 * 1024 * 1024;

    private string $apiKey;
    private string $baseUrl;
    private string $model;
    private string $customEndpoint;
    private int $timeout;

    public function __construct(
        protected HttpFactory $http,
        protected LoggerInterface $logger,
        array $config = [],
    ) {
        $this->apiKey         = (string) ($config['api_key'] ?? '');
        $this->baseUrl        = rtrim((string) ($config['base_url'] ?? 'https://api.novita.ai'), '/');
        $this->model          = (string) ($config['model'] ?? 'qwen-image');
        $this->customEndpoint = trim((string) ($config['custom_endpoint'] ?? ''));
        $this->timeout        = max(20, min(300, (int) ($config['timeout'] ?? 120)));
    }

    // ── CapabilityProviderInterface ──────────────────────────────────────────

    public function getDriverName(): string
    {
        return self::DRIVER;
    }

    public function getDisplayName(): string
    {
        return 'Novita AI';
    }

    public function getConfigFields(): array
    {
        return [
            'api_key' => [
                'type'        => 'password',
                'label'       => 'API Key',
                'description' => 'Your Novita AI API key.',
                'placeholder' => 'sk_...',
                'required'    => true,
            ],
            'model' => [
                'type'        => 'select',
                'label'       => 'Model',
                'description' => 'Novita\'s image models are separate endpoints, not one list; these are checked '
                    . 'against its docs. "Custom" takes any async endpoint with prompt + size.',
                'options'     => array_map(fn ($m) => $m['label'], self::MODELS),
                'required'    => true,
            ],
            'custom_endpoint' => [
                'type'        => 'text',
                'label'       => 'Custom endpoint',
                'description' => 'For "Custom": the endpoint path from Novita\'s docs. It must take '
                    . '{ "prompt", "size": "W*H" } and return a task_id.',
                'placeholder' => '/v3/async/hunyuan-image-3',
                'required'    => false,
            ],
            'timeout' => [
                'type'        => 'number',
                'label'       => 'Wait for a picture (seconds)',
                'description' => 'Async models queue; this is how long to wait before giving up.',
                'min'         => 20,
                'max'         => 300,
                'required'    => false,
            ],
            'base_url' => [
                'type'        => 'url',
                'label'       => 'Base URL',
                'placeholder' => 'https://api.novita.ai',
                'required'    => false,
            ],
        ];
    }

    public function getDefaultConfig(): array
    {
        return [
            'model'    => 'qwen-image',
            'timeout'  => 120,
            'base_url' => 'https://api.novita.ai',
        ];
    }

    public function validateConfig(array $config): array
    {
        $errors = [];

        if (empty($config['api_key'])) {
            $errors['api_key'] = 'API key is required.';
        }

        $model = (string) ($config['model'] ?? 'qwen-image');
        if (!array_key_exists($model, self::MODELS)) {
            $errors['model'] = 'Choose one of the listed models.';
        }

        if ($model === 'custom') {
            $path = trim((string) ($config['custom_endpoint'] ?? ''));
            if (!preg_match('#^/v\d[\w./-]*$#', $path)) {
                $errors['custom_endpoint'] = 'Give the endpoint path from Novita\'s docs, e.g. /v3/async/hunyuan-image-3.';
            }
        }

        if (!empty($config['base_url']) && !filter_var($config['base_url'], FILTER_VALIDATE_URL)) {
            $errors['base_url'] = 'Base URL must be a valid URL.';
        }

        return $errors;
    }

    // ── DrawProviderInterface ────────────────────────────────────────────────

    public function draw(DrawRequest $request): DrawResult
    {
        if ($this->apiKey === '') {
            return DrawResult::fail('Novita: API key is not set.');
        }

        $spec = self::MODELS[$this->model] ?? null;
        if ($spec === null) {
            return DrawResult::fail("Novita: unknown model '{$this->model}'.");
        }

        $path = $this->model === 'custom' ? $this->customEndpoint : $spec['path'];
        if ($path === '' || $path === null) {
            return DrawResult::fail('Novita: the custom endpoint is not set.');
        }

        $prompt = trim($request->prompt);
        if ($prompt === '') {
            return DrawResult::fail('Nothing to draw: the prompt is empty.');
        }

        [$w, $h] = $this->fitSize($request->width, $request->height, $spec);
        $seed = $request->seed ?? random_int(0, 2147483647);
        $label = $this->model === 'custom' ? $path : $this->model;

        try {
            $url = match ($spec['kind']) {
                'async_star'    => $this->runAsync($path, ['prompt' => $prompt, 'size' => "{$w}*{$h}"], $label),
                'flux_sync'     => $this->runFlux($path, $prompt, $w, $h, $seed, $label),
                'seedream_sync' => $this->runSeedream($path, $prompt, $w, $h, $label),
            };

            $image = $this->download($url);
        } catch (DrawFailure $e) {
            return DrawResult::fail($e->getMessage());
        } catch (\Throwable $e) {
            return DrawResult::fail('Novita: request failed — ' . $e->getMessage());
        }

        return DrawResult::ok($image, [
            'model'  => $label,
            'width'  => $w,
            'height' => $h,
            'seed'   => $spec['kind'] === 'flux_sync' ? $seed : null,
        ]);
    }

    // ── Model adapters ───────────────────────────────────────────────────────

    /**
     * POST, then poll task-result. Returns the first image URL.
     */
    private function runAsync(string $path, array $body, string $label): string
    {
        $response = $this->client()->post($this->baseUrl . $path, $body);
        $this->failOnError($response, $label);

        $taskId = (string) $response->json('task_id', '');
        if ($taskId === '') {
            throw new DrawFailure("Novita ({$label}): no task_id in the answer.");
        }

        $deadline = microtime(true) + $this->timeout;
        $delay = 1.0;

        while (microtime(true) < $deadline) {
            usleep((int) ($delay * 1_000_000));
            $delay = min(4.0, $delay * 1.5);

            $poll = $this->client()->get($this->baseUrl . '/v3/async/task-result', ['task_id' => $taskId]);
            $this->failOnError($poll, $label);

            $status = (string) $poll->json('task.status', '');

            if ($status === 'TASK_STATUS_SUCCEED') {
                $url = (string) $poll->json('images.0.image_url', '');
                if ($url === '') {
                    throw new DrawFailure("Novita ({$label}): the task succeeded but returned no image.");
                }
                return $url;
            }

            if ($status === 'TASK_STATUS_FAILED') {
                $reason = trim((string) $poll->json('task.reason', '')) ?: 'no reason given';
                throw new DrawFailure("Novita ({$label}): generation failed — {$reason}.");
            }
        }

        throw new DrawFailure("Novita ({$label}): no picture after {$this->timeout}s (the task may still finish on Novita's side).");
    }

    private function runFlux(string $path, string $prompt, int $w, int $h, int $seed, string $label): string
    {
        $response = $this->client()->post($this->baseUrl . $path, [
            'prompt'                => mb_substr($prompt, 0, 1024),
            'width'                 => $w,
            'height'                => $h,
            'image_num'             => 1,
            'steps'                 => 4,
            'seed'                  => $seed,
            'response_image_format' => 'png',
        ]);
        $this->failOnError($response, $label);

        $url = (string) $response->json('images.0.image_url', '');
        if ($url === '') {
            throw new DrawFailure("Novita ({$label}): no image in the answer.");
        }

        return $url;
    }

    private function runSeedream(string $path, string $prompt, int $w, int $h, string $label): string
    {
        $response = $this->client()->post($this->baseUrl . $path, [
            'prompt'                      => $prompt,
            'size'                        => "{$w}x{$h}",
            'sequential_image_generation' => 'disabled',
            'watermark'                   => false,
        ]);
        $this->failOnError($response, $label);

        $first = $response->json('images.0');
        $url = is_array($first) ? (string) ($first['image_url'] ?? $first['url'] ?? '') : (string) $first;
        if ($url === '') {
            throw new DrawFailure("Novita ({$label}): no image in the answer.");
        }

        return $url;
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    /**
     * Fit the requested size into what the model takes, keeping the aspect:
     * clamp the long side to max, raise the short side to min; Seedream also
     * needs at least 1024×1024 pixels in total. Multiples of 8.
     *
     * @return array{0: int, 1: int}
     */
    private function fitSize(int $w, int $h, array $spec): array
    {
        $w = max(1, $w);
        $h = max(1, $h);

        $scale = min(1.0, $spec['max'] / max($w, $h));
        $w *= $scale;
        $h *= $scale;

        if ($spec['kind'] === 'seedream_sync' && $w * $h < 1024 * 1024) {
            $up = sqrt((1024 * 1024) / ($w * $h));
            $w *= $up;
            $h *= $up;
        }

        $w = max($spec['min'], min($spec['max'], (int) (ceil($w / 8) * 8)));
        $h = max($spec['min'], min($spec['max'], (int) (ceil($h / 8) * 8)));

        return [$w, $h];
    }

    private function download(string $url): ImageData
    {
        if (!preg_match('#^https://#i', $url)) {
            throw new DrawFailure('Novita: the image link is not https.');
        }

        $response = $this->http->timeout(60)->get($url);
        if (!$response->successful()) {
            throw new DrawFailure("Novita: could not download the picture (HTTP {$response->status()}).");
        }

        $bytes = $response->body();
        if ($bytes === '' || strlen($bytes) > self::MAX_IMAGE_BYTES) {
            throw new DrawFailure('Novita: the picture is empty or too large.');
        }

        $mime = strtolower(trim(explode(';', (string) $response->header('Content-Type'))[0]));
        if (!str_starts_with($mime, 'image/')) {
            $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes) ?: 'image/png';
        }
        if (!str_starts_with($mime, 'image/')) {
            throw new DrawFailure('Novita: the downloaded file is not an image.');
        }

        return ImageData::fromBinary($bytes, $mime, 'draw:novita');
    }

    private function client(): \Illuminate\Http\Client\PendingRequest
    {
        return $this->http->withToken($this->apiKey)->acceptJson()->timeout(min(120, $this->timeout));
    }

    private function failOnError(\Illuminate\Http\Client\Response $response, string $label): void
    {
        if ($response->successful()) {
            return;
        }

        $status = $response->status();
        $reason = match (true) {
            $status === 401 => 'invalid or missing API key',
            $status === 402 => 'insufficient balance',
            $status === 403 => 'access forbidden',
            $status === 404 => 'endpoint not found (is the model path right?)',
            $status === 422, $status === 400 => 'request rejected (prompt or size not accepted)',
            $status === 429 => 'rate limited — slow down',
            $status >= 500  => 'provider server error, try again later',
            default         => 'request rejected',
        };
        $detail = mb_substr(trim((string) ($response->json('message') ?? $response->json('reason') ?? $response->body())), 0, 200);

        throw new DrawFailure("Novita ({$label}) error {$status}: {$reason}." . ($detail !== '' ? " {$detail}" : ''));
    }
}

