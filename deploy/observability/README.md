# DepthNet observability (OpenTelemetry)

DepthNet emits standard **OTLP**: traces of every agent cycle and a few metrics.
Telemetry is **off** until you point it somewhere. Any OTLP-compatible backend works;
this folder is the simplest way to see the big picture on your own server.

## 1. DepthNet side

```bash
composer require open-telemetry/sdk open-telemetry/exporter-otlp
```

Register the provider in `bootstrap/providers.php`:

```php
App\Providers\TelemetryServiceProvider::class,
```

Add to `.env`:

```dotenv
OTEL_EXPORTER_OTLP_ENDPOINT=http://<server>:4318
# optional
# OTEL_SERVICE_NAME=depthnet
# OTEL_SDK_DISABLED=true          # hard off switch
```

Then `php artisan config:clear && php artisan queue:restart`.
The log shows `Agent telemetry: OTLP export enabled` when it's on.

## 2. Backend (Grafana in one container)

```bash
cd deploy/observability
docker compose up -d
```

Grafana: `http://<server>:3000`, login `admin` / `admin` (change it).
Import the dashboard: **Dashboards → New → Import → upload `depthnet-dashboard.json`**,
pick the Prometheus data source.

`grafana/otel-lgtm` is Grafana's all-in-one image for development and small setups.
For anything bigger, run your own stack — DepthNet doesn't care, it only speaks OTLP.

## What you get

**Dashboard (metrics):** cycles and their outcomes, cycle duration (median, p95),
tokens per model and preset, **which part of the cycle eats tokens and time**
(the agent's own answer vs RAG, voices, the cycle impulse), HTTP retries.

**Traces (Explore → Tempo):** every cycle as a tree —
`invoke_agent Ada` → context → rag → voice → `chat <model>` → `execute_tool shell`…
with durations, token counts, retries and errors.

```
{resource.service.name="depthnet"}                          all cycles
{resource.service.name="depthnet" && duration > 2m}         slow ones
{resource.service.name="depthnet" && status = error}        failed ones
```

## What is sent, and what is not

Sent: phase names, durations, model and provider names, token counts, preset names,
tool (plugin) names, outcomes, error messages.

**Not sent:** prompts, responses, memory, journal, user messages. Nothing that's *inside*
the conversation.

## Metric names

DepthNet emits (OTel names) → Prometheus names after OTLP translation:

| OTel | Prometheus |
|---|---|
| `depthnet.agent.cycle.duration` (s) | `depthnet_agent_cycle_duration_seconds_*` |
| `depthnet.agent.phase.duration` (s) | `depthnet_agent_phase_duration_seconds_*` |
| `gen_ai.client.token.usage` | `gen_ai_client_token_usage_*` |
| `depthnet.http.retries` | `depthnet_http_retries_total` |

If a dashboard panel shows "No data" while traces arrive, your Prometheus may translate
names differently (newer versions can keep dots). Check the real names in
**Explore → Prometheus → Metrics browser** (search `depthnet`) and adjust the queries.

The `gen_ai.*` names follow the OpenTelemetry GenAI semantic conventions, which are still
in *Development* status upstream and may be renamed in future versions. In DepthNet
they're all defined in one place: `OtelAgentTelemetry` constants.

## For research use

Need raw data instead of dashboards? Put an OpenTelemetry Collector in front and add
a `file` exporter (JSON lines) — every span with its attributes, ready for pandas.
No DepthNet changes needed.
