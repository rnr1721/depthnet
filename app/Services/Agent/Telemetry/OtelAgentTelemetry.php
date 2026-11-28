<?php

namespace App\Services\Agent\Telemetry;

use App\Contracts\Agent\Telemetry\AgentTelemetryInterface;
use OpenTelemetry\API\Metrics\CounterInterface;
use OpenTelemetry\API\Metrics\HistogramInterface;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\API\Trace\TracerInterface;
use OpenTelemetry\Context\Context;
use OpenTelemetry\SDK\Metrics\MeterProviderInterface;
use OpenTelemetry\SDK\Trace\TracerProviderInterface;
use Psr\Log\LoggerInterface;

/**
 * OTLP export of agent cycles: traces + metrics.
 *
 * Traces (one per cycle):
 *   invoke_agent {preset}                 root, INTERNAL
 *     depthnet.prepare / context / act …  one span per status phase, any depth
 *       depthnet.rag / rag_query / voice  model-call phases get gen_ai.* usage
 *       chat {model}                      the main generation span is renamed
 *       execute_tool {plugin}             one span per executed command
 *
 * Metrics:
 *   depthnet.agent.cycle.duration   histogram, s       {depthnet.preset, depthnet.outcome}
 *   depthnet.agent.phase.duration   histogram, s       {depthnet.preset, depthnet.phase}  (top 2 levels)
 *   gen_ai.client.token.usage       histogram, {token} {gen_ai.token.type, gen_ai.request.model,
 *                                                       gen_ai.provider.name, depthnet.preset, depthnet.phase}
 *   depthnet.http.retries           counter            {gen_ai.provider.name, depthnet.reason}
 *
 * GenAI semantic conventions are still "Development" status upstream and get
 * renamed between versions. All gen_ai.* names live in the constants below —
 * one place to update.
 *
 * Content (prompts, responses, memory) is never exported.
 */
final class OtelAgentTelemetry implements AgentTelemetryInterface
{
    // ── GenAI semantic convention names (Development status upstream) ──
    private const GEN_AI_OPERATION     = 'gen_ai.operation.name';
    private const GEN_AI_PROVIDER      = 'gen_ai.provider.name';
    private const GEN_AI_REQUEST_MODEL = 'gen_ai.request.model';
    private const GEN_AI_AGENT_NAME    = 'gen_ai.agent.name';
    private const GEN_AI_AGENT_ID      = 'gen_ai.agent.id';
    private const GEN_AI_TOOL_NAME     = 'gen_ai.tool.name';
    private const GEN_AI_TOKEN_TYPE    = 'gen_ai.token.type';
    private const GEN_AI_USAGE_IN      = 'gen_ai.usage.input_tokens';
    private const GEN_AI_USAGE_OUT     = 'gen_ai.usage.output_tokens';
    private const GEN_AI_USAGE_REASON  = 'gen_ai.usage.reasoning.output_tokens';
    private const GEN_AI_USAGE_CACHE   = 'gen_ai.usage.cache_read.input_tokens';

    /** Phases whose span is "a model call" for naming purposes. */
    private const MAIN_GENERATION_PHASE = 'generate';

    /** Only these levels feed the phase-duration metric (keeps cardinality sane). */
    private const PHASE_METRIC_DEPTH = 2;

    private ?SpanInterface $cycleSpan = null;
    private ?string $presetLabel = null;
    /** @var array{input: int, output: int} */
    private array $cycleTokens = ['input' => 0, 'output' => 0];

    /** @var list<array{span: SpanInterface, phase: string, label: ?string, depth: int, tokens: array<string, int>}> */
    private array $stack = [];

    private readonly HistogramInterface $cycleDuration;
    private readonly HistogramInterface $phaseDuration;
    private readonly HistogramInterface $tokenUsage;
    private readonly CounterInterface $httpRetries;

    public function __construct(
        private readonly TracerProviderInterface $tracerProvider,
        private readonly MeterProviderInterface $meterProvider,
        private readonly LoggerInterface $logger,
    ) {
        $meter = $this->meterProvider->getMeter('depthnet.agent');

        $this->cycleDuration = $meter->createHistogram(
            'depthnet.agent.cycle.duration', 's', 'Duration of one agent thinking cycle',
            ['ExplicitBucketBoundaries' => [1, 2, 5, 10, 20, 30, 60, 120, 300, 600, 1200]]
        );
        $this->phaseDuration = $meter->createHistogram(
            'depthnet.agent.phase.duration', 's', 'Duration of a cycle phase (context, rag, generate, tools…)',
            ['ExplicitBucketBoundaries' => [0.05, 0.1, 0.25, 0.5, 1, 2, 5, 10, 20, 60, 120, 300]]
        );
        // Bucket advice from the GenAI conventions for token usage
        $this->tokenUsage = $meter->createHistogram(
            'gen_ai.client.token.usage', '{token}', 'Tokens used per model call',
            ['ExplicitBucketBoundaries' => [1, 4, 16, 64, 256, 1024, 4096, 16384, 65536, 262144, 1048576]]
        );
        $this->httpRetries = $meter->createCounter(
            'depthnet.http.retries', '{retry}', 'HTTP-level retries of model calls (network, 429, 5xx)'
        );
    }

