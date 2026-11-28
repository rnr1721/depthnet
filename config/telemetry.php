<?php

/**
 * Agent telemetry (OpenTelemetry / OTLP).
 *
 * DepthNet only EMITS standard OTLP. Where it goes is your choice — any
 * OTLP-compatible backend or an OpenTelemetry Collector.
 *
 * Configuration uses the STANDARD OpenTelemetry environment variables, read
 * by the OpenTelemetry SDK itself (they work from .env too):
 *
 *   OTEL_EXPORTER_OTLP_ENDPOINT=http://localhost:4318   ← setting this turns telemetry on
 *   OTEL_EXPORTER_OTLP_PROTOCOL=http/protobuf           (default; or http/json)
 *   OTEL_SERVICE_NAME=depthnet                          (default here: depthnet)
 *   OTEL_SDK_DISABLED=true                              ← hard off switch
 *   OTEL_EXPORTER_OTLP_HEADERS=authorization=Bearer …  (hosted backends)
 *
 * Requires: composer require open-telemetry/sdk open-telemetry/exporter-otlp
 * Without these packages, or without an endpoint, telemetry is a no-op.
 */
return [
    // null = auto: on when OTEL_EXPORTER_OTLP_ENDPOINT is set
    'enabled' => env('DEPTHNET_TELEMETRY'),

    'service_name' => env('OTEL_SERVICE_NAME', 'depthnet'),

    /*
     * Standard OTEL_* variables mirrored here so they survive `php artisan
     * config:cache` (with a cached config Laravel no longer reads .env, and the
     * SDK would see nothing). Values are handed to the SDK as-is; empty = SDK default.
     */
    'otel_env' => [
        'OTEL_EXPORTER_OTLP_ENDPOINT'         => env('OTEL_EXPORTER_OTLP_ENDPOINT'),
        'OTEL_EXPORTER_OTLP_TRACES_ENDPOINT'  => env('OTEL_EXPORTER_OTLP_TRACES_ENDPOINT'),
        'OTEL_EXPORTER_OTLP_METRICS_ENDPOINT' => env('OTEL_EXPORTER_OTLP_METRICS_ENDPOINT'),
        'OTEL_EXPORTER_OTLP_PROTOCOL'         => env('OTEL_EXPORTER_OTLP_PROTOCOL'),
        'OTEL_EXPORTER_OTLP_HEADERS'          => env('OTEL_EXPORTER_OTLP_HEADERS'),
        'OTEL_EXPORTER_OTLP_TIMEOUT'          => env('OTEL_EXPORTER_OTLP_TIMEOUT'),
        'OTEL_RESOURCE_ATTRIBUTES'            => env('OTEL_RESOURCE_ATTRIBUTES'),
        'OTEL_TRACES_SAMPLER'                 => env('OTEL_TRACES_SAMPLER'),
        'OTEL_TRACES_SAMPLER_ARG'             => env('OTEL_TRACES_SAMPLER_ARG'),
        'OTEL_SDK_DISABLED'                   => env('OTEL_SDK_DISABLED'),
    ],
];
