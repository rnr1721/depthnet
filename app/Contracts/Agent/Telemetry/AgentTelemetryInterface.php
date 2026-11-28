<?php

namespace App\Contracts\Agent\Telemetry;

/**
 * Export of agent activity to an external observability backend.
 *
 * Fed ONLY by AgentStatusService — the same phase events that drive the chat
 * status bar. DepthNet itself never talks to a backend directly; the
 * implementation speaks a standard protocol (OTLP), and where the data goes is
 * up to whoever runs DepthNet (Grafana, Jaeger, Phoenix, Langfuse, a Collector
 * writing files for analysis…).
 *
 * Default implementation is a no-op. Implementations must never throw.
 *
 * What is exported: structure, timing, token counts, outcomes, errors.
 * What is NOT exported: prompt/response text, memory contents, user messages.
 */
interface AgentTelemetryInterface
{
    public function cycleStarted(int $presetId): void;

    /** Attributes known after the preset is loaded (name etc.). */
    public function cycleAttributes(array $attributes): void;

    /** $outcome: waiting | sleeping | retrying | error */
    public function cycleEnded(string $outcome, array $extra, int $durationMs): void;

    public function phaseStarted(string $phase, ?string $label, int $depth): void;

    public function phaseEnded(int $durationMs, ?\Throwable $error = null): void;

    /** Label of the innermost running phase changed (e.g. RAG cache path). */
    public function phaseLabel(string $label): void;

    /**
     * One model call finished; attached to the innermost running phase.
     *
     * @param array{input?: int, output?: int, reasoning?: int, cache_read?: int} $tokens
     */
    public function modelUsage(string $provider, ?string $model, array $tokens): void;

    /** Point-in-time event on the current phase (http.retry, …). */
    public function event(string $name, array $attributes = []): void;

    /** Push buffered data out (end of cycle; long-running queue workers). */
    public function flush(): void;
}
