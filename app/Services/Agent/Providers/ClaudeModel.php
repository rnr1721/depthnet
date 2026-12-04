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
 * Claude AI engine implementation
 *
 * Supports Claude 3 family models via Anthropic API
 */
class ClaudeModel implements AIModelEngineInterface
{
    use AiModelPromptTrait;
    use RendersImageContent;
    use RetriesTransientErrors;

    protected string $serverUrl;
    protected string $apiKey;
    protected string $model;

    public function __construct(
        protected HttpFactory $http,
        protected LoggerInterface $logger,
        protected CacheManager $cache,
        protected array $config = []
    ) {
        // Get default config from global AI config
        $defaultConfig = config('ai.engines.claude', []);

        // Merge with provided config
        $this->config = array_merge($this->getDefaultConfig(), $defaultConfig, $config);

        $this->serverUrl = $this->config['server_url'];

        $this->apiKey = $config['api_key'] ?? $this->config['api_key'] ?? '';
        $this->model = $config['model'] ?? $this->config['model'];
    }

    /**
     * @inheritDoc
     */
    public function getName(): string
    {
        return 'claude';
    }

    /**
     * @inheritDoc
     */
    public function getDisplayName(): string
    {
        return config('ai.engines.claude.display_name', 'Claude (Anthropic)');
    }

