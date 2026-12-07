<?php

namespace App\Services\Agent\Providers;

use App\Contracts\Agent\AiModelRequestInterface;
use App\Contracts\Agent\AiModelResponseInterface;
use App\Contracts\Agent\Models\AIModelEngineInterface;
use App\Exceptions\AiModelException;
use App\Services\Agent\DTO\ModelResponseDTO;
use App\Services\Agent\Providers\Traits\AiModelPromptTrait;
use App\Services\Agent\Providers\Traits\RendersImageContent;
use App\Services\Agent\Providers\Traits\RetriesTransientErrors;
use Illuminate\Cache\CacheManager;
use Illuminate\Http\Client\Factory as HttpFactory;
use Psr\Log\LoggerInterface;

/**
 * Qwen engine — Alibaba Cloud Model Studio (DashScope), OpenAI-compatible mode.
 *
 * For people who have a DashScope API key rather than an account on a
 * third-party host (Novita, Fireworks, OpenRouter).
 *
 * Things specific to DashScope:
 *
 *   - Regions. An API key belongs to one region and does NOT work against
 *     another region's endpoint — the error then looks like an invalid key.
 *     Region is a select; `base_url` overrides it for workspace endpoints
 *     (Frankfurt, Tokyo, ... — https://{WorkspaceId}.<region>.maas.aliyuncs.com/compatible-mode/v1).
 *
 *   - Thinking. Hybrid models are switched with a top-level `enable_thinking`
 *     (NOT chat_template_kwargs as on vLLM hosts). "auto" sends nothing and
 *     leaves the model default: commercial models think off by default,
 *     open-source Qwen3 on by default; thinking-only models cannot be switched.
 *
 *   - Streaming. This engine is non-streaming. Commercial models support
 *     non-streaming thinking; some open-source models in thinking mode are
 *     stream-only and answer 400 — set Thinking to "off" for them
 *     (handleError() says so).
 *
 *   - reasoning_content comes back like DeepSeek's; it is stored in metadata
 *     for the UI and NOT sent back in history (DashScope does not require it).
 */
class QwenModel implements AIModelEngineInterface
{
    use AiModelPromptTrait;
    use RendersImageContent;
    use RetriesTransientErrors;

    protected string $apiKey;
    protected string $model;

    /** Region → OpenAI-compatible base URL (without /chat/completions). */
    protected const REGIONS = [
        'intl' => 'https://dashscope-intl.aliyuncs.com/compatible-mode/v1',
        'us'   => 'https://dashscope-us.aliyuncs.com/compatible-mode/v1',
        'cn'   => 'https://dashscope.aliyuncs.com/compatible-mode/v1',
        'hk'   => 'https://cn-hongkong.dashscope.aliyuncs.com/compatible-mode/v1',
    ];

    protected const THINKING_MODES = ['', 'on', 'off'];

    public function __construct(
        protected HttpFactory $http,
        protected LoggerInterface $logger,
        protected CacheManager $cache,
        protected array $config = []
    ) {
        $defaultConfig = config('ai.engines.qwen', []);
        $this->config  = array_merge($this->getDefaultConfig(), $defaultConfig, $config);

        $this->apiKey = $config['api_key'] ?? $this->config['api_key'] ?? '';
        $this->model  = $config['model']   ?? $this->config['model'];
    }

    /**
     * @inheritDoc
     */
    public function getName(): string
    {
        return 'qwen';
    }

    /**
     * @inheritDoc
     */
    public function getDisplayName(): string
    {
        return config('ai.engines.qwen.display_name', 'Qwen (Alibaba Cloud)');
    }

    /**
     * @inheritDoc
     */
    public function getDescription(): string
    {
        return config(
            'ai.engines.qwen.description',
            'Qwen models directly from Alibaba Cloud Model Studio (DashScope), OpenAI-compatible API. Use your DashScope API key; pick the region the key was created in.'
        );
    }