    private function tracer(): TracerInterface
    {
        return $this->tracerProvider->getTracer('depthnet.agent');
    }

    // ── Cycle ───────────────────────────────────────────────────────────────

    public function cycleStarted(int $presetId): void
    {
        $this->safe(function () use ($presetId) {
            // A previous cycle in this worker died without endCycle: close it.
            if ($this->cycleSpan) {
                $this->cycleEnded('error', ['error' => 'cycle abandoned'], 0);
            }

            $this->presetLabel = (string) $presetId;
            $this->cycleTokens = ['input' => 0, 'output' => 0];
            $this->stack       = [];
            $this->cycleSpan   = $this->tracer()
                ->spanBuilder('invoke_agent')
                ->setSpanKind(SpanKind::KIND_INTERNAL)
                // Each cycle is its own trace: never inherit a stale context.
                ->setParent(Context::getRoot())
                ->setAttribute(self::GEN_AI_OPERATION, 'invoke_agent')
                ->setAttribute(self::GEN_AI_AGENT_ID, (string) $presetId)
                ->startSpan();
        });
    }

    public function cycleAttributes(array $attributes): void
    {
        $this->safe(function () use ($attributes) {
            if (!$this->cycleSpan) {
                return;
            }
            if (!empty($attributes['preset_name'])) {
                $this->presetLabel = (string) $attributes['preset_name'];
                $this->cycleSpan->updateName('invoke_agent ' . $this->presetLabel);
                $this->cycleSpan->setAttribute(self::GEN_AI_AGENT_NAME, $this->presetLabel);
            }
            foreach ($attributes as $key => $value) {
                if ($key !== 'preset_name' && is_scalar($value)) {
                    $this->cycleSpan->setAttribute('depthnet.' . $key, $value);
                }
            }
        });
    }

    public function cycleEnded(string $outcome, array $extra, int $durationMs): void
    {
        $this->safe(function () use ($outcome, $extra, $durationMs) {
            while ($this->stack) {
                $this->phaseEnded(0);
            }
            if (!$this->cycleSpan) {
                return;
            }

            $span = $this->cycleSpan;
            $span->setAttribute('depthnet.outcome', $outcome);
            $span->setAttribute(self::GEN_AI_USAGE_IN, $this->cycleTokens['input']);
            $span->setAttribute(self::GEN_AI_USAGE_OUT, $this->cycleTokens['output']);
            foreach (['attempt', 'max_attempts', 'kind'] as $key) {
                if (isset($extra[$key]) && is_scalar($extra[$key])) {
                    $span->setAttribute('depthnet.retry.' . $key, $extra[$key]);
                }
            }
            if (in_array($outcome, ['error', 'retrying'], true)) {
                $span->setStatus(StatusCode::STATUS_ERROR, mb_strimwidth((string) ($extra['error'] ?? $outcome), 0, 300, '…'));
            }
            $span->end();

            $this->cycleDuration->record($durationMs / 1000, [
                'depthnet.preset'  => $this->presetLabel,
                'depthnet.outcome' => $outcome,
            ]);

            $this->cycleSpan = null;
        });

        $this->flush();
    }

    // ── Phases ──────────────────────────────────────────────────────────────

    public function phaseStarted(string $phase, ?string $label, int $depth): void
    {
        $this->safe(function () use ($phase, $label, $depth) {
            if (!$this->cycleSpan) {
                return;
            }

            $parent = $this->stack ? end($this->stack)['span'] : $this->cycleSpan;
            $isTool = $phase === 'tool';

            $builder = $this->tracer()
                ->spanBuilder($isTool && $label ? "execute_tool {$label}" : "depthnet.{$phase}")
                ->setSpanKind(SpanKind::KIND_INTERNAL)
                ->setParent($parent->storeInContext(Context::getRoot()))
                ->setAttribute('depthnet.phase', $phase);

            if ($isTool) {
                $builder->setAttribute(self::GEN_AI_OPERATION, 'execute_tool');
                if ($label) {
                    $builder->setAttribute(self::GEN_AI_TOOL_NAME, $label);
                }
            } elseif ($label !== null) {
                $builder->setAttribute('depthnet.label', $label);
            }

            $this->stack[] = [
                'span'   => $builder->startSpan(),
                'phase'  => $phase,
                'label'  => $label,
                'depth'  => $depth,
                'tokens' => ['input' => 0, 'output' => 0, 'reasoning' => 0, 'cache_read' => 0],
            ];
        });
    }

