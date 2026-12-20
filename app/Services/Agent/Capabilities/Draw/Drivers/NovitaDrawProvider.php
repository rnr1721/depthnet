<?php

namespace App\Services\Agent\Capabilities\Draw\Drivers;

use App\Contracts\Agent\Capabilities\DrawProviderInterface;
use App\Contracts\Agent\Capabilities\ListsModelsInterface;
use App\Services\Agent\Capabilities\Draw\DTO\DrawRequest;
use App\Services\Agent\Capabilities\Draw\DTO\DrawResult;
use App\Services\Agent\Capabilities\Vision\DTO\ImageData;
use Illuminate\Http\Client\Factory as HttpFactory;
use Psr\Log\LoggerInterface;

/**
 * Novita AI image generation.
 *
 * Novita is moving image models onto one OpenAI-compatible protocol:
 * POST /openai/v1/images/generations with { model, prompt, size: "WxH" },
 * the picture in the same answer (data[].b64_json or data[].url). Any
 * model there is called the same way, so the model is a plain ID with
 * "Load models" from Novita's catalog, as in Vision.
 *
 * Older models had endpoints of their own and are being retired (the
 * Qwen-Image route answers "route not found", FLUX.1 schnell 503). Two
 * ways to those remain:
 *   - "seedream-4.0": its own synchronous route, still served;
 *   - "custom": any queued endpoint that takes { prompt, size: "W*H" } and
 *     answers through /v3/async/task-result.
 *
 * Config keys:
 *   api_key          — Novita API key
 *   model            — model ID for images/generations, or seedream-4.0 / custom
 *   custom_endpoint  — path for "custom", e.g. /v3/async/hunyuan-image-3
 *   timeout          — seconds to wait for a picture
 *   base_url         — default https://api.novita.ai
 */
class NovitaDrawProvider implements DrawProviderInterface, ListsModelsInterface
{
    public const DRIVER = 'novita';

    /** The default: served on images/generations (Novita's docs, Dec 2026). */
    public const DEFAULT_MODEL = 'ming-image-0.1-design';

    /**
     * Model IDs with a route of their own instead of images/generations.
     * kind: how the body is built and the answer read; min/max per side.
     */
    public const LEGACY = [
        'seedream-4.0' => [
            'label' => 'Seedream 4.0 — its own route, at least 1024×1024',
            'path'  => '/v3/seedream-4.0',
            'kind'  => 'seedream_sync',
            'min'   => 1024,
            'max'   => 4096,
        ],
        'custom' => [
            'label' => 'Custom queued endpoint (prompt + size "W*H")',
            'path'  => null,
            'kind'  => 'async_star',
            'min'   => 256,
            'max'   => 2048,
        ],
    ];