    /**
     * @inheritDoc
     */
    public function supportsDynamicModels(): bool
    {
        return true;
    }

    /**
     * @inheritDoc
     */
    public function requiresApiKeyForModels(): bool
    {
        return true;
    }

    /**
     * @inheritDoc
     */
    public function getConfigFields(): array
    {
        $validation = config('ai.engines.qwen.validation', []);

        return [
            'api_key' => [
                'type'        => 'password',
                'label'       => 'API Key',
                'description' => 'DashScope API key from Alibaba Cloud Model Studio. A key works only in the region it was created in.',
                'placeholder' => 'sk-...',
                'required'    => true,
            ],
            'region' => [
                'type'        => 'select',
                'label'       => 'Region',
                'description' => 'Must match the region of your API key — otherwise requests fail as if the key were invalid.',
                'options'     => [
                    'intl' => 'International (Singapore)',
                    'us'   => 'US (Virginia)',
                    'cn'   => 'China (Beijing)',
                    'hk'   => 'China (Hong Kong)',
                ],
                'required' => true,
            ],
            'base_url' => [
                'type'        => 'url',
                'label'       => 'Base URL (optional)',
                'description' => 'Overrides the region. For workspace endpoints, e.g. https://{WorkspaceId}.eu-central-1.maas.aliyuncs.com/compatible-mode/v1',
                'placeholder' => self::REGIONS['intl'],
                'required'    => false,
            ],
            'model' => [
                'type'             => 'dynamic_models',
                'label'            => 'Model',
                'description'      => 'qwen-plus — balanced, qwen-max — strongest, qwen-flash — fast and cheap. Aliases follow the latest version; dated snapshots stay fixed.',
                'loading_text'     => 'Loading Qwen models...',
                'error_text'       => 'Failed to load models. Using fallback list.',
                'fallback_options' => $this->getFallbackModelOptions(),
                'required'         => true,
            ],
            'thinking' => [
                'type'        => 'select',
                'label'       => 'Thinking',
                'description' => 'Hybrid models only. auto = model default (commercial: off, open-source Qwen3: on). Some open-source models cannot think without streaming — set off if you get a 400 about thinking/stream.',
                'options'     => [
                    ''    => 'auto',
                    'on'  => 'on',
                    'off' => 'off',
                ],
                'required' => false,
            ],
            'thinking_budget' => [
                'type'        => 'number',
                'label'       => 'Thinking budget',
                'description' => 'Max reasoning tokens when thinking is on. Empty = model default.',
                'min'         => 1,
                'max'         => $validation['thinking_budget']['max'] ?? 81920,
                'required'    => false,
            ],
            'temperature' => [
                'type'        => 'number',
                'label'       => 'Temperature',
                'description' => 'Leave empty to use the model default.',
                'min'         => $validation['temperature']['min'] ?? 0,
                'max'         => $validation['temperature']['max'] ?? 2,
                'step'        => 0.1,
                'required'    => false,
            ],
            'top_p' => [
                'type'        => 'number',
                'label'       => 'Top P',
                'description' => 'Leave empty to use the model default.',
                'min'         => $validation['top_p']['min'] ?? 0,
                'max'         => $validation['top_p']['max'] ?? 1,
                'step'        => 0.05,
                'required'    => false,
            ],
            'presence_penalty' => [
                'type'        => 'number',
                'label'       => 'Presence penalty',
                'description' => 'Leave empty to use the model default. Positive values reduce repetition.',
                'min'         => $validation['presence_penalty']['min'] ?? -2,
                'max'         => $validation['presence_penalty']['max'] ?? 2,
                'step'        => 0.1,
                'required'    => false,
            ],
            'max_tokens' => [
                'type'        => 'number',
                'label'       => 'Max tokens',
                'description' => 'Max output tokens (answer). Reasoning is limited separately by the thinking budget.',
                'min'         => $validation['max_tokens']['min'] ?? 1,
                'max'         => $validation['max_tokens']['max'] ?? 65536,
                'required'    => false,
            ],
            'agent_results_role' => [
                'type'        => 'select',
                'label'       => 'Role for Agent Results in context',
                'description' => 'Role for agent command results in conversation context',
                'options'     => [
                    'system'    => 'system',
                    'assistant' => 'assistant',
                    'user'      => 'user',
                    'tool'      => 'tool',
                ],
                'required' => false,
            ],
            'system_prompt' => [
                'type'        => 'textarea',
                'label'       => 'System prompt',
                'description' => 'Instructions for the model',
                'placeholder' => 'You are a useful AI assistant...',
                'required'    => false,
                'rows'        => 6,
            ],
            'extra_body' => $this->extraBodyConfigField(
                'structured output {"response_format": {"type": "json_object"}}; web search {"enable_search": true}. Thinking has its own field above — on DashScope it is a top-level enable_thinking, not chat_template_kwargs',
                '{"response_format": {"type": "json_object"}}'
            ),
        ];
    }

