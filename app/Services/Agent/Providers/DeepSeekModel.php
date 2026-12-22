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
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Cache\CacheManager;
use Psr\Log\LoggerInterface;

/**
 * DeepSeek AI engine implementation
 *
 * Supports DeepSeek-V3.2 via DeepSeek API (OpenAI-compatible).
 * DeepSeek V4 (deepseek-v4-pro / deepseek-v4-flash): hybrid models; thinking
 * mode and reasoning effort are set per preset (thinking / reasoning_effort).
 * The legacy V3 names (deepseek-chat / deepseek-reasoner) still pass through
 * if the API accepts them.
 * Reasoner responses include reasoning_content (CoT) which is stripped from context
 * on subsequent turns per DeepSeek multi-turn spec.
 */
class DeepSeekModel implements AIModelEngineInterface
{
    use AiModelPromptTrait;
    use RendersImageContent;
    use RetriesTransientErrors;

    protected string $serverUrl;
    protected string $apiKey;
    protected string $model;

    /** Model IDs that return reasoning_content */
    protected const REASONING_MODELS = [
        'deepseek-reasoner',
        'deepseek-v4-pro',
        'deepseek-v4-flash',
        'deepseek-flash',
    ];

    /** Thinking toggle values sent as {"thinking": {"type": …}}; '' = not sent */
    public const THINKING_OPTIONS = ['', 'enabled', 'disabled'];

    /** reasoning_effort values; '' = not sent (model default) */
    public const EFFORT_OPTIONS = ['', 'high', 'max'];

    /** V4 output ceiling */
    public const MAX_OUTPUT_TOKENS = 384000;

    public function __construct(
        protected HttpFactory $http,
        protected LoggerInterface $logger,
        protected CacheManager $cache,
        protected array $config = []
    ) {
        $defaultConfig = config('ai.engines.deepseek', []);
        $this->config  = array_merge($this->getDefaultConfig(), $defaultConfig, $config);

        $this->serverUrl = $this->config['server_url'];
        $this->apiKey    = $config['api_key'] ?? $this->config['api_key'] ?? '';
        $this->model     = $config['model']   ?? $this->config['model'];
    }

    /**
     * @inheritDoc
     */
    public function getName(): string
    {
        return 'deepseek';
    }

    /**
     * @inheritDoc
     */
    public function getDisplayName(): string
    {
        return config('ai.engines.deepseek.display_name', 'DeepSeek');
    }

