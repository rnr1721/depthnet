<?php

namespace App\Services\Agent\Providers\Traits;

use App\Contracts\Agent\Usage\UsageRecorderInterface;
use App\Services\Agent\Errors\TransientErrorClassifier;
use App\Services\Agent\Providers\Support\ModelCallLimit;
use App\Services\Agent\Status\TracksAgentStatus;
use Illuminate\Http\Client\PendingRequest;

/**
 * First line of defence against an unstable connection: retry the HTTP call
 * itself, inside the same cycle. Nothing above it is rebuilt — context, RAG,
 * voices, one-shot flags (memo, reflect, compact) stay as they are.
 *
 * Usage in an engine:
 *   $response = $this->withTransientRetry(
 *       $this->http->withHeaders(...)->timeout(...)
 *   )->post($url, $data);
 *
 * throw: false — after the last attempt the failed Response is returned as
 * before, so the engine's existing `$response->failed()` handling is unchanged.
 * A ConnectionException after the last attempt is still thrown (as before).
 *
 * Delays: config('ai.global.retry.delays_ms'), default [2000, 5000, 12000]
 * (3 retries, ~19s total). Empty array = retries off.
 */
trait RetriesTransientErrors
{
    use TracksAgentStatus;

    protected function withTransientRetry(PendingRequest $request): PendingRequest
    {
        // A caller-scoped budget (e.g. RAG query formulation) overrides the
        // provider's long timeout and skips retries: fail fast, let the caller
        // fall back, never hang the cycle on a stalled helper model.
        if (($budget = ModelCallLimit::current()) !== null) {
            return $request->timeout($budget)->connectTimeout(min(10, $budget));
        }

        $delays = config('ai.global.retry.delays_ms', [2000, 5000, 12000]);

        if (!is_array($delays) || $delays === []) {
            return $request;
        }

        $total   = count($delays);
        $attempt = 0;

        return $request->retry(
            $delays,
            0,
            function (\Throwable $e) use (&$attempt, $total): bool {
                if (!TransientErrorClassifier::isTransientException($e)) {
                    return false;
                }

                $attempt++;

                // Visible in the status bar: "думает · повтор 1/3 · нет сети"
                $reason = TransientErrorClassifier::reason($e);
                $this->annotateStatus('retry:' . $attempt . '/' . $total . ':' . $reason);
                $this->agentStatus()?->event('http.retry', [
                    'attempt'  => $attempt,
                    'of'       => $total,
                    'reason'   => $reason,
                    'provider' => method_exists($this, 'getName') ? $this->getName() : static::class,
                ]);

                if (property_exists($this, 'logger') && $this->logger) {
                    $this->logger->warning(static::class . ': transient error, retrying', [
                        'attempt' => $attempt,
                        'of'      => $total,
                        'error'   => $e->getMessage(),
                    ]);
                }

                return true;
            },
            throw: false,
        );
    }