    /**
     * @inheritDoc
     */
    public function getDefaultConfig(): array
    {
        return [
            'model'              => config('ai.engines.qwen.model', 'qwen-plus'),
            'region'             => config('ai.engines.qwen.region', 'intl'),
            'base_url'           => config('ai.engines.qwen.base_url', ''),
            'max_tokens'         => (int) config('ai.engines.qwen.max_tokens', 8192),
            'temperature'        => config('ai.engines.qwen.temperature', null),
            'top_p'              => config('ai.engines.qwen.top_p', null),
            'presence_penalty'   => config('ai.engines.qwen.presence_penalty', null),
            'thinking'           => config('ai.engines.qwen.thinking', ''),
            'thinking_budget'    => config('ai.engines.qwen.thinking_budget', null),
            'api_key'            => config('ai.engines.qwen.api_key', ''),
            'agent_results_role' => config('ai.engines.qwen.agent_results_role', 'assistant'),
            'system_prompt'      => config('ai.engines.qwen.system_prompt', 'You are a useful AI assistant.'),
        ];
    }

    /**
     * @inheritDoc
     */
    public function getRecommendedPresets(): array
    {
        $configPresets = config('ai.engines.qwen.recommended_presets', []);
        if (!empty($configPresets)) {
            return $configPresets;
        }

        return [
            [
                'name'        => 'Qwen Plus - Balanced',
                'description' => 'General-purpose agent: good quality, moderate price',
                'config'      => ['model' => 'qwen-plus', 'max_tokens' => 8192],
            ],
            [
                'name'        => 'Qwen Max - Thinking',
                'description' => 'Strongest model with reasoning on',
                'config'      => ['model' => 'qwen-max', 'thinking' => 'on', 'max_tokens' => 8192],
            ],
            [
                'name'        => 'Qwen Flash - RAG / tools',
                'description' => 'Fast and cheap, thinking off: query formulation, JSON, inner voices',
                'config'      => ['model' => 'qwen-flash', 'thinking' => 'off', 'max_tokens' => 2048],
            ],
        ];
    }

