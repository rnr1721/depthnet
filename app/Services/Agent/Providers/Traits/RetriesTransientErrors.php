<?php

namespace App\Services\Agent\Providers\Traits;

use App\Services\Agent\Errors\TransientErrorClassifier;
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
     * Report token usage of a successful call (status bar timeline + telemetry).
     *
     * Accepts both shapes:
     *   OpenAI-compatible: prompt_tokens, completion_tokens,
     *                      completion_tokens_details.reasoning_tokens,
     *                      prompt_tokens_details.cached_tokens | prompt_cache_hit_tokens (DeepSeek)
     *   Anthropic:         input_tokens (excludes cache!), output_tokens,
     *                      cache_read_input_tokens, cache_creation_input_tokens
     *
     * Never throws; no-op outside an agent cycle.
     */
    protected function reportUsage(?array $usage, ?string $model = null): void
    {
        if (!$usage) {
            return;
        }

        try {
            if (isset($usage['prompt_tokens']) || isset($usage['completion_tokens'])) {
                $tokens = [
                    'input'      => (int) ($usage['prompt_tokens'] ?? 0),
                    'output'     => (int) ($usage['completion_tokens'] ?? 0),
                    'reasoning'  => (int) ($usage['completion_tokens_details']['reasoning_tokens'] ?? 0),
                    'cache_read' => (int) ($usage['prompt_tokens_details']['cached_tokens']
                        ?? $usage['prompt_cache_hit_tokens'] ?? 0),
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
        } catch (\Throwable) {
            // usage reporting is best-effort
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