    public function phaseEnded(int $durationMs, ?\Throwable $error = null): void
    {
        $this->safe(function () use ($durationMs, $error) {
            $entry = array_pop($this->stack);
            if (!$entry) {
                return;
            }

            if ($error) {
                $entry['span']->recordException($error);
                $entry['span']->setStatus(StatusCode::STATUS_ERROR, mb_strimwidth($error->getMessage(), 0, 300, '…'));
            }
            $entry['span']->end();

            if ($entry['depth'] <= self::PHASE_METRIC_DEPTH && $durationMs >= 0) {
                $this->phaseDuration->record($durationMs / 1000, [
                    'depthnet.preset' => $this->presetLabel,
                    'depthnet.phase'  => $entry['phase'],
                ]);
            }
        });
    }

    public function phaseLabel(string $label): void
    {
        $this->safe(function () use ($label) {
            if ($this->stack) {
                $i = array_key_last($this->stack);
                $this->stack[$i]['label'] = $label;
                $this->stack[$i]['span']->setAttribute('depthnet.label', $label);
            }
        });
    }

    // ── Model usage / events ────────────────────────────────────────────────

    public function modelUsage(string $provider, ?string $model, array $tokens): void
    {
        $this->safe(function () use ($provider, $model, $tokens) {
            $in  = (int) ($tokens['input'] ?? 0);
            $out = (int) ($tokens['output'] ?? 0);

            $this->cycleTokens['input']  += $in;
            $this->cycleTokens['output'] += $out;

            $phase = 'none';
            if ($this->stack) {
                $i     = array_key_last($this->stack);
                $entry = &$this->stack[$i];
                $phase = $entry['phase'];

                foreach (['input', 'output', 'reasoning', 'cache_read'] as $k) {
                    $entry['tokens'][$k] += (int) ($tokens[$k] ?? 0);
                }

                $span = $entry['span'];
                $span->setAttribute(self::GEN_AI_OPERATION, 'chat');
                $span->setAttribute(self::GEN_AI_PROVIDER, $provider);
                if ($model) {
                    $span->setAttribute(self::GEN_AI_REQUEST_MODEL, $model);
                }
                $span->setAttribute(self::GEN_AI_USAGE_IN, $entry['tokens']['input']);
                $span->setAttribute(self::GEN_AI_USAGE_OUT, $entry['tokens']['output']);
                if ($entry['tokens']['reasoning'] > 0) {
                    $span->setAttribute(self::GEN_AI_USAGE_REASON, $entry['tokens']['reasoning']);
                }
                if ($entry['tokens']['cache_read'] > 0) {
                    $span->setAttribute(self::GEN_AI_USAGE_CACHE, $entry['tokens']['cache_read']);
                }
                // Conventional name for the main inference span
                if ($phase === self::MAIN_GENERATION_PHASE && $model) {
                    $span->updateName("chat {$model}");
                }
                unset($entry);
            }

            $attrs = [
                self::GEN_AI_OPERATION     => 'chat',
                self::GEN_AI_PROVIDER      => $provider,
                self::GEN_AI_REQUEST_MODEL => $model ?? 'unknown',
                'depthnet.preset'          => $this->presetLabel ?? 'none',
                'depthnet.phase'           => $phase,
            ];
            if ($in > 0) {
                $this->tokenUsage->record($in, $attrs + [self::GEN_AI_TOKEN_TYPE => 'input']);
            }
            if ($out > 0) {
                $this->tokenUsage->record($out, $attrs + [self::GEN_AI_TOKEN_TYPE => 'output']);
            }
        });
    }

    public function event(string $name, array $attributes = []): void
    {
        $this->safe(function () use ($name, $attributes) {
            $span = $this->stack ? end($this->stack)['span'] : $this->cycleSpan;
            $span?->addEvent($name, array_filter($attributes, 'is_scalar'));

            if ($name === 'http.retry') {
                $this->httpRetries->add(1, [
                    self::GEN_AI_PROVIDER => (string) ($attributes['provider'] ?? 'unknown'),
                    'depthnet.reason'     => (string) ($attributes['reason'] ?? 'unknown'),
                ]);
            }
        });
    }

    public function flush(): void
    {
        $this->safe(function () {
            $this->tracerProvider->forceFlush();
            $this->meterProvider->forceFlush();
        });
    }

    private function safe(callable $fn): void
    {
        try {
            $fn();
        } catch (\Throwable $e) {
            $this->logger->debug('OtelAgentTelemetry: ' . $e->getMessage());
        }
    }
}