    /**
     * @inheritDoc
     */
    public function validateConfig(array $config): array
    {
        $errors     = [];
        $validation = config('ai.engines.qwen.validation', []);

        if (empty($config['api_key'])) {
            $errors['api_key'] = 'API key is required';
        }

        if (empty($config['model'])) {
            $errors['model'] = 'Model name is required';
        }

        if (!empty($config['region']) && !isset(self::REGIONS[$config['region']])) {
            $errors['region'] = 'Unknown region';
        }

        if (!empty($config['base_url']) && !filter_var($config['base_url'], FILTER_VALIDATE_URL)) {
            $errors['base_url'] = 'Base URL must be a valid URL';
        }

        if (isset($config['thinking']) && !in_array($config['thinking'], self::THINKING_MODES, true)) {
            $errors['thinking'] = 'Thinking must be auto, on or off';
        }

        foreach (['temperature', 'top_p', 'presence_penalty', 'max_tokens', 'thinking_budget'] as $field) {
            if (!isset($config[$field]) || $config[$field] === '' || !isset($validation[$field])) {
                continue;
            }

            $value = (float) $config[$field];
            $min   = $validation[$field]['min'] ?? null;
            $max   = $validation[$field]['max'] ?? null;

            if ($min !== null && $max !== null && ($value < $min || $value > $max)) {
                $label          = ucfirst(str_replace('_', ' ', $field));
                $errors[$field] = "{$label} must be between {$min} and {$max}";
            }
        }

        if ($extraBodyError = $this->extraBodyError($config['extra_body'] ?? null)) {
            $errors['extra_body'] = $extraBodyError;
        }

        return $errors;
    }

    /**
     * Checks the key against the models list (needs auth, unlike a bare ping).
     *
     * @inheritDoc
     */
    public function testConnection(): bool
    {
        try {
            $response = $this->http
                ->withHeaders($this->getRequestHeaders())
                ->timeout(config('ai.engines.qwen.timeout', 10))
                ->get($this->baseUrl() . '/models');

            return $response->successful();
        } catch (\Exception) {
            return false;
        }
    }

    /**
     * Generate an AI response, optionally with tool_calls support.
     *
     * The tool_calls path is taken whenever message.tool_calls is non-empty,
     * not only on finish_reason='tool_calls' (same policy as OpenRouterModel).
     *
     * @param  AiModelRequestInterface  $request
     * @return AiModelResponseInterface
     */
    public function generate(AiModelRequestInterface $request): AiModelResponseInterface
    {
        try {
            $data = [
                'model'      => $this->model,
                'messages'   => $this->buildMessages($request),
                'max_tokens' => (int) $this->config['max_tokens'],
                'stream'     => false,
            ];

            $this->applySampling($data);
            $this->applyThinking($data);

            $tools = $request->getAdditionalParam('tools', []);
            if (!empty($tools)) {
                $data['tools']       = $tools;
                $data['tool_choice'] = 'auto';
            }

            $response = $this->withTransientRetry(
                $this->http
                    ->withHeaders($this->getRequestHeaders())
                    ->timeout((int) config('ai.engines.qwen.timeout', 180))
            )->post($this->baseUrl() . '/chat/completions', $this->applyExtraBody($data));

            if ($response->failed()) {
                $errorMessage = $this->extractErrorMessage($response->json());
                throw new AiModelException("Qwen API Error ({$response->status()}): {$errorMessage}");
            }

            $result = $response->json();

            // Tokens → status bar timeline + telemetry (no-op outside a cycle)
            $this->reportUsage($result['usage'] ?? null);
            $this->logUsage($result);

            $choice       = $result['choices'][0] ?? null;
            $finishReason = $choice['finish_reason'] ?? null;
            $message      = $choice['message'] ?? null;

            $reasoning     = $message['reasoning_content'] ?? null;
            $reasoningMeta = is_string($reasoning) && $reasoning !== '' ? ['reasoning_content' => $reasoning] : [];

            // Tool-calls path.
            if (!empty($message['tool_calls'])) {
                $this->logger->info('Qwen tool_calls received', [
                    'model'         => $this->model,
                    'finish_reason' => $finishReason,
                    'count'         => count($message['tool_calls']),
                ]);

                return new ModelResponseDTO(
                    json_encode(['tool_calls' => $message['tool_calls']]),
                    false,
                    array_merge($reasoningMeta, ['system_prompt' => $request->getResolvedSystemPrompt()])
                );
            }

            $content = $this->contentToString($message['content'] ?? null);

            // Empty content with a known finish_reason is a legitimate empty turn
            // (e.g. whole budget spent on reasoning). Same policy as DeepSeekModel.
            if ($content === null || trim($content) === '') {
                $knownReasons = ['stop', 'length', 'content_filter', 'tool_calls'];

                if ($message !== null && in_array($finishReason, $knownReasons, true)) {
                    $this->logger->info('Qwen returned empty content (non-error)', [
                        'model'         => $this->model,
                        'finish_reason' => $finishReason,
                    ]);

                    return new ModelResponseDTO(
                        '',
                        false,
                        array_merge($reasoningMeta, [
                            'system_prompt'  => $request->getResolvedSystemPrompt(),
                            'finish_reason'  => $finishReason,
                            'empty_response' => true,
                        ])
                    );
                }

                $this->logger->warning('Invalid Qwen response format', [
                    'response' => $result,
                    'model'    => $this->model,
                ]);
                throw new AiModelException(
                    config('ai.global.error_messages.invalid_format', 'Invalid response format from Qwen API')
                );
            }

            return new ModelResponseDTO(
                $this->cleanOutput($content),
                false,
                array_merge($reasoningMeta, ['system_prompt' => $request->getResolvedSystemPrompt()])
            );

        } catch (\Exception $e) {
            $this->logger->error('QwenModel error: ' . $e->getMessage(), [
                'trace'        => $e->getTraceAsString(),
                'context_size' => count($request->getContext()),
                'model'        => $this->model,
                'base_url'     => $this->baseUrl(),
            ]);

            return $this->handleError($e);
        }
    }