    /**
     * @inheritDoc
     */
    public function getDescription(): string
    {
        return config(
            'ai.engines.deepseek.description',
            'DeepSeek V4 (Pro and Flash) — hybrid models with optional thinking mode and adjustable reasoning effort. OpenAI-compatible API with a 1M-token context window.'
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
        $validation = config('ai.engines.deepseek.validation', []);

        return [
            'api_key' => [
                'type'        => 'password',
                'label'       => 'API Key',
                'description' => 'Get your API key from https://platform.deepseek.com/api_keys',
                'placeholder' => 'sk-...',
                'required'    => true,
            ],
            'model' => [
                'type'             => 'dynamic_models',
                'label'            => 'Model',
                'description'      => 'deepseek-v4-pro — strongest, deepseek-v4-flash — fast and cheap. Both support thinking mode and a 1M-token context.',
                'loading_text'     => 'Loading available DeepSeek models...',
                'error_text'       => 'Failed to load models. Using fallback list.',
                'fallback_options' => $this->getFallbackModelOptions(),
                'required'         => true,
            ],
            'temperature' => [
                'type'        => 'number',
                'label'       => 'Temperature',
                'description' => 'Recommended: 0.0 for coding/math, 1.0 for data analysis, 1.3 for conversation/translation, 1.5 for creative writing',
                'min'         => $validation['temperature']['min'] ?? 0,
                'max'         => $validation['temperature']['max'] ?? 2,
                'step'        => 0.1,
                'required'    => false,
            ],
            'top_p' => [
                'type'     => 'number',
                'label'    => 'Top P',
                'description' => 'Nucleus sampling — alternative to temperature',
                'min'      => $validation['top_p']['min'] ?? 0,
                'max'      => $validation['top_p']['max'] ?? 1,
                'step'     => 0.05,
                'required' => false,
            ],
            'max_tokens' => [
                'type'        => 'number',
                'label'       => 'Max tokens',
                'description' => 'Max output tokens per response (V4: up to 384K). The context window itself is 1M tokens. With thinking on, the reasoning counts towards this limit — keep it generous.',
                'min'         => $validation['max_tokens']['min'] ?? 1,
                'max'         => $validation['max_tokens']['max'] ?? self::MAX_OUTPUT_TOKENS,
                'required'    => false,
            ],
            'frequency_penalty' => [
                'type'     => 'number',
                'label'    => 'Frequency penalty',
                'description' => 'Reduces likelihood of repeating frequently used tokens',
                'min'      => $validation['frequency_penalty']['min'] ?? -2,
                'max'      => $validation['frequency_penalty']['max'] ?? 2,
                'step'     => 0.1,
                'required' => false,
            ],
            'presence_penalty' => [
                'type'     => 'number',
                'label'    => 'Presence penalty',
                'description' => 'Reduces likelihood of repeating already used tokens',
                'min'      => $validation['presence_penalty']['min'] ?? -2,
                'max'      => $validation['presence_penalty']['max'] ?? 2,
                'step'     => 0.1,
                'required' => false,
            ],
            'thinking' => [
                'type'        => 'select',
                'label'       => 'Thinking mode',
                'description' => 'Whether the model reasons before answering. Not set = nothing is sent, the API default applies.',
                'options'     => [
                    'enabled'  => 'Enabled',
                    'disabled' => 'Disabled',
                ],
                'required' => false,
            ],
            'reasoning_effort' => [
                'type'        => 'select',
                'label'       => 'Reasoning effort',
                'description' => 'How hard the model thinks in thinking mode. "Max" is best for coding and agent work. Not set = nothing is sent, the API default applies.',
                'options'     => [
                    'high' => 'High',
                    'max'  => 'Max',
                ],
                'required' => false,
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
                'description' => 'Instructions for the model.',
                'placeholder' => 'You are a useful AI assistant...',
                'required'    => false,
                'rows'        => 6,
            ],
            'extra_body' => $this->extraBodyConfigField(
                'any extra request fields; they override the selectors above',
                '{"reasoning_effort": "max"}'
            ),
        ];
    }

    /**
     * @inheritDoc
     */
    public function getDefaultConfig(): array
    {
        return [
            'model'             => config('ai.engines.deepseek.model', 'deepseek-v4-pro'),
            'server_url'        => config('ai.engines.deepseek.server_url', 'https://api.deepseek.com/chat/completions'),
            'models_endpoint'   => config('ai.engines.deepseek.models_endpoint', 'https://api.deepseek.com/models'),
            'max_tokens'        => (int)   config('ai.engines.deepseek.max_tokens', 4096),
            'temperature'       => (float) config('ai.engines.deepseek.temperature', 1.0),
            'top_p'             => (float) config('ai.engines.deepseek.top_p', 1.0),
            'frequency_penalty' => (float) config('ai.engines.deepseek.frequency_penalty', 0.0),
            'presence_penalty'  => (float) config('ai.engines.deepseek.presence_penalty', 0.0),
            'api_key'           => config('ai.engines.deepseek.api_key', ''),
            'agent_results_role' => config('ai.engines.deepseek.agent_results_role', 'assistant'),
            'system_prompt'     => config('ai.engines.deepseek.system_prompt', 'You are a useful AI assistant.'),
        ];
    }

    /**
     * @inheritDoc
     */
    public function getRecommendedPresets(): array
    {
        $configPresets = config('ai.engines.deepseek.recommended_presets', []);
        if (!empty($configPresets)) {
            return $configPresets;
        }

        return self::v4Presets();
    }

    /**
     * Recommended presets for V4. Thinking with max effort for agent and coding
     * work; Flash without thinking for quick conversation.
     */
    public static function v4Presets(): array
    {
        return [
            [
                'name'        => 'DeepSeek V4 Pro - Agent / Coding',
                'description' => 'Thinking on, max reasoning effort — tools, code, multi-step work',
                'config'      => [
                    'model'            => 'deepseek-v4-pro',
                    'thinking'         => 'enabled',
                    'reasoning_effort' => 'max',
                    'max_tokens'       => 32768,
                ],
            ],
            [
                'name'        => 'DeepSeek V4 Pro - Conversation',
                'description' => 'Thinking off, for natural conversation',
                'config'      => [
                    'model'       => 'deepseek-v4-pro',
                    'thinking'    => 'disabled',
                    'temperature' => 1.3,
                    'top_p'       => 1.0,
                    'max_tokens'  => 8192,
                ],
            ],
            [
                'name'        => 'DeepSeek V4 Flash - Fast',
                'description' => 'Cheap and fast; good for summaries, compression, helpers',
                'config'      => [
                    'model'       => 'deepseek-v4-flash',
                    'thinking'    => 'disabled',
                    'temperature' => 0.7,
                    'top_p'       => 1.0,
                    'max_tokens'  => 8192,
                ],
            ],
        ];
    }

    /**
     * @inheritDoc
     */
    public function validateConfig(array $config): array
    {
        $errors     = [];
        $validation = config('ai.engines.deepseek.validation', []);

        if (empty($config['api_key'])) {
            $errors['api_key'] = 'API key is required';
        }

        if (empty($config['model'])) {
            $errors['model'] = 'Model name is required';
        }

        foreach (['temperature', 'top_p', 'frequency_penalty', 'presence_penalty', 'max_tokens'] as $field) {
            if (isset($config[$field], $validation[$field])) {
                $value = (float) $config[$field];
                $min   = $validation[$field]['min'] ?? null;
                $max   = $validation[$field]['max'] ?? null;

                if ($min !== null && $max !== null && ($value < $min || $value > $max)) {
                    $label          = ucfirst(str_replace('_', ' ', $field));
                    $errors[$field] = "{$label} must be between {$min} and {$max}";
                }
            }
        }

        if (isset($config['thinking']) && !in_array((string) $config['thinking'], self::THINKING_OPTIONS, true)) {
            $errors['thinking'] = 'Thinking must be empty, "enabled" or "disabled"';
        }
        if (isset($config['reasoning_effort']) && !in_array((string) $config['reasoning_effort'], self::EFFORT_OPTIONS, true)) {
            $errors['reasoning_effort'] = 'Reasoning effort must be empty, "high" or "max"';
        }

        if ($extraBodyError = $this->extraBodyError($config['extra_body'] ?? null)) {
            $errors['extra_body'] = $extraBodyError;
        }

        return $errors;
    }

    /**
     * @inheritDoc
     */
    public function testConnection(): bool
    {
        try {
            $response = $this->http
                ->withHeaders($this->getRequestHeaders())
                ->timeout(config('ai.engines.deepseek.timeout', 10))
                ->get($this->config['models_endpoint']);

            return $response->successful();
        } catch (\Exception) {
            return false;
        }
    }

    /**
     * @inheritDoc
     */
    /**
     * Generate an AI response, optionally with tool_calls support.
     *
     * When the preset operates in command_mode='tool_calls', Agent attaches
     * OpenAI-compatible tool schemas via ModelRequestDTO::additionalParams['tools'].
     * This method forwards them to the DeepSeek API and handles two response paths:
     *
     * - finish_reason='tool_calls': model wants to invoke plugins.
     *   tool_calls are serialized as JSON and returned as the response string.
     *   ToolCallParser in AgentActions will deserialize and execute them.
     *
     * - finish_reason='stop' (or absent): normal text response.
     *   Processed identically to the non-tool_calls path.
     *
     * @param  AiModelRequestInterface  $request
     * @return AiModelResponseInterface
     */
    public function generate(AiModelRequestInterface $request): AiModelResponseInterface
    {
        try {
            $messages = $this->buildMessages($request);

            $data = [
                'model'             => $this->model,
                'messages'          => $messages,
                'max_tokens'        => (int)   $this->config['max_tokens'],
                'temperature'       => (float) $this->config['temperature'],
                'top_p'             => (float) $this->config['top_p'],
                'frequency_penalty' => (float) $this->config['frequency_penalty'],
                'presence_penalty'  => (float) $this->config['presence_penalty'],
                'stream'            => false,
            ];

            // V4 thinking toggle and effort — sent only when chosen, so
            // "Model default" leaves the API's own default in place.
            // extra_body is merged after and can still override them.
            $thinking = (string) ($this->config['thinking'] ?? '');
            if (in_array($thinking, ['enabled', 'disabled'], true)) {
                $data['thinking'] = ['type' => $thinking];
            }
            $effort = (string) ($this->config['reasoning_effort'] ?? '');
            if (in_array($effort, ['high', 'max'], true)) {
                $data['reasoning_effort'] = $effort;
            }

            // Attach tool schemas when preset is in tool_calls mode.
            // tool_choice='auto' lets the model decide whether to call a tool
            // or respond with plain text — we never force a tool call.
            $tools = $request->getAdditionalParam('tools', []);
            if (!empty($tools)) {
                $data['tools']       = $tools;
                $data['tool_choice'] = 'auto';
            }

            $response = $this->post($data);

            // Thinking mode rejects a history where an earlier tool-call turn
            // has no reasoning_content (a turn saved by a non-thinking preset,
            // an interrupted cycle, an older record). Don't fail the cycle:
            // replay those turns as plain text — no tool_calls, no requirement —
            // and retry once.
            if ($response->status() === 400 && $this->isMissingReasoningError($response->json())) {
                $flattened = $this->buildMessages($request, flattenReasonlessToolTurns: true);

                if ($flattened !== $messages) {
                    $this->logger->warning('DeepSeek: tool-call turns without reasoning_content replayed as plain text', [
                        'model' => $this->model,
                    ]);
                    $data['messages'] = $flattened;
                    $response         = $this->post($data);
                }
            }

            if ($response->failed()) {
                $errorBody    = $response->json();
                $errorMessage = $errorBody['error']['message'] ?? 'Unknown error';
                throw new AiModelException("DeepSeek API Error ({$response->status()}): {$errorMessage}");
            }

            $result = $response->json();


            // Tokens → status bar timeline + telemetry (no-op outside a cycle)

            $this->reportUsage($result['usage'] ?? null);
            $choice        = $result['choices'][0] ?? null;
            $finishReason = $choice['finish_reason'] ?? null;
            $message      = $choice['message'] ?? null;

            // Log token usage if enabled
            if (isset($result['usage']) && config('ai.engines.deepseek.log_usage', true)) {
                $this->logger->info('DeepSeek tokens used', [
                    'model'             => $this->model,
                    'prompt_tokens'     => $result['usage']['prompt_tokens'],
                    'completion_tokens' => $result['usage']['completion_tokens'],
                    'total_tokens'      => $result['usage']['total_tokens'],
                ]);
            }

            // Tool-calls path: model chose to invoke one or more plugins.
            // Serialize tool_calls as JSON — ToolCallParser::parse() expects this format:
            //   {"tool_calls":[{"type":"function","function":{"name":"..","arguments":"{..}"}}]}
            if ($finishReason === 'tool_calls' && !empty($message['tool_calls'])) {
                $this->logger->info('DeepSeek tool_calls received', [
                    'model' => $this->model,
                    'count' => count($message['tool_calls']),
                ]);

                $reasoningContent = $message['reasoning_content'] ?? null;

                return new ModelResponseDTO(
                    json_encode(['tool_calls' => $message['tool_calls']]),
                    false,
                    array_merge(
                        $reasoningContent ? ['reasoning_content' => $reasoningContent] : [],
                        ['system_prompt' => $request->getResolvedSystemPrompt()]
                    )
                );
            }

            // Normal text response path.
            // A missing/empty content is only a real error when the API gave us nothing
            // structural. When finish_reason explains the emptiness (length after CoT,
            // content_filter, stop), it's a legitimate empty turn — the Agent loop
            // handles it. This matters especially for deepseek-reasoner: on
            // finish_reason='length' the whole token budget may have gone into
            // reasoning_content, leaving content empty though the turn is valid.
            $content          = $message['content'] ?? null;
            $reasoningContent = $message['reasoning_content'] ?? null;

            if ($content === null || trim($content) === '') {
                $knownReasons = ['stop', 'length', 'content_filter', 'tool_calls'];

                if ($message !== null && in_array($finishReason, $knownReasons, true)) {
                    $this->logger->info('DeepSeek returned empty content (non-error)', [
                        'model'         => $this->model,
                        'finish_reason' => $finishReason,
                    ]);

                    return new ModelResponseDTO(
                        '',
                        false,
                        array_merge(
                            $reasoningContent ? ['reasoning_content' => $reasoningContent] : [],
                            [
                                'system_prompt'  => $request->getResolvedSystemPrompt(),
                                'finish_reason'  => $finishReason,
                                'empty_response' => true,
                            ]
                        )
                    );
                }

                // No message / unknown finish_reason → genuinely malformed response.
                $this->logger->warning('Invalid DeepSeek response format', [
                    'response' => $result,
                    'model'    => $this->model,
                ]);
                throw new AiModelException(
                    config('ai.global.error_messages.invalid_format', 'Invalid response format from DeepSeek API')
                );
            }

            // Log reasoning_content when using deepseek-reasoner (CoT mode)
            if ($reasoningContent) {
                $this->logger->info('DeepSeek reasoning content received', [
                    'model'            => $this->model,
                    'reasoning_length' => strlen($reasoningContent),
                ]);
            }

            return new ModelResponseDTO(
                $this->cleanOutput($content),
                false,
                array_merge(
                    $reasoningContent ? ['reasoning_content' => $reasoningContent] : [],
                    ['system_prompt' => $request->getResolvedSystemPrompt()]
                )
            );

        } catch (\Exception $e) {
            $this->logger->error('DeepSeekModel error: ' . $e->getMessage(), [
                'trace'        => $e->getTraceAsString(),
                'context_size' => count($request->getContext()),
                'model'        => $this->model,
            ]);

            return $this->handleError($e);
        }
    }

    /**
     * @inheritDoc
     */
    public function getAvailableModels(?array $config = null): array
    {
        $apiKey = $config['api_key'] ?? $this->apiKey ?? '';

        if (empty($apiKey)) {
            $this->logger->info('No DeepSeek API key provided, using fallback models');
            return $this->getFallbackModels();
        }

        $cacheKey      = 'deepseek_models_' . substr(md5($apiKey), 0, 8);
        $cacheLifetime = config('ai.engines.deepseek.models_cache_lifetime', 3600);

        return $this->cache->remember($cacheKey, $cacheLifetime, function () use ($apiKey) {
            try {
                $response = $this->http
                    ->withHeaders([
                        'Content-Type'  => 'application/json',
                        'Authorization' => 'Bearer ' . $apiKey,
                    ])
                    ->timeout(config('ai.engines.deepseek.timeout', 30))
                    ->get($this->config['models_endpoint']);

                if ($response->successful()) {
                    $data   = $response->json();
                    $models = [];

                    foreach ($data['data'] ?? [] as $model) {
                        $modelId = $model['id'] ?? '';
                        if (empty($modelId)) {
                            continue;
                        }

                        $models[$modelId] = [
                            'id'           => $modelId,
                            'display_name' => $this->formatModelDisplayName($modelId),
                            'owned_by'     => $model['owned_by'] ?? 'deepseek',
                            'source'       => 'api',
                            'recommended'  => $this->isRecommendedModel($modelId),
                        ];
                    }

                    if (!empty($models)) {
                        $this->logger->info('DeepSeek models fetched from API', ['count' => count($models)]);
                        return $models;
                    }
                }

                $this->logger->warning('Failed to fetch DeepSeek models from API', [
                    'status' => $response->status(),
                ]);

            } catch (\Exception $e) {
                $this->logger->error('Error fetching DeepSeek models: ' . $e->getMessage());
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

        if (isset($newConfig['server_url'])) {
            $this->serverUrl = $newConfig['server_url'];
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
        $modePresets = config('ai.engines.deepseek.mode_presets', []);

        if (isset($modePresets[$mode])) {
            $this->config = array_merge($this->config, $modePresets[$mode]);
            return;
        }

        switch ($mode) {
            case 'creative':
                $this->config = array_merge($this->config, [
                    'temperature' => 1.5,
                    'top_p'       => 1.0,
                    'max_tokens'  => 4096,
                ]);
                break;

            case 'focused':
                $this->config = array_merge($this->config, [
                    'temperature' => 0.0,
                    'top_p'       => 1.0,
                    'max_tokens'  => 8192,
                ]);
                break;

            case 'balanced':
            default:
                $this->config = array_merge($this->config, [
                    'temperature' => 1.0,
                    'top_p'       => 1.0,
                    'max_tokens'  => 4096,
                ]);
                break;
        }
    }

    /**
     * Clear models cache
     */
    public function clearModelsCache(): void
    {
        $cacheKey = 'deepseek_models_' . substr(md5($this->apiKey), 0, 8);
        $this->cache->forget($cacheKey);
    }

    /**
     * Check if current model is a reasoning/thinking model
     */
    public function isReasoningModel(): bool
    {
        return in_array($this->model, self::REASONING_MODELS, true);
    }

    // ─── Protected helpers ────────────────────────────────────────────────────

    /**
     * Build messages array for the DeepSeek API.
     *
     * DeepSeek is OpenAI-compatible, so the system prompt goes as the first
     * message.
     *
     * reasoning_content handling (per DeepSeek thinking-mode spec):
     *   - After a tool call, reasoning_content MUST be passed back in every
     *     subsequent turn or the API returns 400 — so it is re-attached on the
     *     structured assistant+tool_calls turn.
     *   - Without a tool call, previous-turn reasoning_content is ignored by the
     *     API (and rejected by some R1 configs), so it is deliberately NOT
     *     re-attached on a plain assistant turn. It still lives in metadata for
     *     the UI.
     *
     * Role mapping:
     *   user    → role: user
     *   command → role: assistant + tool_calls (if tool_calls_raw in metadata)
     *             role: assistant (plain, for tag-mode command messages)
     *   result  → role: tool + tool_call_id    (if tool_call_id in metadata)
     *             role: agent_results_role      (plain, for tag-mode result messages)
     *   default → role: assistant
     *
     * @param  AiModelRequestInterface $request
     * @return array                   Messages array ready for the DeepSeek API
     */
    protected function buildMessages(AiModelRequestInterface $request, bool $flattenReasonlessToolTurns = false): array
    {
        // tool_call ids of turns replayed as plain text: their results must
        // follow as plain messages too (a 'tool' message needs its tool_calls).
        $flattenedCallIds = [];

        $systemMessage = $this->prepareMessage($request);
        $messages      = [];

        if (!empty(trim($systemMessage))) {
            $messages[] = [
                'role'    => 'system',
                'content' => $systemMessage,
            ];
        }

        foreach ($request->getContext() as $entry) {
            $role    = $entry['role']    ?? 'assistant';
            $content = $entry['content'] ?? '';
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
                    // tool_calls mode: restore structured assistant+tool_calls turn.
                    // The engine stored the raw tool_calls JSON in metadata when it
                    // detected finish_reason='tool_calls' from the API.
                    $toolCallsRaw     = $metadata['tool_calls_raw'] ?? null;
                    $reasoningContent = $metadata['reasoning_content'] ?? null;
                    if ($toolCallsRaw) {
                        $decoded    = json_decode($toolCallsRaw, true);
                        $toolCalls  = $decoded['tool_calls'] ?? [];

                        if (!empty($toolCalls) && $flattenReasonlessToolTurns && !$reasoningContent) {
                            foreach ($toolCalls as $call) {
                                if (!empty($call['id'])) {
                                    $flattenedCallIds[$call['id']] = true;
                                }
                            }
                            $messages[] = [
                                'role'    => 'assistant',
                                'content' => trim((string) $content) !== ''
                                    ? (string) $content
                                    : json_encode(['tool_calls' => $toolCalls], JSON_UNESCAPED_UNICODE),
                            ];
                            break;
                        }

                        if (!empty($toolCalls)) {
                            // Emit null content — OpenAI spec requires content=null
                            // when tool_calls are present in the assistant turn.
                            // reasoning_content MUST ride along: after a tool call
                            // DeepSeek requires it back in every subsequent turn (else 400).
                            $assistantMsg = [
                                'role'       => 'assistant',
                                'content'    => null,
                                'tool_calls' => $toolCalls,
                            ];

                            if ($reasoningContent) {
                                $assistantMsg['reasoning_content'] = $reasoningContent;
                            }

                            $messages[] = $assistantMsg;
                            break;
                        }
                    }

                    // tag-mode fallback: plain assistant message, no tool call this turn.
                    // reasoning_content is deliberately NOT re-attached — without a tool
                    // call DeepSeek ignores it (and some R1 configs 400 on it).
                    $messages[] = ['role' => 'assistant', 'content' => $content];
                    break;
                case 'result':
                    $toolResults = $metadata['tool_results'] ?? null;
                    $resultIds   = is_array($toolResults) ? array_column($toolResults, 'tool_call_id') : [];
                    $flattened   = $resultIds !== [] && array_intersect_key(array_flip($resultIds), $flattenedCallIds) !== [];

                    if ($flattened) {
                        $fallbackRole = $this->config['agent_results_role'] ?? 'assistant';
                        $messages[]   = [
                            'role'    => $fallbackRole === 'tool' ? 'assistant' : $fallbackRole,
                            'content' => trim((string) $content) !== ''
                                ? (string) $content
                                : implode("\n\n", array_map(fn ($tr) => (string) ($tr['content'] ?? ''), $toolResults)),
                        ];
                    } elseif ($toolResults && is_array($toolResults)) {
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
                        $messages[] = [
                            'role'    => $fallbackRole,
                            'content' => $content,
                        ];
                    }
                    break;
                default:
                    $messages[] = ['role' => 'assistant', 'content' => $content];
                    break;
            }
        }
        return $messages;
    }

    private function post(array $data): \Illuminate\Http\Client\Response
    {
        return $this->withTransientRetry(
            $this->http
                ->withHeaders($this->getRequestHeaders())
                ->timeout((int) config('ai.engines.deepseek.timeout', 120))
        )->post($this->serverUrl, $this->applyExtraBody($data));
    }

    /**
     * "The `reasoning_content` in the thinking mode must be passed back to the API."
     */
    private function isMissingReasoningError(?array $body): bool
    {
        $message = (string) ($body['error']['message'] ?? '');

        return str_contains($message, 'reasoning_content') && str_contains($message, 'passed back');
    }

    /**
     * Get request headers
     */
    protected function getRequestHeaders(): array
    {
        return [
            'Content-Type'  => 'application/json',
            'Authorization' => 'Bearer ' . $this->apiKey,
        ];
    }

    /**
     * Clean output
     */
    protected function cleanOutput(?string $output): string
    {
        if (empty($output)) {
            return 'response_from_model\n' . config(
                'ai.global.error_messages.empty_response',
                'Error: DeepSeek did not provide a response.'
            );
        }

        $clean = trim($output);

        $cleanupPattern = config('ai.engines.deepseek.cleanup.role_prefixes', '/^(Assistant|AI):\s*/i');
        $clean          = preg_replace($cleanupPattern, '', $clean);

        if (empty($clean)) {
            return 'response_from_model\n' . config(
                'ai.global.error_messages.empty_response',
                'Error: DeepSeek returned an empty response.'
            );
        }

        return $clean;
    }

    /**
     * Handle API errors with specific DeepSeek error codes
     */
    protected function handleError(\Exception $e): ModelResponseDTO
    {
        $errorMessage = $e->getMessage();
        $errorMessages = config('ai.engines.deepseek.error_messages', []);

        $this->logger->error('DeepSeek Error Details', [
            'error'      => $errorMessage,
            'model'      => $this->model,
            'server_url' => $this->serverUrl,
        ]);

        if (preg_match('/DeepSeek API Error \((\d+)\)/', $errorMessage, $matches)) {
            $statusCode = (int) $matches[1];

            $message = match ($statusCode) {
                400 => $errorMessages[400] ?? 'Invalid request format. Please check your configuration.',
                401 => $errorMessages[401] ?? 'Authentication failed. Please check your DeepSeek API key.',
                402 => $errorMessages[402] ?? 'Insufficient balance. Please top up your DeepSeek account.',
                422 => $errorMessages[422] ?? 'Invalid parameters. Please check your model configuration.',
                429 => $errorMessages[429] ?? 'Rate limit reached. Please slow down your requests.',
                500 => $errorMessages[500] ?? 'DeepSeek server error. Please try again later.',
                503 => $errorMessages[503] ?? 'DeepSeek server overloaded. Please retry after a short wait.',
                default => $errorMessages['api_error'] ?? "DeepSeek API error: HTTP {$statusCode}",
            };

            return new ModelResponseDTO("error\n{$message}", true, $this->errorKindMeta($statusCode, $errorMessage));
        }

        if (str_contains($errorMessage, 'Connection refused') || str_contains($errorMessage, 'Could not resolve host')) {
            $message = $errorMessages['connection_failed'] ?? 'Failed to connect to DeepSeek API. Check your internet connection.';
            return new ModelResponseDTO("error\n{$message}", true, $this->errorKindMeta(null, $errorMessage));
        }

        $message = $errorMessages['general'] ?? 'Error contacting DeepSeek: ' . $errorMessage;
        // Classified by the ORIGINAL exception text (cURL error etc.), not by the
        // friendly configured message, which may say nothing about the cause.
        return new ModelResponseDTO("error\n{$message}", true, $this->errorKindMeta(null, $errorMessage));
    }

    /**
     * Get fallback models
     */
    protected function getFallbackModels(): array
    {
        return [
            'deepseek-chat' => [
                'id'           => 'deepseek-chat',
                'display_name' => 'DeepSeek V3 (Chat)',
                'owned_by'     => 'deepseek',
                'recommended'  => true,
                'source'       => 'fallback',
            ],
            'deepseek-reasoner' => [
                'id'           => 'deepseek-reasoner',
                'display_name' => 'DeepSeek V3 (Reasoner / CoT)',
                'owned_by'     => 'deepseek',
                'recommended'  => true,
                'source'       => 'fallback',
            ],
        ];
    }

    /**
     * Get fallback model options for select field
     */
    protected function getFallbackModelOptions(): array
    {
        return [
            'deepseek-v4-pro'   => '⭐ DeepSeek V4 Pro',
            'deepseek-v4-flash' => '⭐ DeepSeek V4 Flash',
        ];
    }

    /**
     * Format model display name
     */
    protected function formatModelDisplayName(string $modelId): string
    {
        return match ($modelId) {
            'deepseek-v4-pro'   => 'DeepSeek V4 Pro',
            'deepseek-v4-flash', 'deepseek-flash' => 'DeepSeek V4 Flash',
            'deepseek-chat'     => 'DeepSeek V3 Chat (legacy)',
            'deepseek-reasoner' => 'DeepSeek V3 Reasoner (legacy)',
            default             => ucwords(str_replace(['-', '_'], ' ', $modelId)),
        };
    }

    /**
     * Check if model is recommended
     */
    protected function isRecommendedModel(string $modelId): bool
    {
        return in_array($modelId, ['deepseek-v4-pro', 'deepseek-v4-flash', 'deepseek-flash'], true);
    }
}
