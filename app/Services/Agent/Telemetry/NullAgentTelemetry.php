<?php

namespace App\Services\Agent\Telemetry;

use App\Contracts\Agent\Telemetry\AgentTelemetryInterface;

/**
 * Default: telemetry off. Zero cost.
 */
final class NullAgentTelemetry implements AgentTelemetryInterface
{
    public function cycleStarted(int $presetId): void
    {
    }
    public function cycleAttributes(array $attributes): void
    {
    }
    public function cycleEnded(string $outcome, array $extra, int $durationMs): void
    {
    }
    public function phaseStarted(string $phase, ?string $label, int $depth): void
    {
    }
    public function phaseEnded(int $durationMs, ?\Throwable $error = null): void
    {
    }
    public function phaseLabel(string $label): void
    {
    }
    public function modelUsage(string $provider, ?string $model, array $tokens): void
    {
    }
    public function event(string $name, array $attributes = []): void
    {
    }
    public function flush(): void
    {
    }
}