    /**
     * Models from the compatible-mode /models endpoint (OpenAI shape), cached
     * per region + key. Falls back to a short list of stable aliases.
     *
     * @inheritDoc
     */
    public function getAvailableModels(?array $config = null): array
    {
        $apiKey  = $config['api_key'] ?? $this->apiKey ?? '';
        $baseUrl = $this->baseUrl($config);

        if (empty($apiKey)) {
            return $this->getFallbackModels();
        }

        $cacheKey      = 'qwen_models_' . substr(md5($baseUrl . '|' . $apiKey), 0, 12);
        $cacheLifetime = config('ai.engines.qwen.models_cache_lifetime', 3600);

        return $this->cache->remember($cacheKey, $cacheLifetime, function () use ($apiKey, $baseUrl) {
            try {
                $response = $this->http
                    ->withHeaders([
                        'Content-Type'  => 'application/json',
                        'Authorization' => 'Bearer ' . $apiKey,
                    ])
                    ->timeout(config('ai.engines.qwen.timeout', 30))
                    ->get($baseUrl . '/models');

                if ($response->successful()) {
                    $models = [];

                    foreach ($response->json('data') ?? [] as $model) {
                        $modelId = $model['id'] ?? '';
                        if ($modelId === '' || !$this->isChatModel($modelId)) {
                            continue;
                        }

                        $models[$modelId] = [
                            'id'           => $modelId,
                            'display_name' => $modelId,
                            'owned_by'     => $model['owned_by'] ?? 'alibaba',
                            'source'       => 'api',
                            'recommended'  => $this->isRecommendedModel($modelId),
                        ];
                    }

                    if (!empty($models)) {
                        ksort($models);
                        $this->logger->info('Qwen models fetched from API', ['count' => count($models)]);
                        return $models;
                    }
                }

                $this->logger->warning('Failed to fetch Qwen models from API', [
                    'status'   => $response->status(),
                    'base_url' => $baseUrl,
                ]);

            } catch (\Exception $e) {
                $this->logger->error('Error fetching Qwen models: ' . $e->getMessage());
            }

            return $this->getFallbackModels();
        });
    }

    /**
     * @inheritDoc
     */
    public function updateConfig(array $newConfig): void
    {
        $this->config = array_merge($this->config, $newConfig);

        if (isset($newConfig['model'])) {
            $this->model = $newConfig['model'];
        }

        if (isset($newConfig['api_key'])) {
            $this->apiKey = $newConfig['api_key'];
        }
    }

