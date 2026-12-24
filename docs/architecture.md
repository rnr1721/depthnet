# Architecture

## Architecture Overview

Built on modern Laravel principles with dependency injection:

- **AgentInterface**: Core AI reasoning and action execution engine
- **PluginRegistryInterface**: Extensible command system with 37 built-in plugins
- **EngineRegistryInterface**: Multi-provider AI abstraction (OpenAI, Claude, Local, Mock, Novita etc)
- **PresetRegistryInterface**: AI configuration management with dynamic settings
- **AgentJobServiceInterface**: Asynchronous thinking cycles via Laravel Queues
- **OptionsServiceInterface**: Database-backed dynamic configuration
- **SandboxManagerInterface**: Docker-based isolated execution environments
- **AgentMessageServiceInterface**: Asynchronous inter-agent message delivery with reply-to tracking
- **OrchestratorInterface**: Deterministic task dispatcher for orchestrated agent workflows
- **AgentTaskServiceInterface**: Task lifecycle management — create, complete, fail, validate, escalate
- **AgentServiceInterface**: Agent and role CRUD with structured data formatting for UI
- **ToolSchemaBuilderInterface**: Builds OpenAI-compatible tool schemas from registered plugins for `tool_calls` mode
- **SttServiceInterface / TtsServiceInterface**: Per-preset speech recognition and synthesis. Providers declare an execution mode (server or client); the optional `TranscribesAudioInterface` and `SynthesizesSpeechInterface` mark the ones the backend can actually invoke, so browser providers are configurable without pretending they can run server-side
- **InnerVoiceEnricherInterface**: Executes a single voice preset in a synthetic flat context and returns a labeled block for [[inner_voice]]
- **CyclePromptEnricherInterface**: Anti-loop impulse for cycle mode — calls cycle_prompt_preset and injects result into the input pool
- **EnricherFactoryInterface**: Factory for all enricher types; manages ordered RAG and inner voice config pipelines
- **TerminalServiceInterface**: Persistent terminal session management with prompt-synced command execution, literal text handling, and special key abstraction
- **WorkspaceTopologyServiceInterface**: Workspace mapping with pluggable project adapters (Laravel, Next.js, Go, Python, etc.), auto-detection, and persistent workspace root
- **ProjectAdapterInterface**: Language/framework-specific project detection — root markers, file icons, ignored paths, and fingerprint identification
- **AgentStatusServiceInterface**: Live cycle status — a phase stack per worker, cached snapshots for the UI, per-step token usage, retry/error state. The single hook point for observability
- **AgentTelemetryInterface**: Telemetry sink fed by the status service — a no-op by default, OpenTelemetry (OTLP) when the SDK is installed and an endpoint is configured
- **PresetAccessServiceInterface**: Central rule for which presets a user may read, write to or listen to (admins — any preset, users — the default one)
- **LogViewerServiceInterface**: Incremental, rotation-aware reading of Laravel logs for the admin log viewer

**Core Interfaces:**
- **AiAgentResponseInterface**: Unified agent response handling with handoff support
- **CommandPluginInterface**: Plugin system integration
- **PresetRegistryInterface**: AI configuration management

**Service Providers:**
- `AiServiceProvider` - Registers agents, engines, plugins, presets
- `ChatServiceProvider` - Conversation handling and export functionality
- `AppServiceProvider` - Authentication, settings, user management
- `TelemetryServiceProvider` - Agent telemetry: OpenTelemetry when available and configured, otherwise a no-op

Integrations (Telegram, Rhasspy) and capabilities (embedding, vision, speech, messenger) are configured per-preset — each agent can use its own providers, accounts and credentials, stored in isolated directories under /shared/.

<a href="screenshots/presets.png">
  <img src="screenshots/presets.png" alt="Main Interface" height="300">
</a>

## How Autonomous Reasoning Works

The core innovation is the continuous thinking loop powered by Laravel's queue system:

