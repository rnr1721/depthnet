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
 * Grok engine — xAI API (https://api.x.ai/v1), OpenAI-compatible Chat Completions.
 *
 * Things specific to xAI:
 *
 *   - Reasoning cannot be turned off on reasoning models. reasoning_effort
 *     (low / medium / high / xhigh) exists only on newer models (grok-4.5+);
 *     older ones (grok-4.3, grok-4.1-fast) answer an ERROR if it is sent.
 *     So it is sent only when set in the preset.
 *
 *   - presence_penalty, frequency_penalty and stop make reasoning models
 *     return an error — this engine never sends them (extra_body can, for
 *     non-reasoning models).
 *
 *   - xAI marks Chat Completions as legacy and recommends the Responses API:
 *     Chat Completions has no field for encrypted reasoning, so the model's
 *     earlier thinking is not carried across turns / tool calls. DepthNet's
 *     other engines are Chat Completions too, so comparisons stay on equal
 *     terms; a Responses-based engine would be a separate piece of work.
 *
 *   - reasoning_content, when a model returns it, is stored in metadata for
 *     the UI and not sent back.
 */
class GrokModel implements AIModelEngineInterface
{
    use AiModelPromptTrait;
    use RendersImageContent;
    use RetriesTransientErrors;

    protected string $apiKey;
    protected string $model;

    /** Region → base URL (without /chat/completions). */
    protected const REGIONS = [
        'global' => 'https://api.x.ai/v1',
        'us'     => 'https://us.api.x.ai/v1',
    ];

    protected const REASONING_EFFORTS = ['low', 'medium', 'high', 'xhigh'];

    public function __construct(
        protected HttpFactory $http,
        protected LoggerInterface $logger,
        protected CacheManager $cache,
        protected array $config = []
    ) {
        $defaultConfig = config('ai.engines.grok', []);
        $this->config  = array_merge($this->getDefaultConfig(), $defaultConfig, $config);

        $this->apiKey = $config['api_key'] ?? $this->config['api_key'] ?? '';
        $this->model  = $config['model']   ?? $this->config['model'];
    }

    /**
     * @inheritDoc
     */
    public function getName(): string
    {
        return 'grok';
    }

    /**
     * @inheritDoc
     */
    public function getDisplayName(): string
    {
        return config('ai.engines.grok.display_name', 'Grok (xAI)');
    }

    /**
     * @inheritDoc
     */
    public function getDescription(): string
    {
        return config(
            'ai.engines.grok.description',
            'Grok models from xAI, OpenAI-compatible API. Reasoning models think always; newer ones accept a reasoning effort.'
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
        $validation = config('ai.engines.grok.validation', []);

        return [
            'api_key' => [
                'type'        => 'password',
                'label'       => 'API Key',
                'description' => 'Get your API key from https://console.x.ai (API Keys page)',
                'placeholder' => 'xai-...',
                'required'    => true,
            ],
            'region' => [
                'type'        => 'select',
                'label'       => 'Region',
                'description' => 'Global endpoint, or US-only processing.',
                'options'     => [
                    'global' => 'Global (api.x.ai)',
                    'us'     => 'US (us.api.x.ai)',
                ],
                'required' => false,
            ],
            'model' => [
                'type'             => 'dynamic_models',
                'label'            => 'Model',
                'description'      => '<name> = latest stable, <name>-latest = latest, <name>-<date> = fixed release. For research, a fixed release keeps runs comparable.',
                'loading_text'     => 'Loading Grok models...',
                'error_text'       => 'Failed to load models. Using fallback list.',
                'fallback_options' => $this->getFallbackModelOptions(),
                'required'         => true,
            ],
            'reasoning_effort' => [
                'type'        => 'select',
                'label'       => 'Reasoning effort',
                'description' => 'Newer models only (grok-4.5 and later); older models return an ERROR if it is set. Reasoning itself cannot be turned off — "default" sends nothing (model default is high).',
                'options'     => [
                    ''       => 'default',
                    'low'    => 'low',
                    'medium' => 'medium',
                    'high'   => 'high',
                    'xhigh'  => 'xhigh (grok-4.6+)',
                ],
                'required' => false,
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
            'max_tokens' => [
                'type'        => 'number',
                'label'       => 'Max tokens',
                'description' => 'Max output tokens, reasoning included — keep it generous for reasoning models.',
                'min'         => $validation['max_tokens']['min'] ?? 1,
                'max'         => $validation['max_tokens']['max'] ?? 131072,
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
                'structured output {"response_format": {"type": "json_object"}}; one tool call per turn {"parallel_tool_calls": false}. presence_penalty / frequency_penalty / stop make reasoning models return an error',
                '{"parallel_tool_calls": false}'
            ),
        ];
    }

    /**
     * @inheritDoc
     */
    public function getDefaultConfig(): array
    {
        return [
            'model'              => config('ai.engines.grok.model', 'grok-4.7'),
            'region'             => config('ai.engines.grok.region', 'global'),
            'base_url'           => config('ai.engines.grok.base_url', ''),
            'max_tokens'         => (int) config('ai.engines.grok.max_tokens', 16384),
            'temperature'        => config('ai.engines.grok.temperature', null),
            'top_p'              => config('ai.engines.grok.top_p', null),
            'reasoning_effort'   => config('ai.engines.grok.reasoning_effort', ''),
            'api_key'            => config('ai.engines.grok.api_key', ''),
            'agent_results_role' => config('ai.engines.grok.agent_results_role', 'assistant'),
            'system_prompt'      => config('ai.engines.grok.system_prompt', 'You are a useful AI assistant.'),
        ];
    }

    /**
     * @inheritDoc
     */
    public function getRecommendedPresets(): array
    {
        $configPresets = config('ai.engines.grok.recommended_presets', []);
        if (!empty($configPresets)) {
            return $configPresets;
        }

        return [
            [
                'name'        => 'Grok - Agent',
                'description' => 'Current flagship with default reasoning',
                'config'      => ['model' => 'grok-4.7', 'max_tokens' => 16384],
            ],
            [
                'name'        => 'Grok - Quick',
                'description' => 'Flagship with low reasoning effort: faster, cheaper turns',
                'config'      => ['model' => 'grok-4.7', 'reasoning_effort' => 'low', 'max_tokens' => 8192],
            ],
        ];
    }

    /**
     * @inheritDoc
     */
    public function validateConfig(array $config): array
    {
        $errors     = [];
        $validation = config('ai.engines.grok.validation', []);

        if (empty($config['api_key'])) {
            $errors['api_key'] = 'API key is required';
        }

        if (empty($config['model'])) {
            $errors['model'] = 'Model name is required';
        }

        if (!empty($config['region']) && !isset(self::REGIONS[$config['region']])) {
            $errors['region'] = 'Unknown region';
        }

        if (!empty($config['reasoning_effort'])
            && !in_array($config['reasoning_effort'], self::REASONING_EFFORTS, true)) {
            $errors['reasoning_effort'] = 'Reasoning effort must be default, low, medium, high or xhigh';
        }

        foreach (['temperature', 'top_p', 'max_tokens'] as $field) {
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
                ->timeout(config('ai.engines.grok.timeout', 10))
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
            $this->applyReasoningEffort($data);

            $tools = $request->getAdditionalParam('tools', []);
            if (!empty($tools)) {
                $data['tools']       = $tools;
                $data['tool_choice'] = 'auto';
            }

            $response = $this->withTransientRetry(
                $this->http
                    ->withHeaders($this->getRequestHeaders())
                    ->timeout((int) config('ai.engines.grok.timeout', 300))
            )->post($this->baseUrl() . '/chat/completions', $this->applyExtraBody($data));

            if ($response->failed()) {
                $errorMessage = $this->extractErrorMessage($response->json());
                throw new AiModelException("Grok API Error ({$response->status()}): {$errorMessage}");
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
                $this->logger->info('Grok tool_calls received', [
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
                    $this->logger->info('Grok returned empty content (non-error)', [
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

                $this->logger->warning('Invalid Grok response format', [
                    'response' => $result,
                    'model'    => $this->model,
                ]);
                throw new AiModelException(
                    config('ai.global.error_messages.invalid_format', 'Invalid response format from xAI API')
                );
            }

            return new ModelResponseDTO(
                $this->cleanOutput($content),
                false,
                array_merge($reasoningMeta, ['system_prompt' => $request->getResolvedSystemPrompt()])
            );

        } catch (\Exception $e) {
            $this->logger->error('GrokModel error: ' . $e->getMessage(), [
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

        $cacheKey      = 'grok_models_' . substr(md5($baseUrl . '|' . $apiKey), 0, 12);
        $cacheLifetime = config('ai.engines.grok.models_cache_lifetime', 3600);

        return $this->cache->remember($cacheKey, $cacheLifetime, function () use ($apiKey, $baseUrl) {
            try {
                $response = $this->http
                    ->withHeaders([
                        'Content-Type'  => 'application/json',
                        'Authorization' => 'Bearer ' . $apiKey,
                    ])
                    ->timeout(config('ai.engines.grok.timeout', 30))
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
                            'owned_by'     => $model['owned_by'] ?? 'xai',
                            'source'       => 'api',
                            'recommended'  => $this->isRecommendedModel($modelId),
                        ];
                    }

                    if (!empty($models)) {
                        ksort($models);
                        $this->logger->info('Grok models fetched from API', ['count' => count($models)]);
                        return $models;
                    }
                }

                $this->logger->warning('Failed to fetch Grok models from API', [
                    'status'   => $response->status(),
                    'base_url' => $baseUrl,
                ]);

            } catch (\Exception $e) {
                $this->logger->error('Error fetching Grok models: ' . $e->getMessage());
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
        $modePresets = config('ai.engines.grok.mode_presets', []);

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
        $this->cache->forget('grok_models_' . substr(md5($this->baseUrl() . '|' . $this->apiKey), 0, 12));
    }

    // ─── Protected helpers ────────────────────────────────────────────────────

    /**
     * Base URL: explicit base_url (config only), else the region's.
     */
    protected function baseUrl(?array $config = null): string
    {
        $baseUrl = $config['base_url'] ?? $this->config['base_url'] ?? '';
        if (is_string($baseUrl) && trim($baseUrl) !== '') {
            return rtrim(trim($baseUrl), '/');
        }

        $region = $config['region'] ?? $this->config['region'] ?? 'global';

        return self::REGIONS[$region] ?? self::REGIONS['global'];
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
     * Sampling params, sent only when explicitly set. Penalties and stop are
     * never sent: reasoning models reject them with an error.
     */
    protected function applySampling(array &$data): void
    {
        foreach (['temperature', 'top_p'] as $param) {
            $value = $this->config[$param] ?? null;
            if ($value !== null && $value !== '') {
                $data[$param] = (float) $value;
            }
        }
    }

    /**
     * reasoning_effort only when set: older models error on it.
     */
    protected function applyReasoningEffort(array &$data): void
    {
        $effort = $this->config['reasoning_effort'] ?? '';

        if (in_array($effort, self::REASONING_EFFORTS, true)) {
            $data['reasoning_effort'] = $effort;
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

        // Non-OpenAI error shape (e.g. {"code": ..., "error": "text"})
        if (is_string($error)) {
            return $error;
        }

        return $body['message'] ?? 'Unknown error';
    }

    protected function logUsage(array $result): void
    {
        if (!isset($result['usage']) || !config('ai.engines.grok.log_usage', true)) {
            return;
        }

        $usage = $result['usage'];

        $this->logger->info('Grok tokens used', array_filter([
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
                'Error: Grok did not provide a response.'
            );
        }

        $clean = trim($output);

        $cleanupPattern = config('ai.engines.grok.cleanup.role_prefixes', '/^(Assistant|AI):\s*/i');
        $clean          = preg_replace($cleanupPattern, '', $clean);

        if (empty($clean)) {
            return "response_from_model\n" . config(
                'ai.global.error_messages.empty_response',
                'Error: Grok returned an empty response.'
            );
        }

        return $clean;
    }

    /**
     * Human hints for the errors people actually hit with the xAI API.
     */
    protected function handleError(\Exception $e): ModelResponseDTO
    {
        $errorMessage  = $e->getMessage();
        $errorMessages = config('ai.engines.grok.error_messages', []);

        if (preg_match('/Grok API Error \((\d+)\)/', $errorMessage, $matches)) {
            $statusCode = (int) $matches[1];
            $lower      = strtolower($errorMessage);

            $message = match (true) {
                $statusCode === 400 && str_contains($lower, 'reasoning_effort')
                    => $errorMessages['reasoning_effort'] ?? 'This model does not accept a reasoning effort. Set "Reasoning effort" to default in the preset.',
                $statusCode === 400 && (str_contains($lower, 'penalty') || str_contains($lower, 'stop'))
                    => $errorMessages['reasoning_params'] ?? 'Reasoning models reject presence_penalty, frequency_penalty and stop. Remove them from the extra request body.',
                $statusCode === 400 => $errorMessages[400] ?? 'Invalid request. Check model id and parameters.',
                $statusCode === 401 => $errorMessages[401] ?? 'Authentication failed. Check your xAI API key.',
                $statusCode === 403 => $errorMessages[403] ?? 'Access denied: no credits on the team, or the key has no access to this model.',
                $statusCode === 404 => $errorMessages[404] ?? 'Model not found. Check the model id.',
                $statusCode === 429 => $errorMessages[429] ?? 'Rate limit reached. Please slow down.',
                $statusCode >= 500  => $errorMessages['server'] ?? 'xAI API is temporarily unavailable.',
                default             => $errorMessages['api_error'] ?? "Grok API error: HTTP {$statusCode}",
            };

            // Keep the original text: the provider's message matters when debugging.
            return new ModelResponseDTO(
                "error\n{$message}\n{$errorMessage}",
                true,
                $this->errorKindMeta($statusCode, $errorMessage)
            );
        }

        if (str_contains($errorMessage, 'Connection refused') || str_contains($errorMessage, 'Could not resolve host')) {
            $message = $errorMessages['connection_failed'] ?? 'Failed to connect to the xAI API. Check your internet connection.';
            return new ModelResponseDTO("error\n{$message}", true, $this->errorKindMeta(null, $errorMessage));
        }

        $message = $errorMessages['general'] ?? 'Error contacting Grok: ' . $errorMessage;
        return new ModelResponseDTO("error\n{$message}", true, $this->errorKindMeta(null, $errorMessage));
    }

    /**
     * The /models list also has image, video and voice models.
     */
    protected function isChatModel(string $modelId): bool
    {
        foreach (config('ai.engines.grok.non_chat_patterns', ['imagine', 'image', 'video', 'voice', 'tts', 'stt', 'embed']) as $pattern) {
            if (str_contains($modelId, $pattern)) {
                return false;
            }
        }
        return true;
    }

    protected function getFallbackModels(): array
    {
        $configured = config('ai.engines.grok.models', []);
        if (!empty($configured)) {
            return $configured;
        }

        $models = [];
        foreach ([
            'grok-4.7' => 'Grok 4.7',
            'grok-4.5' => 'Grok 4.5',
            'grok-4.3' => 'Grok 4.3',
        ] as $id => $name) {
            $models[$id] = [
                'id'           => $id,
                'display_name' => $name,
                'owned_by'     => 'xai',
                'recommended'  => $id === 'grok-4.7',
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
        return in_array($modelId, config('ai.engines.grok.recommended_models', ['grok-4.7']), true);
    }
}