    /**
     * @inheritDoc
     */
    public function getDescription(): string
    {
        return config(
            'ai.engines.claude.description',
            'Claude AI by Anthropic is a powerful language model with excellent analysis, creativity, and security capabilities. Supports the Claude 3 Haiku, Sonnet, and Opus models.'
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
        $models = config('ai.engines.claude.models', []);
        $validation = config('ai.engines.claude.validation', []);

        $modelOptions = [];
        foreach ($models as $modelId => $modelInfo) {
            $modelOptions[$modelId] = $modelInfo['display_name'] ?? $modelId;
        }

        return [
            'api_key' => [
                'type' => 'password',
                'label' => 'API key',
                'description' => 'API key from Anthropic Console',
                'placeholder' => 'sk-ant-api03-...',
                'required' => true
            ],
            'model' => [
                'type' => 'dynamic_models',
                'label' => 'Model Claude',
                'description' => 'Select the Claude model to use',
                'required' => true,
                'depends_on' => 'api_key',
                'loading_text' => 'Loading available Claude models...',
                'error_text' => 'Failed to load models. Using fallback list.',
                'fallback_options' => $this->getFallbackModelOptions()
            ],
            'temperature' => [
                'type' => 'number',
                'label' => 'Temperature',
                'description' => 'Controls the randomness of responses (0 = deterministic, 1 = creative)',
                'min' => $validation['temperature']['min'] ?? 0,
                'max' => $validation['temperature']['max'] ?? 1,
                'step' => 0.1,
                'required' => false
            ],
            'top_p' => [
                'type' => 'number',
                'label' => 'Top P',
                'description' => 'Nucleus sampling - temperature alternative',
                'min' => $validation['top_p']['min'] ?? 0,
                'max' => $validation['top_p']['max'] ?? 1,
                'step' => 0.05,
                'required' => false
            ],
            'max_tokens' => [
                'type' => 'number',
                'label' => 'Max tokens',
                'description' => 'Maximum number of tokens in response',
                'min' => $validation['max_tokens']['min'] ?? 1,
                'max' => $validation['max_tokens']['max'] ?? 8192,
                'required' => false
            ],
            'agent_results_role' => [
                'type' => 'select',
                'label' => 'Role for Agent Results in context',
                'description' => 'Select role for Agent Results in context (default is "assistant")',
                'options' => [
                    'system' => 'system',
                    'assistant' => 'assistant',
                    'user' => 'user',
                    'tool' => 'tool'
                ],
                'required' => false
            ],
            'system_prompt' => [
                'type' => 'textarea',
                'label' => 'System prompt',
                'description' => 'Instructions for AI on how to behave and respond',
                'placeholder' => 'You are a useful AI assistant...',
                'required' => false,
                'rows' => 6
            ],
            'extra_body' => $this->extraBodyConfigField(
                'extended thinking {"thinking": {"type": "enabled", "budget_tokens": 4000}} (temperature must then be removed: {"temperature": null})',
                '{"thinking": {"type": "enabled", "budget_tokens": 4000}, "temperature": null}'
            ),
        ];
    }

    /**
     * Get fallback model options for select field
     */
    protected function getFallbackModelOptions(): array
    {
        $models = $this->getFallbackModels();
        $options = [];

        foreach ($models as $modelId => $modelInfo) {
            $prefix = $modelInfo['recommended'] ? '⭐ ' : '';
            $options[$modelId] = $prefix . $modelInfo['display_name'];
        }

        return $options;
    }

    /**
     * @inheritDoc
     */
    public function getRecommendedPresets(): array
    {
        // Get presets from config or use hardcoded fallback
        $configPresets = config('ai.engines.claude.recommended_presets', []);

        if (!empty($configPresets)) {
            return $configPresets;
        }

        // Fallback to default presets
        return [
            [
                'name' => 'Claude 3.5 Sonnet - Creative',
                'description' => 'Creative Writing and Brainstorming with Claude 3.5 Sonnet',
                'config' => [
                    'model' => 'claude-3-5-sonnet-20241022',
                    'temperature' => 1.0,
                    'top_p' => 0.95,
                    'max_tokens' => 4096,
                ]
            ],
            [
                'name' => 'Claude 3.5 Sonnet - Balanced',
                'description' => 'Universal settings with Claude 3.5 Sonnet',
                'config' => [
                    'model' => 'claude-3-5-sonnet-20241022',
                    'temperature' => 0.8,
                    'top_p' => 0.9,
                    'max_tokens' => 4096,
                ]
            ],
            [
                'name' => 'Claude 3 Opus - Power',
                'description' => 'The most powerful Claude model for demanding tasks',
                'config' => [
                    'model' => 'claude-3-opus-20240229',
                    'temperature' => 0.7,
                    'top_p' => 0.9,
                    'max_tokens' => 4096,
                ]
            ],
            [
                'name' => 'Claude 3 Haiku - Fast',
                'description' => 'Fast and economical answers with Claude 3 Haiku',
                'config' => [
                    'model' => 'claude-3-haiku-20240307',
                    'temperature' => 0.7,
                    'top_p' => 0.9,
                    'max_tokens' => 2048,
                ]
            ],
            [
                'name' => 'Claude 3 Sonnet - Precise',
                'description' => 'Accurate and analytical answers with Claude 3 Sonnet',
                'config' => [
                    'model' => 'claude-3-sonnet-20240229',
                    'temperature' => 0.3,
                    'top_p' => 0.8,
                    'max_tokens' => 2048,
                ]
            ]
        ];
    }

    /**
     * @inheritDoc
     */
    public function getDefaultConfig(): array
    {
        return [
            'model' => config('ai.engines.claude.model', 'claude-3-5-sonnet-20241022'),
            'models_endpoint' => 'https://api.anthropic.com/v1/models',
            'max_tokens' => config('ai.engines.claude.max_tokens', 4096),
            'temperature' => config('ai.engines.claude.temperature', 0.8),
            'top_p' => config('ai.engines.claude.top_p', 0.9),
            'api_key' => config('ai.engines.claude.api_key', ''),
            'server_url' => config('ai.engines.claude.server_url', 'https://api.anthropic.com/v1/messages'),
            'agent_results_role' => config('ai.engines.claude.agent_results_role', 'assistant'),
            'system_prompt' => config('ai.engines.claude.system_prompt', 'You are a useful AI assistant. Answer in Russian.')
        ];
    }

    /**
     * @inheritDoc
     */
    public function validateConfig(array $config): array
    {
        $errors = [];

        // Required fields
        if (empty($config['api_key'])) {
            $errors['api_key'] = 'API key is required';
        }

        // Get validation rules from config
        $validation = config('ai.engines.claude.validation', []);

        // Validate temperature
        if (isset($config['temperature'])) {
            $temp = (float) $config['temperature'];
            $min = $validation['temperature']['min'] ?? 0;
            $max = $validation['temperature']['max'] ?? 1;

            if ($temp < $min || $temp > $max) {
                $errors['temperature'] = "Temperature must be between {$min} and {$max}";
            }
        }

        // Validate top_p
        if (isset($config['top_p'])) {
            $topP = (float) $config['top_p'];
            $min = $validation['top_p']['min'] ?? 0;
            $max = $validation['top_p']['max'] ?? 1;

            if ($topP < $min || $topP > $max) {
                $errors['top_p'] = "Top P must be between {$min} and {$max}";
            }
        }

        // Validate max_tokens
        if (isset($config['max_tokens'])) {
            $maxTokens = (int) $config['max_tokens'];
            $min = $validation['max_tokens']['min'] ?? 1;
            $max = $validation['max_tokens']['max'] ?? 8192;

            if ($maxTokens < $min || $maxTokens > $max) {
                $errors['max_tokens'] = "The maximum number of tokens must be between {$min} and {$max}";
            }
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
            $data = [
                'model' => $this->model,
                'max_tokens' => 10,
                'messages' => [
                    ['role' => 'user', 'content' => 'Hi']
                ]
            ];

            $headers = $this->getRequestHeaders();
            $timeout = config('ai.engines.claude.timeout', 10);

            $response = $this->http
                ->withHeaders($headers)
                ->timeout($timeout)
                ->post($this->serverUrl, $data);

            return $response->successful();

        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * Generate an AI response, optionally with tool_use support.
     *
     * When the preset operates in command_mode='tool_calls', Agent attaches
     * OpenAI-compatible tool schemas via ModelRequestDTO::additionalParams['tools'].
     * This method converts them to Anthropic format and forwards them to the API.
     *
     * Two response paths:
     *
     * - tool_use blocks present in content[]: model chose to invoke plugins.
     *   Blocks are serialized as a JSON array and returned as the response string.
     *   ToolCallParser recognizes the Anthropic format (type=tool_use) and maps
     *   them to ParsedCommand[] for CommandExecutor.
     *
     * - No tool_use blocks: normal text response, processed as before.
     *
     * @param  AiModelRequestInterface  $request
     * @return AiModelResponseInterface
     */
    public function generate(AiModelRequestInterface $request): AiModelResponseInterface
    {
        try {
            $messages      = $this->buildMessages($request);
            $systemMessage = $this->prepareMessage($request);

            $data = [
                'model'       => $this->model,
                'max_tokens'  => $this->config['max_tokens'],
                'temperature' => $this->config['temperature'],
                'top_p'       => $this->config['top_p'],
                'messages'    => $messages,
            ];

            if (!empty(trim($systemMessage))) {
                $data['system'] = $systemMessage;
            }

            // Attach tool schemas when preset is in tool_calls mode.
            // OpenAI-format schemas from ToolSchemaBuilder are converted to
            // Anthropic's native format here.
            // tool_choice='auto' lets the model decide whether to use tools.
            $tools = $request->getAdditionalParam('tools', []);
            if (!empty($tools)) {
                $data['tools']       = $this->convertToolsToAnthropicFormat($tools);
                $data['tool_choice'] = ['type' => 'auto'];
            }

            $headers  = $this->getRequestHeaders();
            $timeout  = config('ai.engines.claude.timeout', 120);

            $response = $this->withTransientRetry(
                $this->http
                    ->withHeaders($headers)
                    ->timeout($timeout)
            )->post($this->serverUrl, $this->applyExtraBody($data));

            if ($response->failed()) {
                $errorBody    = $response->json();
                $errorMessage = $errorBody['error']['message']
                    ?? config('ai.global.error_messages.connection_failed', 'Unknown error');
                throw new AiModelException("Claude API Error ({$response->status()}): $errorMessage");
            }

            $result = $response->json();


            // Tokens → status bar timeline + telemetry (no-op outside a cycle)

            $this->reportUsage($result['usage'] ?? null);

            $stopReason = $result['stop_reason'] ?? null;

            // Tool-use path: find type=tool_use blocks in the content array.
            $toolUseBlocks = array_values(array_filter(
                $result['content'] ?? [],
                fn ($block) => ($block['type'] ?? '') === 'tool_use'
            ));

            if (!empty($toolUseBlocks)) {
                $this->logger->info('Claude tool_use blocks received', [
                    'model' => $this->model,
                    'count' => count($toolUseBlocks),
                ]);

                return new ModelResponseDTO(
                    json_encode($toolUseBlocks)
                );
            }

            // refusal — a safety classifier declined, returned as a normal HTTP 200.
            // Not a parse error, but not a silent empty turn either: surface it as a soft
            // error so it's visible in the UI and the loop doesn't blindly re-run the same
            // prompt into the same refusal.
            if ($stopReason === 'refusal') {
                $this->logger->warning('Claude declined to respond (refusal)', [
                    'model' => $this->model,
                ]);
                return new ModelResponseDTO(
                    "error\nClaude declined to respond to this request (safety refusal).",
                    true
                );
            }

            // Collect text blocks. A valid response may legitimately contain no text:
            // only thinking blocks (thinking-enabled turns begin with one), or nothing at
            // all when stopped by max_tokens / context window before any text was emitted.
            $textBlocks = array_values(array_filter(
                $result['content'] ?? [],
                fn ($block) => ($block['type'] ?? '') === 'text'
            ));

            if (empty($textBlocks)) {
                // stop_reason values that explain an empty/text-less response without it
                // being a malformed one. Per Anthropic's stop-reason reference.
                $knownReasons = [
                    'end_turn',
                    'max_tokens',
                    'stop_sequence',
                    'tool_use',
                    'pause_turn',
                    'model_context_window_exceeded',
                ];

                if (in_array($stopReason, $knownReasons, true)) {
                    $this->logger->info('Claude returned no text block (non-error)', [
                        'model'       => $this->model,
                        'stop_reason' => $stopReason,
                    ]);

                    return new ModelResponseDTO(
                        '',
                        false,
                        [
                            'system_prompt'  => $request->getResolvedSystemPrompt(),
                            'stop_reason'    => $stopReason,
                            'empty_response' => true,
                        ]
                    );
                }

                // Unknown/absent stop_reason and no text → genuinely malformed response.
                $this->logger->warning('Invalid Claude response format', ['response' => $result]);
                $errorMessage = config(
                    'ai.global.error_messages.invalid_format',
                    'Invalid response format from Claude API'
                );
                throw new AiModelException($errorMessage);
            }

            return new ModelResponseDTO(
                $this->cleanOutput($textBlocks[0]['text']),
                false,
                ['system_prompt' => $request->getResolvedSystemPrompt()]
            );

        } catch (\Exception $e) {
            $this->logger->error("ClaudeModel error: " . $e->getMessage(), [
                'trace'        => $e->getTraceAsString(),
                'context_size' => count($request->getContext()),
                'model'        => $this->model,
            ]);

            $status = preg_match('/Claude API Error \((\d{3})\)/', $e->getMessage(), $m) ? (int) $m[1] : null;

            if (str_contains($e->getMessage(), 'API Error')) {
                return new ModelResponseDTO(
                    "error\nClaude API error: " . $e->getMessage(),
                    true,
                    $this->errorKindMeta($status, $e->getMessage())
                );
            }

            return new ModelResponseDTO(
                "error\nError on Claude request: " . $e->getMessage(),
                true,
                $this->errorKindMeta(null, $e->getMessage())
            );
        }
    }

    /**
     * @inheritDoc
     */
    public function updateConfig(array $newConfig): void
    {
        $this->config = array_merge($this->config, $newConfig);

        // Update the model if passed
        if (isset($newConfig['model'])) {
            $this->model = $newConfig['model'];
        }

        // Update API key if passed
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
            'model' => $this->model,
            'api_key' => $this->apiKey ? substr($this->apiKey, 0, 8) . '...' : '',
        ]);
    }

    /**
     * Get request headers from config
     */
    protected function getRequestHeaders(): array
    {
        $baseHeaders = config('ai.engines.claude.request_headers', [
            'Content-Type' => 'application/json',
            'anthropic-version' => '2023-06-01',
        ]);

        return array_merge($baseHeaders, [
            'x-api-key' => $this->apiKey,
        ]);
    }

    /**
     * Build messages array for the Anthropic Claude API.
     *
     * Note: Claude requires strictly alternating user/assistant turns.
     * ContextBuilders already ensure the conversation ends with a user message.
     *
     * Role mapping:
     *   user    → role: user (plain string content)
     *   command → role: assistant, content: [{type:tool_use, ...}] (tool_calls mode)
     *             role: assistant, content: string                  (tag-mode fallback)
     *   result  → role: user, content: [{type:tool_result, ...}, {type:text, text:...}] (tool_calls mode)
     *             role: agent_results_role, content: string         (tag-mode fallback)
     *   default → role: assistant, content: string
     *
     * @param  AiModelRequestInterface $request
     * @return array                   Messages array ready for the Anthropic API
     */
    protected function buildMessages(AiModelRequestInterface $request): array
    {
        $messages = [];
        $context  = $request->getContext();

        foreach ($context as $entry) {
            $role     = $entry['role']     ?? 'thinking';
            $content  = $entry['content']  ?? '';
            $metadata = $entry['metadata'] ?? [];

            $hasToolCalls   = $role === 'command' && !empty($metadata['tool_calls_raw']);
            $hasToolResults = $role === 'result'  && !empty($metadata['tool_results']);

            if (empty(trim((string) $content)) && !$hasToolCalls && !$hasToolResults && !$this->hasImageContent($metadata)) {
                continue;
            }

            switch ($role) {
                case 'user':
                    $messages[] = [
                        'role'    => 'user',
                        'content' => $this->userContent((string) $content, $metadata, self::IMAGE_FORMAT_ANTHROPIC),
                    ];
                    break;

                case 'command':
                    $toolCallsRaw = $metadata['tool_calls_raw'] ?? null;
                    if ($toolCallsRaw) {
                        $toolUseBlocks = json_decode($toolCallsRaw, true);

                        // Validate: decoded data must be an array of tool_use blocks
                        if (is_array($toolUseBlocks) && !empty($toolUseBlocks) && ($toolUseBlocks[0]['type'] ?? '') === 'tool_use') {
                            $blocks = [];

                            // Text block (model's reasoning) goes BEFORE tool_use per Anthropic spec.
                            // In tool_calls mode persistToolCalls() stores the raw tool_use
                            // JSON as the message content, so content usually IS the same
                            // JSON as tool_calls_raw. Echoing it back as text would show the
                            // model its own calls written as JSON text — doubling tokens and
                            // teaching it to "write" tool calls instead of making them.
                            $isJsonEcho = trim((string) $content) === trim((string) $toolCallsRaw);

                            if (!$isJsonEcho && !empty(trim((string)$content))) {
                                $blocks[] = [
                                    'type' => 'text',
                                    'text' => $content,
                                ];
                            }

                            // Then the tool_use blocks
                            foreach ($toolUseBlocks as $block) {
                                $blocks[] = $block;
                            }

                            $messages[] = [
                                'role'    => 'assistant',
                                'content' => $blocks,
                            ];
                            break;
                        }
                    }

                    // tag-mode fallback: plain assistant message
                    $messages[] = [
                        'role'    => 'assistant',
                        'content' => $content,
                    ];
                    break;

                case 'result':
                    $toolResults = $metadata['tool_results'] ?? null;
                    if ($toolResults && is_array($toolResults)) {
                        $blocks = [];
                        foreach ($toolResults as $tr) {
                            if (empty($tr['tool_call_id'])) {
                                continue;
                            }
                            $block = [
                                'type'        => 'tool_result',
                                'tool_use_id' => $tr['tool_call_id'],
                                'content'     => $tr['content'] ?? '',
                            ];

                            if (!empty($tr['is_error'])) {
                                $block['is_error'] = true;
                            }

                            $blocks[] = $block;
                        }

                        if (!empty($blocks)) {
                            // Previously the full formatted result ($content) was appended
                            // here as a text block — every tool output went into the context
                            // TWICE (tool_result + text). Success/error is now carried by
                            // is_error on each tool_result; only the timestamp line is kept.
                            if (preg_match('/for date [^\n]+/', (string) $content, $m)) {
                                $blocks[] = [
                                    'type' => 'text',
                                    'text' => 'Command results ' . trim($m[0]),
                                ];
                            }

                            $messages[] = [
                                'role'    => 'user',
                                'content' => $blocks,
                            ];
                            break;
                        }
                    }

                    // tag-mode fallback or no tool_results
                    $messages[] = [
                        'role'    => $this->config['agent_results_role'] ?? 'assistant',
                        'content' => $content,
                    ];
                    break;

                default:
                    $messages[] = [
                        'role'    => 'assistant',
                        'content' => $content,
                    ];
                    break;
            }
        }

        return $messages;
    }

    /**
     * Clean output from Claude using config patterns
     */
    protected function cleanOutput(?string $output): string
    {
        if (empty($output)) {
            $errorMessage = config('ai.global.error_messages.empty_response', 'Error: Claude did not provide an answer.');
            return "response_from_model\n{$errorMessage}";
        }

        $cleanOutput = trim($output);

        // Apply cleanup patterns from config
        $cleanupPattern = config('ai.engines.claude.cleanup.role_prefixes', '/^(Assistant|Claude):\s*/i');
        $cleanOutput = preg_replace($cleanupPattern, '', $cleanOutput);

        if (empty($cleanOutput)) {
            $errorMessage = config('ai.global.error_messages.empty_response', 'Error: Claude returned an empty response.');
            return "response_from_model\n{$errorMessage}";
        }

        return $cleanOutput;
    }

    /**
     * Set optimized settings for different modes
     */
    public function setMode(string $mode): void
    {
        // Get mode presets from config
        $modePresets = config('ai.engines.claude.mode_presets', []);

        if (isset($modePresets[$mode])) {
            $this->config = array_merge($this->config, $modePresets[$mode]);
            return;
        }

        // Fallback to hardcoded presets
        switch ($mode) {
            case 'creative':
                $this->config = array_merge($this->config, [
                    'temperature' => 1.0,
                    'top_p' => 0.95,
                    'max_tokens' => 4096
                ]);
                break;

            case 'focused':
                $this->config = array_merge($this->config, [
                    'temperature' => 0.3,
                    'top_p' => 0.8,
                    'max_tokens' => 2048
                ]);
                break;

            case 'balanced':
            default:
                $this->config = array_merge($this->config, [
                    'temperature' => 0.8,
                    'top_p' => 0.9,
                    'max_tokens' => 4096
                ]);
                break;
        }
    }

    /**
     * Get model information from config
     */
    public function getModelInfo(): array
    {
        $models = config('ai.engines.claude.models', []);
        return $models[$this->model] ?? [];
    }

    /**
     * Get maximum tokens for current model
     */
    public function getMaxTokens(): int
    {
        $modelInfo = $this->getModelInfo();
        return $modelInfo['max_tokens'] ?? 8192;
    }

    /**
     * @inheritDoc
     */
    public function getAvailableModels(?array $config = null): array
    {
        $apiKey = $config['api_key'] ?? $this->apiKey ?? '';

        if (empty($apiKey)) {
            $this->logger->info('No Claude API key provided, using fallback models');
            return $this->getFallbackModels();
        }

        $cacheKey = 'claude_models_' . substr(md5($apiKey), 0, 8);
        $cacheLifetime = config('ai.engines.claude.models_cache_lifetime', 3600); // 1 hour

        return $this->cache->remember($cacheKey, $cacheLifetime, function () use ($apiKey) {
            try {
                $modelsEndpoint = $this->config['models_endpoint'] ?? 'https://api.anthropic.com/v1/models';

                $headers = [
                    'Content-Type' => 'application/json',
                    'x-api-key' => $apiKey,
                    'anthropic-version' => '2023-06-01'
                ];

                $timeout = config('ai.engines.claude.timeout', 30);

                $this->logger->info('Fetching Claude models from API', [
                    'endpoint' => $modelsEndpoint,
                    'api_key_prefix' => substr($apiKey, 0, 8) . '...'
                ]);

                $response = $this->http
                    ->withHeaders($headers)
                    ->timeout($timeout)
                    ->get($modelsEndpoint);

                if ($response->successful()) {
                    $data = $response->json();
                    $models = [];

                    foreach ($data['data'] ?? [] as $model) {
                        $modelId = $model['id'] ?? '';
                        if (empty($modelId)) {
                            continue;
                        }

                        $models[$modelId] = [
                            'id' => $modelId,
                            'display_name' => $model['display_name'] ?? $this->formatModelDisplayName($modelId),
                            'created_at' => $model['created_at'] ?? null,
                            'type' => $model['type'] ?? 'model',
                            'source' => 'api'
                        ];
                    }

                    if (!empty($models)) {
                        $this->logger->info('Claude models fetched successfully', [
                            'count' => count($models)
                        ]);
                        return $models;
                    }
                }

                $this->logger->warning('Failed to fetch Claude models from API', [
                    'status' => $response->status(),
                    'body' => $response->body()
                ]);

            } catch (\Exception $e) {
                $this->logger->error('Error fetching Claude models: ' . $e->getMessage(), [
                    'exception_type' => get_class($e),
                    'trace' => $e->getTraceAsString()
                ]);
            }

            // fallback to local models list if API request fails
            $fallbackModels = $this->getFallbackModels();
            foreach ($fallbackModels as $modelId => $modelInfo) {
                $fallbackModels[$modelId]['source'] = 'fallback';
            }

            $this->logger->info('Using fallback models for Claude after API failure', [
                'count' => count($fallbackModels)
            ]);
            return $fallbackModels;
        });
    }

    /**
     * Clear models cache
     *
     * @return void
     */
    public function clearModelsCache(): void
    {
        $cacheKey = 'claude_models_' . substr(md5($this->apiKey), 0, 8);
        $this->cache->forget($cacheKey);
    }

    /**
     * Format model display name
     */
    protected function formatModelDisplayName(string $modelId): string
    {
        // Convert model ID to human-readable format
        $displayName = str_replace(['-', '_'], ' ', $modelId);
        $displayName = ucwords($displayName);

        // Handle specific Claude naming conventions
        $displayName = preg_replace('/Claude (\d+)/', 'Claude $1', $displayName);
        $displayName = preg_replace('/V(\d+)/', 'v$1', $displayName);

        return $displayName;
    }

    /**
     * Categorize model by capabilities
     */
    protected function categorizeModel(string $modelId): string
    {
        if (str_contains($modelId, 'opus')) {
            return 'reasoning';
        }

        if (str_contains($modelId, 'haiku')) {
            return 'general';
        }

        if (str_contains($modelId, 'sonnet')) {
            return 'general';
        }

        return 'general';
    }

    /**
     * Check if model is recommended
     */
    protected function isRecommendedModel(string $modelId): bool
    {
        $recommendedModels = [
            'claude-3-5-sonnet-20241022',
            'claude-3-5-haiku-20241022'
        ];

        return in_array($modelId, $recommendedModels);
    }

    /**
     * Get fallback models when API is unavailable
     */
    protected function getFallbackModels(): array
    {
        return config('ai.engines.claude.models', []);
    }

    /**
     * Convert an OpenAI-compatible tools array to the Anthropic tools format.
     *
     * ToolSchemaBuilder always produces OpenAI format because it is the common
     * denominator across providers. Claude requires a different structure, so
     * the conversion happens here, close to the API call.
     *
     * OpenAI format:
     * <code>
     * [{"type":"function","function":{"name":"..","description":"..","parameters":{..}}}]
     * </code>
     *
     * Anthropic format:
     * <code>
     * [{"name":"..","description":"..","input_schema":{..}}]
     * </code>
     *
     * The "parameters" object becomes "input_schema" — both follow JSON Schema,
     * so no structural transformation of the schema itself is needed.
     *
     * @param  array $tools OpenAI-compatible tools array from ToolSchemaBuilder
     * @return array        Anthropic-compatible tools array
     */
    protected function convertToolsToAnthropicFormat(array $tools): array
    {
        $converted = [];

        foreach ($tools as $tool) {
            $fn = $tool['function'] ?? null;

            if (!$fn || empty($fn['name'])) {
                continue;
            }

            $converted[] = [
                'name'         => $fn['name'],
                'description'  => $fn['description'] ?? '',
                'input_schema' => $fn['parameters'] ?? [
                    'type'       => 'object',
                    'properties' => [],
                ],
            ];
        }

        return $converted;
    }

}