    /**
     * @inheritDoc
     */
    public function getConfig(): array
    {
        return array_merge($this->config, [
            'model'   => $this->model,
            'api_key' => $this->apiKey ? substr($this->apiKey, 0, 8) . '...' : '',
        ]);
    }

    /**
     * @inheritDoc
     */
    public function setMode(string $mode): void
    {
        $modePresets = config('ai.engines.qwen.mode_presets', []);

        if (isset($modePresets[$mode])) {
            $this->config = array_merge($this->config, $modePresets[$mode]);
            return;
        }

        $this->config = array_merge($this->config, match ($mode) {
            'creative' => ['temperature' => 1.0],
            'focused'  => ['temperature' => 0.2],
            default    => ['temperature' => 0.7],
        });
    }

    /**
     * Clear models cache
     */
    public function clearModelsCache(): void
    {
        $this->cache->forget('qwen_models_' . substr(md5($this->baseUrl() . '|' . $this->apiKey), 0, 12));
    }

    // ─── Protected helpers ────────────────────────────────────────────────────

    /**
     * OpenAI-compatible base URL: explicit base_url, else the region's.
     */
    protected function baseUrl(?array $config = null): string
    {
        $baseUrl = $config['base_url'] ?? $this->config['base_url'] ?? '';
        if (is_string($baseUrl) && trim($baseUrl) !== '') {
            return rtrim(trim($baseUrl), '/');
        }

        $region = $config['region'] ?? $this->config['region'] ?? 'intl';

        return self::REGIONS[$region] ?? self::REGIONS['intl'];
    }

    /**
     * Build messages (OpenAI format). Same role mapping as DeepSeekModel;
     * reasoning_content is not sent back.
     */
    protected function buildMessages(AiModelRequestInterface $request): array
    {
        $systemMessage = $this->prepareMessage($request);
        $messages      = [];

        if (!empty(trim($systemMessage))) {
            $messages[] = ['role' => 'system', 'content' => $systemMessage];
        }

        foreach ($request->getContext() as $entry) {
            $role     = $entry['role']     ?? 'assistant';
            $content  = $entry['content']  ?? '';
            $metadata = $entry['metadata'] ?? [];

            $hasToolCalls   = $role === 'command' && !empty($metadata['tool_calls_raw']);
            $hasToolResults = $role === 'result'  && !empty($metadata['tool_results']);

            if (empty(trim((string) $content)) && !$hasToolCalls && !$hasToolResults && !$this->hasImageContent($metadata)) {
                continue;
            }

            switch ($role) {
                case 'user':
                    $messages[] = ['role' => 'user', 'content' => $this->userContent((string) $content, $metadata, self::IMAGE_FORMAT_OPENAI)];
                    break;

                case 'command':
                    $toolCallsRaw = $metadata['tool_calls_raw'] ?? null;
                    if ($toolCallsRaw) {
                        $decoded   = json_decode($toolCallsRaw, true);
                        $toolCalls = $decoded['tool_calls'] ?? [];

                        if (!empty($toolCalls)) {
                            $messages[] = [
                                'role'       => 'assistant',
                                'content'    => null,
                                'tool_calls' => $toolCalls,
                            ];
                            break;
                        }
                    }

                    $messages[] = ['role' => 'assistant', 'content' => $content];
                    break;

                case 'result':
                    $toolResults = $metadata['tool_results'] ?? null;
                    if ($toolResults && is_array($toolResults)) {
                        foreach ($toolResults as $tr) {
                            if (empty($tr['tool_call_id'])) {
                                continue;
                            }
                            $messages[] = [
                                'role'         => 'tool',
                                'tool_call_id' => $tr['tool_call_id'],
                                'content'      => $tr['content'] ?? '',
                            ];
                        }
                    } else {
                        $fallbackRole = $this->config['agent_results_role'] ?? 'assistant';
                        if ($fallbackRole === 'tool') {
                            $fallbackRole = 'assistant';
                        }
                        $messages[] = ['role' => $fallbackRole, 'content' => $content];
                    }
                    break;

                default:
                    $messages[] = ['role' => 'assistant', 'content' => $content];
                    break;
            }
        }

        return $messages;
    }