    /**
     * Report token usage of a successful call (status bar timeline + telemetry
     * + the usage statistics table).
     *
     * Accepts both shapes:
     *   OpenAI-compatible: prompt_tokens, completion_tokens,
     *                      completion_tokens_details.reasoning_tokens,
     *                      prompt_tokens_details.cached_tokens | prompt_cache_hit_tokens (DeepSeek)
     *   Anthropic:         input_tokens (excludes cache!), output_tokens,
     *                      cache_read_input_tokens, cache_creation_input_tokens
     *
     * Never throws. Outside an agent cycle only the statistics table is written.
     */
    protected function reportUsage(?array $usage, ?string $model = null): void
    {
        if (!$usage) {
            return;
        }

        try {
            // null = the provider did not say; not the same as "nothing was cached"
            $cacheWrite = null;

            if (isset($usage['prompt_tokens']) || isset($usage['completion_tokens'])) {
                $cacheRead = $usage['prompt_tokens_details']['cached_tokens']
                    ?? $usage['prompt_cache_hit_tokens'] ?? null;
                $tokens = [
                    'input'      => (int) ($usage['prompt_tokens'] ?? 0),
                    'output'     => (int) ($usage['completion_tokens'] ?? 0),
                    'reasoning'  => (int) ($usage['completion_tokens_details']['reasoning_tokens'] ?? 0),
                    'cache_read' => (int) ($cacheRead ?? 0),
                ];
            } else {
                $cacheRead  = (int) ($usage['cache_read_input_tokens'] ?? 0);
                $cacheWrite = (int) ($usage['cache_creation_input_tokens'] ?? 0);
                $tokens = [
                    // Anthropic's input_tokens excludes cached parts: total input is the sum
                    'input'      => (int) ($usage['input_tokens'] ?? 0) + $cacheRead + $cacheWrite,
                    'output'     => (int) ($usage['output_tokens'] ?? 0),
                    'cache_read' => $cacheRead,
                ];
            }

            $provider = method_exists($this, 'getName') ? $this->getName() : 'unknown';
            $model  ??= property_exists($this, 'model') ? ($this->model ?? null) : null;

            $this->agentStatus()?->usage($provider, $model, $tokens);

            app(UsageRecorderInterface::class)->record(
                $provider,
                $model,
                [
                    'input'       => $tokens['input'],
                    'output'      => $tokens['output'],
                    'reasoning'   => $tokens['reasoning'] ?? 0,
                    'cache_read'  => $cacheRead !== null ? (int) $cacheRead : null,
                    'cache_write' => $cacheWrite,
                ],
                $this->requestPresetId ?? null,
                $this->reportedCost($usage),
            );
        } catch (\Throwable) {
            // usage reporting is best-effort
        }
    }

    /**
     * Price of the call in USD, for providers that return it with the usage.
     * null = the provider does not say; the price table is used instead.
     */
    protected function reportedCost(array $usage): ?float
    {
        return null;
    }

    // ── Extra request body (per-preset provider flags) ───────────────────────

    /**
     * Keys extra_body may never touch: changing them breaks message building,
     * tool_calls parsing or response handling.
     */
    protected static array $extraBodyProtectedKeys = ['messages', 'system', 'tools', 'tool_choice', 'stream'];

    /**
     * Apply the preset's extra_body to the request body, right before sending.
     *
     * extra_body is a JSON object applied as an RFC 7396 merge patch:
     *   - objects merge recursively,
     *   - arrays and scalars replace,
     *   - null removes the key  ({"temperature": null} drops a param a model rejects).
     *
     * Invalid JSON never breaks a cycle: it is logged and ignored (validateConfig
     * rejects it on save anyway). Protected keys are skipped.
     */
    protected function applyExtraBody(array $data): array
    {
        $patch = $this->decodeExtraBody($this->config['extra_body'] ?? null);

        if ($patch === null) {
            return $data;
        }

        if ($patch === false) {
            $this->logExtraBody('warning', 'extra_body is not a valid JSON object, ignored');
            return $data;
        }

        $applied = [];
        foreach (get_object_vars($patch) as $key => $value) {
            if (in_array($key, static::$extraBodyProtectedKeys, true)) {
                $this->logExtraBody('warning', "extra_body key '{$key}' is protected, skipped");
                continue;
            }

            if ($value === null) {
                unset($data[$key]);
            } else {
                $data[$key] = self::mergePatch($data[$key] ?? null, $value);
            }
            $applied[] = $key;
        }

        if ($applied) {
            $this->logExtraBody('debug', 'extra_body applied', ['keys' => $applied]);
        }

        return $data;
    }

    /**
     * Error text for validateConfig(), or null when the value is fine / empty.
     */
    protected function extraBodyError(mixed $value): ?string
    {
        $patch = $this->decodeExtraBody($value);

        if ($patch === false) {
            return 'Extra request body must be a JSON object, e.g. {"thinking": {"type": "disabled"}}';
        }

        if ($patch !== null) {
            $blocked = array_intersect(array_keys(get_object_vars($patch)), static::$extraBodyProtectedKeys);
            if ($blocked) {
                return 'These keys cannot be changed via extra request body: ' . implode(', ', $blocked);
            }
        }

        return null;
    }

