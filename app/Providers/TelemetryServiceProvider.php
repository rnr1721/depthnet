<?php

namespace App\Providers;

use App\Contracts\Agent\Telemetry\AgentTelemetryInterface;
use App\Services\Agent\Telemetry\NullAgentTelemetry;
use App\Services\Agent\Telemetry\OtelAgentTelemetry;
use Illuminate\Support\ServiceProvider;
use Psr\Log\LoggerInterface;

/**
 * Binds AgentTelemetryInterface: OTLP exporter when configured, no-op otherwise.
 *
 * Providers are built AFTER Laravel has loaded .env (lazily, on first use), so
 * the standard OTEL_* variables work from .env. The SDK's own autoload
 * (OTEL_PHP_AUTOLOAD_ENABLED) runs before .env and would miss them.
 *
 * Register in bootstrap/providers.php:  App\Providers\TelemetryServiceProvider::class
 */
class TelemetryServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(AgentTelemetryInterface::class, function ($app) {
            $logger = $app->make(LoggerInterface::class);

            $this->exportOtelEnv();

            if (!$this->shouldEnable()) {
                return new NullAgentTelemetry();
            }

            try {
                // The SDK reads OTEL_* from getenv()/$_SERVER — Laravel puts .env there.
                if (empty($_SERVER['OTEL_SERVICE_NAME']) && !getenv('OTEL_SERVICE_NAME')) {
                    $_SERVER['OTEL_SERVICE_NAME'] = (string) config('telemetry.service_name', 'depthnet');
                }

                $meterProvider  = (new \OpenTelemetry\SDK\Metrics\MeterProviderFactory())->create();
                $tracerProvider = (new \OpenTelemetry\SDK\Trace\TracerProviderFactory())->create($meterProvider);

                // Last chance to export on shutdown (web requests, worker stop).
                $this->app->terminating(function () use ($tracerProvider, $meterProvider) {
                    try {
                        $tracerProvider->forceFlush();
                        $meterProvider->forceFlush();
                    } catch (\Throwable) {
                    }
                });

                $logger->info('Agent telemetry: OTLP export enabled', [
                    'endpoint' => $_SERVER['OTEL_EXPORTER_OTLP_ENDPOINT'] ?? getenv('OTEL_EXPORTER_OTLP_ENDPOINT') ?: null,
                ]);

                return new OtelAgentTelemetry($tracerProvider, $meterProvider, $logger);
            } catch (\Throwable $e) {
                // Misconfiguration must never take the agent down.
                $logger->warning('Agent telemetry: OTLP setup failed, running without telemetry — ' . $e->getMessage());
                return new NullAgentTelemetry();
            }
        });
    }

    /**
     * Hand OTEL_* values from config (survives config:cache) to the SDK, which
     * reads getenv()/$_SERVER. Real environment variables keep priority.
     */
    private function exportOtelEnv(): void
    {
        foreach ((array) config('telemetry.otel_env', []) as $name => $value) {
            if ($value === null || $value === '') {
                continue;
            }
            if (empty($_SERVER[$name]) && getenv($name) === false) {
                $_SERVER[$name] = (string) $value;
            }
        }
    }

    private function shouldEnable(): bool
    {
        if (!class_exists(\OpenTelemetry\SDK\Trace\TracerProviderFactory::class)
            || !class_exists(\OpenTelemetry\SDK\Metrics\MeterProviderFactory::class)) {
            return false;
        }

        $disabled = $_SERVER['OTEL_SDK_DISABLED'] ?? getenv('OTEL_SDK_DISABLED');
        if (filter_var($disabled, FILTER_VALIDATE_BOOLEAN)) {
            return false;
        }

        $explicit = config('telemetry.enabled');
        if ($explicit !== null && $explicit !== '') {
            return filter_var($explicit, FILTER_VALIDATE_BOOLEAN);
        }

        $endpoint = $_SERVER['OTEL_EXPORTER_OTLP_ENDPOINT'] ?? getenv('OTEL_EXPORTER_OTLP_ENDPOINT');
        $tracesEndpoint = $_SERVER['OTEL_EXPORTER_OTLP_TRACES_ENDPOINT'] ?? getenv('OTEL_EXPORTER_OTLP_TRACES_ENDPOINT');

        return !empty($endpoint) || !empty($tracesEndpoint);
    }
}