    /**
     * Sampling params, sent only when explicitly set — model defaults otherwise.
     */
    protected function applySampling(array &$data): void
    {
        foreach (['temperature', 'top_p', 'presence_penalty'] as $param) {
            $value = $this->config[$param] ?? null;
            if ($value !== null && $value !== '') {
                $data[$param] = (float) $value;
            }
        }
    }

    /**
     * auto → nothing sent (model default); on/off → top-level enable_thinking.
     */
    protected function applyThinking(array &$data): void
    {
        $mode = $this->config['thinking'] ?? '';

        if ($mode === 'on') {
            $data['enable_thinking'] = true;

            $budget = $this->config['thinking_budget'] ?? null;
            if ($budget !== null && $budget !== '' && (int) $budget > 0) {
                $data['thinking_budget'] = (int) $budget;
            }
        } elseif ($mode === 'off') {
            $data['enable_thinking'] = false;
        }
    }

    /**
     * Content is usually a string; tolerate a content-part array.
     */
    protected function contentToString(mixed $content): ?string
    {
        if ($content === null || is_string($content)) {
            return $content;
        }

        if (is_array($content)) {
            $parts = [];
            foreach ($content as $part) {
                if (is_array($part) && ($part['type'] ?? '') === 'text' && isset($part['text'])) {
                    $parts[] = $part['text'];
                }
            }
            return implode("\n", $parts);
        }

        return null;
    }

    protected function extractErrorMessage(?array $body): string
    {
        $error = $body['error'] ?? null;

        if (is_array($error)) {
            $message = $error['message'] ?? 'Unknown error';
            $code    = $error['code'] ?? $error['type'] ?? null;
            return $code ? "{$message} [{$code}]" : $message;
        }

        // DashScope-native error shape, just in case
        return $body['message'] ?? 'Unknown error';
    }

    protected function logUsage(array $result): void
    {
        if (!isset($result['usage']) || !config('ai.engines.qwen.log_usage', true)) {
            return;
        }

        $usage = $result['usage'];

        $this->logger->info('Qwen tokens used', array_filter([
            'model'             => $this->model,
            'prompt_tokens'     => $usage['prompt_tokens'] ?? null,
            'completion_tokens' => $usage['completion_tokens'] ?? null,
            'total_tokens'      => $usage['total_tokens'] ?? null,
            'cached_tokens'     => $usage['prompt_tokens_details']['cached_tokens'] ?? null,
            'reasoning_tokens'  => $usage['completion_tokens_details']['reasoning_tokens'] ?? null,
        ], fn ($v) => $v !== null));
    }

    protected function getRequestHeaders(): array
    {
        return [
            'Content-Type'  => 'application/json',
            'Authorization' => 'Bearer ' . $this->apiKey,
        ];
    }

    protected function cleanOutput(?string $output): string
    {
        if (empty($output)) {
            return "response_from_model\n" . config(
                'ai.global.error_messages.empty_response',
                'Error: Qwen did not provide a response.'
            );
        }

        $clean = trim($output);

        $cleanupPattern = config('ai.engines.qwen.cleanup.role_prefixes', '/^(Assistant|AI):\s*/i');
        $clean          = preg_replace($cleanupPattern, '', $clean);

        if (empty($clean)) {
            return "response_from_model\n" . config(
                'ai.global.error_messages.empty_response',
                'Error: Qwen returned an empty response.'
            );
        }

        return $clean;
    }