    /** images/generations: "1K and above" (Novita docs); short side raised to 1024. */
    private const OPENAI_SPEC = ['kind' => 'openai_images', 'min' => 1024, 'max' => 4096];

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
        $this->model          = trim((string) ($config['model'] ?? '')) ?: self::DEFAULT_MODEL;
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
                'type'        => 'text',
                'label'       => 'Image model ID',
                'description' => 'A model served on Novita\'s images/generations, e.g. ' . self::DEFAULT_MODEL . ' — "Load models" '
                    . 'lists the catalog. Also: seedream-4.0 (its own route), or custom (a queued endpoint below).',
                'placeholder' => 'e.g. ' . self::DEFAULT_MODEL,
                'required'    => true,
            ],
            'custom_endpoint' => [
                'type'        => 'text',
                'label'       => 'Custom endpoint',
                'description' => 'For model "custom": the endpoint path from Novita\'s docs. It must take '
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
            'model'    => self::DEFAULT_MODEL,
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

        $model = trim((string) ($config['model'] ?? ''));
        if ($model === '' || !preg_match('#^[\w./:@-]{1,120}$#', $model)) {
            $errors['model'] = 'Give a model ID, e.g. ' . self::DEFAULT_MODEL . '.';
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

        $spec = self::LEGACY[$this->model] ?? self::OPENAI_SPEC;

        $path = match (true) {
            $this->model === 'custom'           => $this->customEndpoint,
            isset(self::LEGACY[$this->model])  => $spec['path'],
            default                             => '/openai/v1/images/generations',
        };
        if ($path === '' || $path === null) {
            return DrawResult::fail('Novita: the custom endpoint is not set.');
        }

        $prompt = trim($request->prompt);
        if ($prompt === '') {
            return DrawResult::fail('Nothing to draw: the prompt is empty.');
        }

        [$w, $h] = $this->fitSize($request->width, $request->height, $spec);
        $label = $this->model === 'custom' ? $path : $this->model;

        try {
            $image = match ($spec['kind']) {
                'openai_images' => $this->runOpenAiImages($path, $prompt, $w, $h, $label),
                'async_star'    => $this->download($this->runAsync($path, ['prompt' => $prompt, 'size' => "{$w}*{$h}"], $label)),
                'seedream_sync' => $this->download($this->runSeedream($path, $prompt, $w, $h, $label)),
            };
        } catch (DrawFailure $e) {
            return DrawResult::fail($e->getMessage());
        } catch (\Throwable $e) {
            return DrawResult::fail('Novita: request failed — ' . $e->getMessage());
        }

        return DrawResult::ok($image, [
            'model'  => $label,
            'width'  => $w,
            'height' => $h,
            'seed'   => null,
        ]);
    }

    // ── ListsModelsInterface ─────────────────────────────────────────────────

    /**
     * Novita's catalog (OpenAI-compatible /models). It is not split by kind,
     * so likely image models are put first; Seedream 4.0 and "custom" are
     * added as the special routes they are.
     */
    public function listModels(): array
    {
        $special = [
            ['id' => 'seedream-4.0', 'title' => 'Seedream 4.0 (own route)', 'description' => self::LEGACY['seedream-4.0']['label']],
            ['id' => 'custom', 'title' => 'Custom queued endpoint', 'description' => self::LEGACY['custom']['label']],
        ];

        if ($this->apiKey === '') {
            return $special;
        }

        try {
            $response = $this->http->withToken($this->apiKey)->acceptJson()->timeout(20)
                ->get($this->baseUrl . '/openai/v1/models');
            if ($response->failed()) {
                $this->logger->error('NovitaDrawProvider: model list error.', ['status' => $response->status()]);
                return $special;
            }

            $models = [];
            foreach ((array) $response->json('data', []) as $m) {
                $id = $m['id'] ?? null;
                if (!is_string($id) || $id === '') {
                    continue;
                }
                $models[] = [
                    'id'          => $id,
                    'title'       => (string) ($m['title'] ?? $m['display_name'] ?? $id),
                    'description' => mb_substr((string) ($m['description'] ?? ''), 0, 160),
                ];
            }

            $looksLikeImage = fn (array $m) => (bool) preg_match(
                '/image|flux|seedream|ming|stable-diffusion|sdxl|kolors|hidream|imagen|dall|recraft|ideogram/i',
                $m['id'] . ' ' . $m['title']
            );
            return array_merge(
                array_values(array_filter($models, $looksLikeImage)),
                $special,
                array_values(array_filter($models, fn ($m) => !$looksLikeImage($m)))
            );
        } catch (\Throwable $e) {
            $this->logger->error('NovitaDrawProvider: model list failed: ' . $e->getMessage());
            return $special;
        }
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

    /**
     * images/generations: the picture comes back in the answer, as base64
     * (asked for) or a URL. Novita-specific extras (output_format, watermark)
     * are sent too; a model that rejects them gets the plain OpenAI body.
     */
    private function runOpenAiImages(string $path, string $prompt, int $w, int $h, string $label): ImageData
    {
        $plain = ['model' => $this->model, 'prompt' => $prompt, 'size' => "{$w}x{$h}", 'n' => 1];
        $full  = $plain + ['response_format' => 'b64_json', 'output_format' => 'png', 'watermark' => false];

        $response = $this->client()->post($this->baseUrl . $path, $full);
        if (in_array($response->status(), [400, 422], true)) {
            $response = $this->client()->post($this->baseUrl . $path, $plain);
        }
        $this->failOnError($response, $label);

        $first = $response->json('data.0');
        if (!is_array($first)) {
            throw new DrawFailure("Novita ({$label}): no image in the answer.");
        }

        if (!empty($first['b64_json'])) {
            $bytes = base64_decode((string) $first['b64_json'], true);
            if ($bytes === false || $bytes === '' || strlen($bytes) > self::MAX_IMAGE_BYTES) {
                throw new DrawFailure("Novita ({$label}): the picture in the answer is broken or too large.");
            }
            $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes) ?: 'image/png';
            if (!str_starts_with($mime, 'image/')) {
                throw new DrawFailure("Novita ({$label}): the answer did not carry an image.");
            }

            return ImageData::fromBinary($bytes, $mime, 'draw:novita');
        }

        if (!empty($first['url'])) {
            return $this->download((string) $first['url']);
        }

        throw new DrawFailure("Novita ({$label}): no image in the answer.");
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
     * clamp the long side to max, scale up when the short side is under min;
     * Seedream also needs at least 1024×1024 pixels in total. Multiples of 8.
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

        // Too small for the model: scale up, keeping the aspect.
        if (min($w, $h) < $spec['min']) {
            $up = $spec['min'] / min($w, $h);
            $w *= $up;
            $h *= $up;
        }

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
        $body = ltrim($response->body());
        if (str_starts_with($body, '<')) {
            // An HTML page instead of JSON: the route is down or being retired at Novita.
            throw new DrawFailure("Novita ({$label}) error {$status}: this endpoint is not available at Novita right now"
                . ($status >= 500 ? ' (it may be retired — try another model)' : '') . '.');
        }
        $detail = mb_substr(trim((string) ($response->json('message') ?? $response->json('reason')
            ?? $response->json('error.message') ?? $response->json('error') ?? $body)), 0, 200);

        throw new DrawFailure("Novita ({$label}) error {$status}: {$reason}." . ($detail !== '' ? " {$detail}" : ''));
    }
}