    /**
     * Config field for getConfigFields().
     *
     * @param string $examples    engine-specific hints for the description
     * @param string $placeholder shown in the empty field — the most likely flag for this engine
     */
    protected function extraBodyConfigField(string $examples = '', string $placeholder = '{}'): array
    {
        return [
            'type'        => 'textarea',
            'label'       => 'Extra request body (JSON)',
            'description' => 'Advanced. A JSON object merged into the API request: objects merge, other values replace, '
                . 'null removes a key — e.g. {"temperature": null} drops a parameter the model rejects. '
                . 'For provider- and model-specific flags (thinking on/off, routing, sampling extras); '
                . 'they differ between providers, check the provider docs. '
                . ($examples !== '' ? 'Examples: ' . $examples . '. ' : '')
                . 'messages, system, tools, tool_choice and stream cannot be changed.',
            'placeholder' => $placeholder,
            'required'    => false,
            'rows'        => 4,
        ];
    }

    /**
     * null  = nothing to apply (empty),
     * false = invalid (not JSON / not an object),
     * object otherwise.
     */
    private function decodeExtraBody(mixed $value): \stdClass|false|null
    {
        if ($value === null || $value === '' || $value === []) {
            return null;
        }

        if (is_array($value)) {
            // Already decoded somewhere upstream: normalise to objects.
            $value = json_encode($value);
        }

        if (!is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            $decoded = json_decode($value, false, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return false;
        }

        return $decoded instanceof \stdClass ? $decoded : false;
    }

    /**
     * RFC 7396 merge patch of a decoded JSON value onto a PHP array value.
     */
    private static function mergePatch(mixed $target, mixed $patch): mixed
    {
        if (!$patch instanceof \stdClass) {
            return self::jsonToPhp($patch);
        }

        if (!is_array($target) || ($target !== [] && array_is_list($target))) {
            $target = [];
        }

        foreach (get_object_vars($patch) as $key => $value) {
            if ($value === null) {
                unset($target[$key]);
            } else {
                $target[$key] = self::mergePatch($target[$key] ?? null, $value);
            }
        }

        // An empty object must stay an object in the JSON sent ({} not []).
        return $target === [] ? new \stdClass() : $target;
    }

    private static function jsonToPhp(mixed $value): mixed
    {
        if ($value instanceof \stdClass) {
            $vars = get_object_vars($value);
            return $vars === [] ? new \stdClass() : array_map([self::class, 'jsonToPhp'], $vars);
        }

        if (is_array($value)) {
            return array_map([self::class, 'jsonToPhp'], $value);
        }

        return $value;
    }

    private function logExtraBody(string $level, string $message, array $context = []): void
    {
        if (property_exists($this, 'logger') && $this->logger) {
            $this->logger->{$level}(static::class . ': ' . $message, $context + [
                'model' => property_exists($this, 'model') ? ($this->model ?? null) : null,
            ]);
        }
    }

    /**
     * error_kind metadata for a failed ModelResponseDTO, so the job layer
     * knows whether to schedule a cycle retry.
     */
    protected function errorKindMeta(?int $httpStatus, string $message): array
    {
        $kind = TransientErrorClassifier::isQuotaExhausted($message)
            ? TransientErrorClassifier::KIND_FATAL
            : ($httpStatus !== null
            ? (TransientErrorClassifier::isTransientStatus($httpStatus)
                ? TransientErrorClassifier::KIND_TRANSIENT
                : TransientErrorClassifier::KIND_FATAL)
            : TransientErrorClassifier::classifyMessage($message));

        return array_filter([
            'error_kind'  => $kind,
            'http_status' => $httpStatus,
        ], fn ($v) => $v !== null);
    }
}