    /**
     * Human hints for the errors people actually hit with DashScope.
     */
    protected function handleError(\Exception $e): ModelResponseDTO
    {
        $errorMessage  = $e->getMessage();
        $errorMessages = config('ai.engines.qwen.error_messages', []);

        if (preg_match('/Qwen API Error \((\d+)\)/', $errorMessage, $matches)) {
            $statusCode = (int) $matches[1];
            $lower      = strtolower($errorMessage);

            $message = match (true) {
                $statusCode === 400 && (str_contains($lower, 'enable_thinking') || str_contains($lower, 'stream'))
                    => $errorMessages['thinking_stream'] ?? 'This model cannot think without streaming. Set Thinking to "off" in the preset, or use a commercial model (qwen-plus, qwen-max, qwen-flash).',
                $statusCode === 400 => $errorMessages[400] ?? 'Invalid request. Check model id and parameters.',
                $statusCode === 401 => $errorMessages[401] ?? 'Authentication failed. Check the API key — and that Region matches the region the key was created in.',
                $statusCode === 403 => $errorMessages[403] ?? 'Access denied: overdue balance, model not activated for this account, or a key from another region.',
                $statusCode === 404 => $errorMessages[404] ?? 'Model not found in this region. Check the model id and Region.',
                $statusCode === 429 => $errorMessages[429] ?? 'Rate limit or quota reached. Please slow down.',
                $statusCode >= 500  => $errorMessages['server'] ?? 'Alibaba Cloud Model Studio is temporarily unavailable.',
                default             => $errorMessages['api_error'] ?? "Qwen API error: HTTP {$statusCode}",
            };

            // Keep the original text: the provider's code matters when debugging.
            return new ModelResponseDTO(
                "error\n{$message}\n{$errorMessage}",
                true,
                $this->errorKindMeta($statusCode, $errorMessage)
            );
        }

        if (str_contains($errorMessage, 'Connection refused') || str_contains($errorMessage, 'Could not resolve host')) {
            $message = $errorMessages['connection_failed'] ?? 'Failed to connect to Alibaba Cloud Model Studio. Check your internet connection and Base URL.';
            return new ModelResponseDTO("error\n{$message}", true, $this->errorKindMeta(null, $errorMessage));
        }

        $message = $errorMessages['general'] ?? 'Error contacting Qwen: ' . $errorMessage;
        return new ModelResponseDTO("error\n{$message}", true, $this->errorKindMeta(null, $errorMessage));
    }

    /**
     * The /models list includes embedding, image, audio and other non-chat models.
     */
    protected function isChatModel(string $modelId): bool
    {
        foreach (config('ai.engines.qwen.non_chat_patterns', [
            'embedding', 'rerank', 'wanx', 'wan2', 'image', 'tts', 'asr', 'paraformer',
            'sambert', 'cosyvoice', 'audio', 'realtime', 'livetranslate', 'ocr',
        ]) as $pattern) {
            if (str_contains($modelId, $pattern)) {
                return false;
            }
        }
        return true;
    }

    protected function getFallbackModels(): array
    {
        $configured = config('ai.engines.qwen.models', []);
        if (!empty($configured)) {
            return $configured;
        }

        $models = [];
        foreach ([
            'qwen-plus'  => 'Qwen Plus',
            'qwen-max'   => 'Qwen Max',
            'qwen-flash' => 'Qwen Flash',
        ] as $id => $name) {
            $models[$id] = [
                'id'           => $id,
                'display_name' => $name,
                'owned_by'     => 'alibaba',
                'recommended'  => true,
                'source'       => 'fallback',
            ];
        }

        return $models;
    }

    protected function getFallbackModelOptions(): array
    {
        $options = [];
        foreach ($this->getFallbackModels() as $id => $info) {
            $options[$id] = (!empty($info['recommended']) ? '⭐ ' : '') . ($info['display_name'] ?? $id);
        }
        return $options;
    }

    protected function isRecommendedModel(string $modelId): bool
    {
        return in_array($modelId, config('ai.engines.qwen.recommended_models', ['qwen-plus', 'qwen-max', 'qwen-flash']), true);
    }
}