1. **Queue Job Initiation**: `ProcessAgentThinking` job starts thinking cycle
2. **Context Assembly**: Agent assembles an episode-aware window of recent history (whole recent episodes, an outline of older ones, a pinned task head when the current episode overflows), plus system prompt, persistent memory, RAG, current date and time etc.
3. **AI Model Processing**: Sends context to current active AI preset with some engine and waits for response (OpenAI/Claude/Novita/Fireworks/Local/Mock). In `tool_calls` mode, plugin schemas are also attached to the request.
4. **Response Analysis**: In tag mode — `CommandValidator` scans for syntax errors. In `tool_calls` mode — `ToolCallParser` maps provider tool_calls to internal commands.
5. **Command Parsing**: `CommandParser` (tag mode) or `ToolCallParser` (tool_calls mode) extracts commands
6. **Plugin Execution**: `CommandExecutor` routes commands to appropriate plugins with security controls — identical for both modes
7. **Result Integration**: Command outputs stored and integrated into context for next cycle
8. **Database Storage**: Complete message with results saved for future reference
9. **Inter-Agent Messaging**: If handoff command detected, message delivered to target preset via AgentMessageService; target processes it in a separate queue job
10. **Loop Continuation**: Next thinking cycle scheduled with configurable delay

**Key Technical Components:**
- **Agent Locking**: Prevents multiple simultaneous per-preset thinking cycles (lock TTL configurable via `AGENT_CYCLE_LOCK_TTL`)
- **Automatic Retries**: Transient provider errors are retried at the HTTP level, then by rescheduling the cycle with exponential backoff; stale scheduled retries are cancelled by token
- **Error Handling**: Malformed commands generate helpful error messages for the AI
- **Smart Parsing**: Can merge consecutive commands of same type for efficiency
- **Plugin Health**: Continuous monitoring of plugin availability and performance

**CLI Management:**
```bash
php artisan agent start 1      # Start loop for preset ID 1
php artisan agent stop 2       # Stop loop for preset ID 2
php artisan agent status       # Status of all active presets
php artisan agent status 1     # Status of specific preset
php artisan agent status 1 --json


php artisan vectormemory:embed --preset=1          # Backfill embeddings for vector memory
php artisan vectormemory:embed --preset=1 --journal # Also backfill journal entries
php artisan vectormemory:embed --all --journal --persons
php artisan vectormemory:embed --all               # All presets with embedding configured
php artisan vectormemory:embed --preset=1 --persons --dry-run
php artisan vectormemory:embed --preset=1 --journal --persons --skills --reembed-unknown  # Re-embed everything with the current model

php artisan messages:clean --dry-run               # Old messages: what the presets' cleanup settings would remove
php artisan embedding:calibrate 1                  # Measure similarity noise on real memory → relevance floor
php artisan embedding:calibrate 1 --probe="what do I know about Sergey"

php artisan depthnet:backfill-message-kind --dry-run   # Mark historical messages as input/continue/recap for the context window
php artisan depthnet:backfill-message-kind --preset=4  # One preset

php artisan agent:defrag                           # Defrag vector memory for all eligible presets
php artisan agent:defrag --preset=3                # Defrag specific preset

php artisan contract:tick                          # Tick the metabolism engine for all eligible presets
php artisan contract:tick --preset=4               # Tick a specific preset (debugging)

php artisan wake:dispatch                          # Fire any wake schedules that are due (runs every minute via scheduler)

php artisan messenger:poll                         # One pass: fetch and deliver inbound messages for all presets with inbound on
php artisan messenger:poll --loop --interval=10    # Long-running poller (supervisor) — conversational latency
php artisan messenger:poll --preset=1 -v           # One preset, verbose (debugging)
php artisan messenger:poll --reset                 # Drop the read cursor; next pass takes a fresh baseline (nothing replayed)

php artisan behavior:decay                          # Decay inactive patterns for all eligible presets
php artisan behavior:decay --preset=4               # Decay a specific preset (debugging)

```
