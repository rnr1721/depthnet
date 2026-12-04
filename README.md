# DepthNet

![PHP Version](https://img.shields.io/badge/PHP-8.2%2B-777BB4?style=flat-square&logo=php)
![Laravel](https://img.shields.io/badge/Laravel-12.0-FF2D20?style=flat-square&logo=laravel)
![License](https://img.shields.io/badge/License-MIT-green?style=flat-square)
![Status](https://img.shields.io/badge/Status-Research-blue?style=flat-square)
![AI Models](https://img.shields.io/badge/AI-OpenAI%20%7C%20Claude%20%7C%20DeepSeek%20%7C%20OpenRouter%20%7C%20Qwen%20%7C%20Grok%20%7C%20Gemini%20%7C%20NovitaAi%20%7C%20Fireworks%20%7C%20Local-purple?style=flat-square)
![MCP](https://img.shields.io/badge/MCP-Streamable%20HTTP%20%2B%20SSE%20HTTP-blue?style=flat-square)
![Vision](https://img.shields.io/badge/Vision-Native%20%7C%20Claude%20%7C%20Novita-purple?style=flat-square)
![Voice](https://img.shields.io/badge/Voice-Whisper%20%7C%20Piper%20%7C%20Browser-purple?style=flat-square)
![Messenger](https://img.shields.io/badge/Messenger-Telegram%20(MTProto)-purple?style=flat-square)
![Observability](https://img.shields.io/badge/Observability-OpenTelemetry%20(OTLP)-blue?style=flat-square&logo=opentelemetry)

**Autonomous AI Agent Platform with Orchestrated Workflows** | v1.0.0

DepthNet is a Laravel-based operating system for autonomous AI agents. It provides a modular, extensible runtime where LLM models don't just respond to prompts — they think continuously in self-directed loops, execute real code, and maintain persistent and semantic memory — including dense embedding vectors with graph-based associative retrieval across both episodic journal and semantic memory stores.

The platform supports two complementary operating paradigms:

- **Free-form mode** — presets with continuous thinking loops, handoff-based delegation, inner voice, and the full plugin ecosystem. Designed for autonomous, open-ended agents that develop their own reasoning patterns over time.
- **Orchestrated mode** — structured agents composed of a planner preset and typed roles (executor, critic, validator, etc.), coordinated by a deterministic orchestrator with task lifecycle management. Designed for reliable, observable multi-step workflows.

Both modes share the same provider abstraction, plugin system, memory infrastructure, and web interface — you choose the paradigm per use case, or combine both in the same installation.


<a href="docs/screenshots/welcome.png">
  <img src="docs/screenshots/welcome.png" alt="Main Interface" height="300">
</a>

## Technical Stack

- **PHP 8.2+**
- **Laravel 12.0**
- **InertiaJS + Vue.js**
- **SQLite** (default) / **MySQL** / **PostgreSQL**
- **Supervisor**
- **Laravel Queues**
- **Docker Sandbox Manager** - Isolated code execution environments

## Prerequisites

- PHP 8.2+
- Composer
- Node.js and npm
- **Supervisor**
- MySQL/PostgreSQL database (optional, SQLite works out of the box)

⚠️ **Without Supervisor, agents won't be able to "think" autonomously!**

## Quick Installation

Choose your preferred installation method:

⚠️ **For sandbox code execution, use Docker installation method**

- **[Docker Installation](docs/installation/docker.md)** - Recommended (includes Supervisor)
- **[Composer Installation](docs/installation/composer.md)** - For Laravel developers
- **[Manual Installation](docs/installation/manual.md)** - Advanced setup
- **[Reverse proxy](docs/installation/reverse-proxy.md)** - Instruction for production environments
- **[Observability (OpenTelemetry)](deploy/observability/README.md)** - Optional traces and metrics of agent cycles, with a ready-made Grafana stack and dashboard

### Documentation

- **[How agents work](docs/agent-concepts.md)** - Core concepts: presets, thinking cycles, placeholders, plugins, memory, RAG, inner voice, multi-agent workflows
- **[Reference prompts](docs/prompts)** - System message examples
- **[Messenger (Telegram)](docs/capabilities/messenger.md)** - Connect a real Telegram account per preset, inbound messages that wake the agent, voice/photo via STT/Vision
- **[Voice interface (STT/TTS)](docs/capabilities/text-to-speech.md)** - Speech capabilities, local Whisper + Piper container, wake word, browser setup
- **[Document Manager](docs/plugins/documents.md)** - File storage and semantic search for agents
- **[Code Plugin](docs/plugins/code.md)** - Sandbox filesystem navigation and editing

## AI Provider Support

Built-in support for multiple AI engines with easy preset management:

- **Claude** (Sonnet, Opus, Haiku)
- **DeepSeek** (v3.2+, v4)
- **OpenRouter** (Many different models)
- **Qwen** (Alibaba Cloud Model Studio / DashScope — native, with region select and thinking on/off)
- **Grok** (xAI — reasoning models with selectable effort)
- **Novita Ai** (Cheap fast models)
- **Fireworks** (Fast inference provider)
- **Local Models** (Ollama, LM Studio, any OpenAI-compatible API)
- **Mock Engine** (for testing and development)

Each provider supports custom presets with individual settings. Each preset has an independent cycle, switching in the UI does not affect the execution. All providers implement AIModelEngineInterface, which makes it easy to add your own providers. You can create own provider packages using composer.

## Core Concept

DepthNet enables autonomous AI agents through:

- **Continuous Reasoning**: Agents operate in persistent thinking loops beyond simple request-response
- **Messenger**: Agents can be reached through a real messenger account — Telegram today (MTProto user account via [tgcli](https://github.com/rnr1721/tgcli), not Bot API), with the provider abstraction open for others. Configured per preset as a capability, including interactive login (phone → code → 2FA) right in the preset UI. Incoming messages are optional: off, whitelist, or everyone; groups ignored, mentions only, or all. A direct message or a mention acts as a call — it wakes a sleeping agent. Messages arrive as one marked user message per batch, or into the input pool in pool mode. Voice messages are transcribed through the preset's STT; photos are described through its Vision — or, with native vision, seen by the agent itself. Inbound text is never executed as commands. Delivery is at-least-once: the read cursor advances only after delivery. [→](docs/capabilities/messenger.md)
- **Code Execution**: Direct execution of PHP, Python, Node.js code, shell commands, and API calls
- **Persistent Memory**: Cross-session knowledge retention and learning capabilities
- **Unified Memory (Knowledge)**: An optional single interface over all five memory subsystems. The agent states the *nature* of what it knows — episode, person, relation, skill, or note — and a deterministic router (no LLM in the loop) writes it to exactly one home, while recall fans out across every subsystem and merges the results. Distinct from RAG: RAG is a passive, pre-assembled retrieval layer; knowledge is active, driven by the agent on demand, and bypasses RAG entirely on read. Two input modes — the model emits the routing intent directly, or a lightweight formulator preset translates plain natural-language intent into it. Works for instrumental agents (a reliable remember/recall tool) and subjective ones (a single memory surface) alike — the difference is prompt and RAG config, not the mechanism. [→](docs/plugins/knowledge.md)
- **Vector Memory with Associative Mode**: Two retrieval modes — standard (finds relevant memories) and associative (finds the most relevant memory, then expands to related ones for deeper context).
- **Service Capabilities**: Modular per-preset provider system for embeddings, vision, speech (STT/TTS) and messengers. GUI-driven configuration with per-driver config fields — no code changes needed to add new providers.
- **Vision**: Agents can perceive images — attached to chat, uploaded as documents, returned by MCP tools, opened in the browser, or arriving in messenger chats. Two modes per preset. **Described**: a dedicated vision provider (Claude or Novita) turns the image into text the agent reads. **Native**: the image itself goes to the preset's own multimodal model as an image block, so the agent looks with its own context and memory rather than reading another model's report — works with every engine (Anthropic blocks for Claude, `image_url` parts for the OpenAI-compatible ones) and in both tag and `tool_calls` mode. Native images stay visible for a configurable number of turns, then remain as a text trace (optionally with a one-time description in the agent's own words), so a looping agent doesn't re-pay for every picture on every cycle; images returned by tools reach the model with its next input. The capability Test sends a red square and passes only if the model really says *red* — a plain reply is not proof of sight. Configurable normalization (resize/format/quality) for both modes; MCP images can still be routed into the input pool as a known source, perceived as sensory state. When vision is not configured, no image content reaches the agent (no confabulation). [→](docs/capabilities/vision.md)
- **Voice (STT/TTS)**: Agents can listen and speak. Speech-to-text and text-to-speech are separate per-preset capabilities, each with its own provider — browser (Web Speech API, zero config) or any OpenAI-compatible endpoint. An optional bundled container runs faster-whisper and Piper locally, so nothing spoken to or by an agent leaves the host. Because the two capabilities are independent, they combine: browser recognition keeps hands-free wake-word dialogue working while a local neural voice handles output. Server-side providers work outside the browser entirely, so a voice message from any channel can be transcribed into the agent's input and replies synthesized back. Telegram voice messages via the Messenger capability. [→](docs/capabilities/text-to-speech.md)
- **RAG (Retrieval-Augmented Generation)**: Multi-config RAG pipeline — attach one or more RAG presets to any agent, each with its own sources, retrieval mode, and limits. Results are deduplicated across configs and merged into a single unified `[[rag_context]]` block, with sections of the same type from different configs combined into one. Each config also writes its own system message to the chat for per-config visibility; failures appear as `[RAG ERROR — <preset>]` messages so operational issues are immediately visible. Sources per config: vector memory (flat or associative), journal, skills (experience skills only; a loaded skill is never repeated), persons, ontology, files. Queries formulated by the RAG model can carry `time:` and `domain:` prefixes — temporal scoping and domain selection become part of the query formulation, not a separate config axis. The first (primary) config supports agent-queued queries via the RAG Query plugin; secondary configs always use model-formulated queries. Configs are ordered via drag-and-drop in the UI. Assembly is cached across silent cycles and prewarmable configs can be warmed in the background after the agent speaks, so heavy retrieval doesn't re-run every cycle or block the next response. [→](docs/memory/RAG.md)
- **MCP Integration**: Connect external Model Context Protocol servers per-preset, giving agents access to GitHub, databases, APIs and any other MCP-compatible service. Built for the model's side of the table: tools are shown as compact signatures (`create_issue(owner: string, title: string, labels?: string[])`, ⚠ for destructive ones), a full argument schema is one `schema` call away, and the connected servers can sit in the prompt via `[[mcp_servers]]` (names only, or full signatures). In `tool_calls` mode the real server keys are offered as an enum and arguments travel as a JSON object, not as JSON escaped inside a string. Errors are written to be acted on — the available servers, "did you mean" for a mistyped tool, the expected signature for wrong arguments — and every hint is phrased in the syntax the preset actually uses (tags or tool calls). Tool-level failures (`isError`) are reported as errors without marking the server unhealthy; long results are capped with a note. Sessions follow the spec (`Mcp-Session-Id`, re-initialize on expiry). Images returned by tools are seen by the agent natively or described, per the Vision capability. [→](docs/plugins/mcp.md)
- **Multi-Source Input (Pool Mode)**: Two input modes — `single` (classic user message) and `pool` (aggregates messages from multiple sources into a JSON payload, cleared on send). In loop mode, user and other source messages accumulate in the pool and are sent together on the next cycle
- **Inner Voice**: Multi-voice pipeline — attach one or more voice presets to any agent, each running independently and contributing a labeled block to [[inner_voice]]. Works in both single and loop modes. A separate cycle prompt preset can be configured for loop mode as an anti-loop mechanism — its output goes into the input pool rather than the system prompt.[→](docs/memory/inner-voice.md)
- **Self-Motivation**: Internal reward system for goal-oriented behavior
- **Multi-User Interaction**: Users can interact with agents during their autonomous reasoning cycles
- **Sandbox Isolation**: Code execution in isolated Docker containers for enhanced security
- **Agent Handoff**: Seamless delegation between specialized AI presets within single workflows
- **Known Sources**: Named data sources (sensors, projections, signals) defined per-preset. Their values are excluded from the regular input pool JSON and instead injected into the system prompt via `[[known_sources]]`, allowing the agent to treat sensor data as part of its own context rather than incoming messages
- **Pre-Run Commands**: Automatic command execution before each thinking cycle via CommandPreRunner. Results available in the system prompt via `[[pre_command_results]]` — useful for gathering fresh data before each cycle without explicit agent action
- **Document Manager**: File storage layer for agents — upload PDFs, spreadsheets, code and text files, chunk and index them for semantic search. Files live in Laravel storage (read-only reference) or directly in the sandbox (full agent access). Integrates with the RAG pipeline as a source (files in RAG config sources). Agents can search, inspect and delete files via the documents plugin. [→](docs/plugins/documents.md)
- **Code Plugin**: Structured filesystem access with code intelligence (LSP). Navigate directory trees, read files with precise line control, search by text, apply targeted edits via replace/patch/batch, and understand code through symbols, references, hover, definition, and diagnostics — all without rewriting entire files. Paths are auto-normalized (tilde expansion, `../` collapse, key prefix stripping). Includes file size caps and structured error reporting [→](docs/plugins/code.md)
- **Auto-Handoff Chains**: Presets can be configured with `preset_code_next` to automatically hand off to the next preset after every response, enabling pipeline workflows without prompt engineering
- **LLM Orchestrator (Spawn Plugin)**: Agents can dynamically create, manage, and communicate with ephemeral child presets ("spawns") at runtime — without human intervention. An agent writes a system prompt, spawns an instrument, delegates a task via handoff, and kills it when done. Spawns are stateless by default (no identity, memory, or personality plugins), but can be configured freely. This enables model-driven orchestration as an alternative to the deterministic   orchestrator — flexible and dynamic, with the agent itself deciding decomposition and delegation. [→](docs/plugins/spawn.md)
- **Multi-Agent Parallel Execution**: Multiple presets can be run in a loop simultaneously, independently of each other
- **Orchestrated Agent Workflows**: Structured agents with a planner preset and named roles (executor, critic, validator). A deterministic orchestrator manages task lifecycle — pending → in_progress → validating → done — without relying on prompt engineering for routing. Optional per-role validators retry or escalate tasks automatically. See [Orchestrated Mode](#orchestrated-agent-mode) below.
- **Native Tool Calls**: Presets can operate in `tool_calls` mode where plugin schemas are sent to the provider API and the model invokes plugins through the provider's native mechanism instead of tag syntax. Supports all major providers. See [Command Execution Modes](#command-execution-modes) below.
- **Context Modes**: Per-preset dual context profiles — normal (short context, full RAG; reflection and conversation) and extended (long procedural context, filtered RAG; sustained work with stateful plugins like browser, terminal, sandbox). The agent switches automatically via a hysteresis detector: cycles that invoke stateful plugins build a work-streak that flips the profile after sustained activity and reverts it once work stops. RAG configs are tagged per-mode (normal/extended/both) so heavy associative retrieval can be silenced during task execution. Off by default — set an extended context limit to enable. Current mode visible via [[context_mode]].
- **Episode-Aware Context Window**: History is assembled by meaning, not by count. Messages are grouped into cycles (one input + everything the agent did in response) and episodes (from a real input — user, API, handoff, recap — to the next one, or until the agent speaks). The window never starts mid-cycle; recent episodes go in whole, older ones as a single outline row (time, input → reply, tools used), so the agent always sees the shape of what came before. When the current task outgrows the budget, its opening input stays pinned with a note on how many cycles are skipped, followed by the latest steps. Empty cycles (a continuation answered with nothing) are dropped. `max_context_limit` is the budget; a whole episode may overshoot it by about a quarter rather than be cut.
- **Context Compaction & Mode-Aware Prompts**: Agents fold closed conversations into first-person recaps and clear the working window — staying continuous without carrying raw history through every cycle (faster tool work, less prompt noise, less forgetting). Folded messages remain in the journal and vector memory, so nothing is lost. Prompts can be tagged to auto-activate per context mode (a lean prompt while working, a reflective one while conversing). [→](docs/memory/compression.md)
- **Lazy Tool Loading (Skills)**: Tools can be attached to skills and hidden from the agent's tool schema until the relevant skill is loaded — cutting cognitive load without ever blocking a capability (hiding ≠ blocking). The agent sees an inventory of its skills with load status via `[[skills]]`, brings a skill into context with an explicit `load` command (by number or name), and its tools appear; a skill's full knowledge is injected into context while loaded. Tool-bearing skills auto-unload after several idle cycles to keep the list lean; the same tool can belong to several skills. Complements the Knowledge plugin: Knowledge is the content channel, the Skill console is the load channel. [→](docs/plugins/skill.md)
- **Standard Skills (agentskills.io)**: Drop a standard `SKILL.md` skill folder (the open format used by Anthropic's skills and others) into the library `shared/skills/<name>/` and connect it to any preset from the Skills manager. DepthNet also ships its own skills for its tools in `resources/skills/` (MCP, coding, terminal, browser, messenger); a user folder with the same name overrides a bundled one, so customising means copying, not editing the original. A skill can declare the DepthNet tools it carries (`metadata.depthnet-tools`) — they are hidden until it is loaded, and follow the file on refresh until you edit them. The SKILL.md is imported as a regular, read-only skill, cut into items by its sections; its scripts and reference files stay in the library. When the agent loads the skill (or reads its files with `skill read`), the whole folder is delivered into the preset's sandbox at `~/.skills/<name>`, and a header tells the agent where it is, how to install packages in *this* sandbox, and which DepthNet tools stand for the skill's "bash"/file instructions. Skills also split into **experience** (what the agent learned itself — reaches it through RAG) and **classic** (instructions you hand it — brought in deliberately by loading); loaded skills never repeat through RAG. The inventory shows each skill's size and how long a loaded one has sat unused, compaction recaps list what is still loaded, and a cap evicts the least recently used skill. [→](docs/plugins/skill.md)
- **Goal Focus**: The agent separates *what it wants* from *what it is doing now*. All active goals stay in the system prompt as intentions via `[[active_goals]]`; one goal can be put in focus with an explicit `focus` command, and its whole progress history — why, since when, every note, how long since the last step — is injected into context as working material, the same way loaded skills are. The focused goal is listed first and marked; progress notes and status changes default to it, so recording progress is cheap. It survives context compaction (the watchdog also tells the compressor which goal is in focus), and is released automatically when the goal is done, paused or dropped. No timeout — staleness is shown to the agent, the decision is its own. [→](docs/plugins/goal.md)
- **Pre-Pass Reasoning**: An optional extra generation over the full assembled context *before* the main response. The agent reasons first on the same ground (history, RAG, inner voice, mood) it will answer from, and sees that reasoning via `[[reasoning]]`. Runs every cycle (always-on per preset) or on demand when the agent itself invokes the Reflect plugin. Output is ephemeral — never written to history or memory. Neutral by design: the preset's pre-pass instruction sets the character, from step-by-step planning for working agents to pre-verbal reflection for subjective ones. [→](docs/plugins/reflect.md)
- **Preset & Agent Exchange** — portable import/export of complete presets and agents between instances. Secrets are automatically stripped; no lived state (memory, vectors, dialogues) travels. Two-step import with preflight validation ensures integrity. [→](docs/exchange.md)
- **Live Agent Status**: The chat shows what the agent is doing *right now* — preparing, compacting, assembling context, RAG (query formulation, search; silent / warm / cold assembly), inner voices, cycle impulse, pre-pass reasoning, generation with the model name, each tool call — with elapsed time per phase and a timeline of the current or last cycle. Each model call reports its token usage (`11k↑ 790↓`), per step and per cycle. Queued, stopping, sleeping (with time to the next cycle), retrying and error states are shown explicitly. Admins see the full timeline; regular users see only the agent state.
- **Resilience to Unstable Networks**: Transient provider failures (connection drops, timeouts, 429, 5xx, 529 overloaded) are retried twice: quickly at the HTTP level inside the engine, and — if the call still fails — the whole cycle is rescheduled with exponential backoff, also for unattended wakes when nobody is watching. Fatal errors (bad key, exhausted quota, invalid request) are not retried. A failed cycle can be retried manually from the chat with one button; a pending automatic retry can be run immediately. All built-in engines share one retry policy (`ai.global.retry`).
- **Observability (OpenTelemetry)**: Optional, off by default. DepthNet emits standard OTLP — one trace per agent cycle (`invoke_agent` → context → RAG → voices → `chat {model}` → `execute_tool {plugin}`) and metrics for cycle and phase duration, token usage by model / preset / phase, and HTTP retries. Attribute names follow the OpenTelemetry GenAI semantic conventions. Only structure, timing and token counts are exported — never prompts, responses or memory content. Point `OTEL_EXPORTER_OTLP_ENDPOINT` at any OTLP backend, or run the bundled single-container Grafana stack with a ready-made dashboard; raw data for research is a Collector config away. [→](deploy/observability/README.md)

The platform provides an extensible command system where agents use special tags like `[php]code[/php]` to execute real actions, with results automatically integrated into their reasoning context.

## Agent Operating Modes
- **Looped Mode**: Continuous autonomous per-preset thinking and action execution
- **Single Mode**: Traditional request-response chatbot interaction

## Input Modes
- **Single**: Classic single-message input from the user
- **Pool**: Aggregates messages from multiple sources (user input, inner voice, external signals) into a JSON payload. The pool is cleared after each send. In loop mode, all sources accumulate between cycles

The agent can work both in a cycle and in the usual "question-answer" mode. Naturally, it is better to adjust the system prompt for each use case. You can create presets for different modes.

## Command Execution Modes

Each preset has an `agent_result_mode` setting that controls both how commands are executed and how results are stored:

- **`tool_calls`** (default) — Native provider tool-calling. Plugin schemas are sent to the provider API as a `tools` array; the model invokes plugins through the provider's structured mechanism instead of writing tag syntax. History is stored in the correct `assistant/tool` turn format required by provider APIs. Suitable for tool-oriented agents and production workflows. **For creative and imaginative agents, the tag mode might be suitable** — tag mode preserves the natural flow of thought within the model's output.

- **`internal`** — Results are pushed to CommandResultPool and injected into the next cycle's system prompt via `[[agent_command_results]]`. Recommended for autonomous agents — keeps results out of the conversation context where models can confuse them with their own previous output. The results may depend directly on the number of model parameters.

  Supported providers for `tool_calls` mode: DeepSeek (V3.2+), Claude, OpenAI, Novita, Fireworks, Gemini (via OpenAI-compatible endpoint). For LocalModel — opt-in via `supports_tool_calls: true` in preset config, depends on the specific model and server.

## Advanced Plugin System

**Built-in Plugins:**

| Plugin | Description | Docs |
|---|---|---|
| **Sandbox** (`run`) | Execute PHP, Python, Node.js, and shell commands in isolated Docker containers. Requires a sandbox assigned to the preset. | [→](docs/plugins/sandbox.md) |
| **Terminal** (`terminal`) | Persistent interactive terminal (tmux) inside the sandbox. Working directory, running processes, and shell history survive between cycles. Supports special keys (`C-c`, `F10`, `Up`, etc.) for interactive programs, mixed input mode (`text | Enter`), and configurable prompt detection patterns for command synchronization. Monitor mode auto-injects screen via `[[terminal_screen]]`. Built with literal text mode (`send-keys -l`) for safe handling of special characters, pipe-aware parsing (shell pipelines vs mixed mode disambiguation), and micro-delay timing for reliable PTY synchronization. |
| **Shell** | Run shell commands directly on the host as the PHP process user. Use only for trusted operational tasks — prefer Sandbox for code execution. | [→](docs/plugins/shell.md) |
| **Memory** (`memory`) | Persistent flat notepad injected into every cycle via `[[notepad_content]]`. Best for identity anchors, rules, and always-visible facts. Supports export/import. | [→](docs/plugins/memory.md) |
| **Workspace** (`workspace`) | Persistent key-value scratchpad for structured working state — plans, drafts, intermediate results. Accessible via `[[workspace]]`. | [→](docs/plugins/workspace.md) |
| **Knowledge** (`knowledge`) | **Facade over the five memory plugins below** (journal, vectormemory, ontology, person, skill) — one tool for remember / recall / relate / forget; a deterministic router picks the home. Enable to replace the five separate tools with one interface. | [→](docs/plugins/knowledge.md) |
| **Vector Memory** (`vectormemory`) | Semantic memory with TF-IDF and dense embedding search. Two retrieval modes: flat top-K and associative graph traversal. Organised into agent-managed domains. Supports temporal filtering, circadian (pulse) filtering, cross-domain bridges, defragmentation, export/import, and embedding backfill. | [→](docs/plugins/vector-memory.md) |
| **Document Manager** (`documents`) | File storage and semantic search for agents. Upload PDFs, images, spreadsheets, code and text — files are chunked and indexed automatically. Two storage modes: Laravel storage (read-only reference) or sandbox (full agent access). Integrates with RAG pipeline as a `files` source. | [→](docs/plugins/documents.md) |
| **Journal** (`journal`) | Episodic memory chronicle. Records typed, timestamped events (actions, decisions, errors, reflections) with semantic and temporal search — ISO dates, calendar months/years, ranges, and multilingual relative keywords (`yesterday` / `вчера` / `last week`). | [→](docs/plugins/journal.md) |
| **Skill** (`skill`) | Structured knowledge base of named skills with items, semantically searchable via TF-IDF. Also provides **lazy tool loading**: a skill can carry tools that stay hidden from the agent until it loads the skill, keeping the tool list lean. Loading is explicit (`load`/`unload`/`list`); hidden ≠ blocked. Visible via `[[skills]]`. Imports **standard SKILL.md skills** from the library (your `shared/skills/` plus the skills bundled in `resources/skills/`); `read` lists and reads their files, and their folder is delivered into the sandbox on use. | [→](docs/plugins/skill.md) |
| **Person** (`person`) | Structured memory for people — facts, aliases, semantic search. Aliases stored as `Primary / Alias1 / Alias2`. Heart-aware via `[[persons_context]]`. | [→](docs/plugins/person.md) |
| **Goal** (`goal`) | Persistent goal tracker with progress history and statuses (active / paused / done / dropped). Active goals always visible via `[[active_goals]]`. One goal can be put **in focus**: its full progress history is injected into context as working material, survives compaction, and is released automatically on done / pause / drop. | [→](docs/plugins/goal.md) |
| **Wake** (`wake`) | Temporal agency — the agent schedules its own future wakings. A wake is a temporal handoff from the agent-now to the agent-later: an instruction left for a specific moment (once, interval, daily, or cron), fired by an external tick so a sleeping agent can be woken from rest. Optional pulse-unit scheduling when the preset uses subjective time. The agent can inspect, cancel, and edit its own calendar; the user can design schedules via admin CRUD. Both surface in `[[wake_schedule]]`. | [→](docs/plugins/wake.md) |
| **MCP** (`mcp`) | Connect any Model Context Protocol server per-preset. Supports Streamable HTTP (MCP spec 2025-03-26) and legacy SSE (2024-11-05). Tools are listed as signatures; `schema` shows one tool's full argument schema; `[[mcp_servers]]` puts the servers into the prompt. Agent can optionally connect/disconnect servers autonomously (whitelist matches domains and their subdomains; local and private hosts only when whitelisted). | [→](docs/plugins/mcp.md) |
| **Messenger** (`messenger`) | Act through the preset's messenger account (Messenger capability; Telegram via [tgcli](https://github.com/rnr1721/tgcli)) — read/send, dialogs, contacts, unread, search, chat info, mark read, and `media` to hear a voice message or see a photo via the preset's STT/Vision. Per-preset session isolation. | [→](docs/plugins/messenger.md) |
| **Code** (`code`) | Structured sandbox filesystem access with LSP code intelligence. Navigate, read, search, edit (replace/patch/batch), plus symbols, references, hover, definition, diagnostics. Requires sandbox. | [→](docs/plugins/code.md) |
| **Browser** (`browser`) | Persistent Playwright browser with session memory surviving across thinking cycles. Returns numbered page snapshots — the agent acts on elements by number. Auto-snapshots after each action. Direct image links are seen natively or described via the Vision capability. Requires `browser` Docker profile. | [→](docs/plugins/browser.md) |
| **Dopamine** (`dopamine`) | Self-motivation system. Agent rewards/penalises itself; level visible via `[[dopamine_level]]`. Optional auto-decay. | [→](docs/plugins/dopamine.md) |
| **Heart** (`heart`) | Attention and connection engine. Tracks named connections, emotional signals, dominant focus, and gravity. State visible via `[[heart_state]]`. Not an emotion simulator — a measurable attention system. | [→](docs/plugins/heart.md) |
| **Ontology** (`ontology`) | World-model graph — temporal property graph of entities and relationships. Stores durable facts about people, places, concepts and how they connect over time. Integrates with RAG pipeline as an `ontology` source. | [→](docs/plugins/ontology.md) [→](docs/memory/ontology.md) |
| **Being** (`being`) | Self-authorship. Agent writes its own essence phrase, injected at the top of the next cycle via `[[being]]`. History via `[[being_history]]`. | [→](docs/plugins/being.md) |
| **Rhythm** (`rhythm`) | The agent's own clock — temporal sense injected via [[rhythm]], plus an optional [[rhythm_self]] self-description of how the agent relates to its own time. Snapshot covers date/time, day-of-life and pulse position (subjective time unit, optional), cycle rhythm, day/week/year progress, weather, sunset/sunrise. Commands for past snapshots (at), intervals (diff), and elapsed time (since). Open-Meteo, no API key needed. | [→](docs/plugins/rhythm.md) |
| **RAG Query** (`rag`) | Explicit RAG search control — agent queues specific queries for the next cycle. Queries support time:, domain: and (optionally) pulse: circadian filters, allowing the agent to retrieve memories from a specific window, domain, or part of day on demand. Applies only to the primary RAG config; secondary configs always use model-formulated queries. | [→](docs/plugins/rag.md) |
| **Agent** (`agent`) | Lifecycle control — pause/resume thinking cycles, check status, request additional steps. | [→](docs/plugins/agent.md) |
| **Speak** (`speak`) | Outbound communication channel — send visible messages to the interlocutor and delegate to other presets via handoff. Speaking is an action; the agent can speak and act in the same cycle. | [→](docs/plugins/speak.md) |
| **Mode** (`mode`) | Work with the agent's own active prompt. Three independently-gated capabilities: **switch** between named prompt variants; **self-edit** the active prompt (targeted find/replace or full rewrite); and **versioning** — every content change is snapshotted, so the agent can view history, diff versions, and revert. `show` reveals the RAW prompt (placeholders un-rendered) — the exact source edits operate on. Changes take effect from the next cycle. Rewrite is off by default (a safeguard against wiping the prompt in one shot); optional required-annotation forces a rationale on every edit. | [→](docs/plugins/prompt.md) |
| **Switch** (`switch`) | Conditional prompt block switching. Activates named text blocks inside a designated placeholder without replacing the full preset prompt. Useful for context-aware behaviour changes within a stable identity. | [→](docs/plugins/switch.md) |
| **Reflect** (`reflect`) | Extra reasoning pass before responding. Runs one additional generation over the full current context before the main response; output is injected via `[[reasoning]]`. The agent thinks first, then answers. Character set by the preset's pre-pass instruction (analytical, deliberative, pre-verbal). Always-on per preset, or on-demand via this plugin. Ephemeral — never persisted. | [→](docs/plugins/reflect.md) |
| **Mood** (`mood`) | Emotional state vector with decay physics. Agent maintains a weighted mix of arbitrary emotional states that decay over cycles, reinforce on attention, and mix simultaneously. State visible via `[[mood]]`. Integrates with Heart if both are active. | [→](docs/plugins/mood.md) |
| **Contract** (`contract`) | Metabolism layer — cheap deterministic rules over the agent's own traces (journal, state vector) that raise flags when a threshold is crossed, with no thinking cycle. Four forms (THR_T, THR_C, ACC, DEC), four passive actions (set_flag, create_goal, nudge_state, inject_memo), reversible lifecycle (hypothesis → active → suspended). Contracts are data, authored by the agent at runtime, by config, or by template. Active contracts and raised flags visible via `[[active_contracts]]`. | [→](docs/plugins/contract.md) |
| **Behavior** (`behavior`) | Adaptive behavior system — a population of competing patterns ("when X, lean toward Y") under selection pressure. Each cycle one pattern leads and all that triggered learn from the outcome via differentiated credit assignment. Triggers are structural (mood/pulse); immune patterns with a forced-activation quota are protected reservations that don't learn. A pattern may carry a **lever** — a small nudge to one mood dimension when it leads — and earns fitness only for the dimension's movement *beyond* its own push (the moment's surplus over the pattern's intention). Reversible lifecycle (hypothesis → active → retired). Active population and fitness visible via `[[behavior_patterns]]`. | [→](docs/plugins/behavior.md) |
| **Agent Task** (`task`) | Task management for orchestrated workflows. Planner creates and assigns tasks to roles; roles complete or fail them; validators approve or reject. Orchestrator handles routing. Active tasks via `[[agent_tasks]]`. | [→](docs/plugins/task.md) |
| **Spawn** (`spawn`) | LLM-driven orchestrator — dynamically create, manage, and communicate with ephemeral child presets ("spawns") at runtime. Agent writes a system prompt, spawns an instrument, delegates a task via handoff, and kills it when done. Spawns are stateless by default (no identity or memory plugins). Alternative to the deterministic orchestrator for flexible, model-driven task decomposition. Active spawns visible via `[[active_spawns]]`. | [→](docs/plugins/spawn.md) |

Visual memory management is available using MemoryManager and VectorMemoryManager (Vector and normal memory is individual for each preset).

**Plugin Features:**
- Database-driven configuration (not config files)
- Per-preset enable/disable controls
- Security modes: Safe, Unrestricted, User-switching
- Health monitoring and testing
- Cross-plugin integration capabilities (vector <-> regular memory)
- **Easy extensibility for custom plugins**
- Each plugin implements `getToolSchema()` for precise tool description in `tool_calls` mode — or falls back to a default schema built from `getInstructions()` automatically

All command plugins implements CommandPluginInterface. Orchestrator is PluginRegistryInterface

<a href="docs/screenshots/plugins.png">
  <img src="docs/screenshots/plugins.png" alt="Main Interface" height="300">
</a>

### Command Syntax Examples

The AI communicates through special command tags that trigger plugin execution. This is the default tag-based syntax used in `internal` result mode. In `tool_calls` mode, the model invokes the same plugins natively through the provider API — no tag syntax needed.

```
# Code execution

# Sandbox isolated code execution (new unified syntax)
[run shell]ls -la && ps aux[/run]
[run php]echo "Database users: " . DB::table('users')->count();[/run] 
[run python]import datetime; print(f"Server time: {datetime.now()}")[/run]
[run node]console.log(`Memory: ${process.memoryUsage().heapUsed / 1024 / 1024} MB`);[/run]

# Agent lifecycle control
[agent pause][/agent]   # Pause autonomous thinking
[agent resume][/agent]  # Resume autonomous thinking
[agent status][/agent]  # Check current agent status
[agent turn][/agent]    # Request one additional thinking step

# Speaking and delegation (Speak plugin)
[speak]I found something interesting[/speak]       # Send message to interlocutor
[speak analyst]Please review these findings[/speak] # Delegate to another preset

# Persistent memory management
[memory]This information will be appended to memory content[/memory]
[memory delete]3[/memory] # this will delete item memory with 3 index
[memory clear][/memory]

# Semantic memory with intelligent search  
[vectormemory]Successfully optimized database queries using proper indexing techniques[/vectormemory]
[vectormemory work]Eugeny prefers concise responses[/vectormemory]  # Store in a specific domain
[vectormemory search]database performance optimization[/vectormemory] # Finds related memories by meaning
[vectormemory search]domain:work | optimization[/vectormemory]  # Search within a specific domain
[vectormemory search]time:yesterday | optimization[/vectormemory]  # Search within a time window
[vectormemory search]time:last week | domain:work | architecture[/vectormemory]  # Time + domain combined
[vectormemory search]time:2026-03[/vectormemory]  # Chronological listing for the window
[vectormemory search]pulse:0-300 | morning thoughts[/vectormemory]
[vectormemory recent]5[/vectormemory]  # Show 5 most recent memories
[vectormemory domains][/vectormemory]  # List all domains with record counts
[vectormemory clear][/vectormemory]

# Skill — knowledge base + lazy tool loading
[skill list][/skill]                          # list skills with load status
[skill load]1[/skill]                         # load skill #1 (reveals its tools)
[skill load]Code[/skill]                      # load by title instead of number
[skill unload]1[/skill]                        # unload (re-hides its tools)
[skill]PostgreSQL | Use EXPLAIN ANALYZE[/skill]  # create skill + first item
[skill add]1 | Partial indexes speed up filtered queries[/skill]
[skill show]1[/skill]
[skill search]how to speed up slow queries[/skill]
[skill read]pdf[/skill]                        # list files of a standard (library) skill
[skill read]pdf forms.md 1-80[/skill]          # read one of them, optional line range

# Memory integration: When enabled, vector memories automatically add reference links 
# to regular memory, creating a bridge between semantic and persistent memory systems

# Self-motivation and goal tracking
[goal]Explore memory architecture | motivation: curiosity[/goal]  # create goal
[goal focus]1[/goal]                     # put goal #1 in focus — its history goes into context
[goal progress]Found saturation penalty approach[/goal]  # note on the focused goal
[goal progress]2 | Another note[/goal]   # note on goal #2
[goal pause][/goal]                      # defer focused goal — not now
[goal drop][/goal]                       # abandon focused goal on purpose
[goal done][/goal]                       # focused goal achieved (releases focus)
[goal unfocus][/goal]                    # set focus aside, goal stays active
[goal list]all[/goal]

[dopamine reward][/dopamine]  # Increase motivation
[dopamine penalty][/dopamine]  # Decrease motivation  

# System interaction and monitoring
[shell]df -h && ps aux | grep php[/shell]
[shell]curl -s https://api.github.com/repos/rnr1721/depthnet[/shell]

# MCP — external tool servers
[mcp github]search_repositories: {"query": "depthnet"}[/mcp]
[mcp github]get_file_contents: {"owner": "rnr1721", "repo": "depthnet", "path": "README.md"}[/mcp]
[mcp list][/mcp]                    # list connected servers and their tools (as signatures)
[mcp tools]github[/mcp]            # fetch tools from specific server
[mcp schema]github create_issue[/mcp]  # full argument schema of one tool

# Episodic journal
[journal]action | Refactored memory plugin[/journal]
[journal]decision | Chose approach A over B | Simpler implementation[/journal]
[journal]error | DB failed | Timeout after 30s | outcome:failure[/journal]
[journal recent]10[/journal]
[journal search]memory optimization[/journal]
[journal search]yesterday | errors[/journal]
[journal search]2024-03 | feature X[/journal]              # Month-level search
[journal search]last week | architecture[/journal]         # Previous calendar week
[journal search]2024-03-10:2024-03-15 | database[/journal] # Date range

# Self-authorship
[being]The will that chooses presence over habit[/being]
[being show][/being]
[being history][/being]

# Workspace scratchpad
[workspace set]current_plan: Optimize database queries[/workspace]
[workspace append]current_plan: Step 2 — add indexes[/workspace]
[workspace get]current_plan[/workspace]
[workspace list][/workspace]

# Heart — attention and connection tracking
[heart feel]Eugeny: curiosity[/heart]
[heart feel]DepthNet: love[/heart]
[heart connect]Eugeny: developer[/heart]
[heart state][/heart]
[heart focus][/heart]
[heart beat][/heart]

# Mood — emotional state vector
[mood feel]curiosity: 0.8, focus: 0.6[/mood]
[mood feel]melancholy: 0.4[/mood]
[mood fade]curiosity[/mood]
[mood beat][/mood]
[mood state][/mood]
[mood clear][/mood]

# Contract — metabolism rules over own traces
[contract define]{"name":"quiet_watch","form":"THR_T","trigger":{"match":{"source":"journal","type":"interaction"},"threshold_seconds":300},"action":{"type":"set_flag","flag":"been_quiet"}}[/contract]
[contract list][/contract]
[contract show]quiet_watch[/contract]
[contract promote]quiet_watch[/contract]   # hypothesis → active
[contract suspend]quiet_watch[/contract]
[contract resume]quiet_watch[/contract]
[contract revoke]quiet_watch[/contract]    # → hypothesis

# Behavior — adaptive patterns under selection
[behavior define]{"name":"deepen_focus","trigger":{"kind":"mood","target":"focus","op":">","value":0.5},"intent":"Stay with the current thread; go deeper, not wider."}[/behavior]
[behavior list][/behavior]
[behavior show]deepen_focus[/behavior]
[behavior promote]deepen_focus[/behavior]   # hypothesis → active
[behavior retire]deepen_focus[/behavior]
[behavior revoke]deepen_focus[/behavior]    # → hypothesis

# Person memory with aliases and semantic search
[person]Женя | loves punk aesthetic and travel[/person]
[person recall]Женя[/person]          # recall by name or alias
[person recall]1[/person]             # recall by fact ID
[person find]James Kvakiani[/person]  # search across all aliases
[person search]developer Kharkiv[/person]  # semantic search over facts
[person alias add]1 | Жэка[/person]   # add alias to person (any fact ID)
[person alias remove]1 | Жэка[/person]
[person delete]42[/person]            # delete fact by ID
[person forget]Женя[/person]          # forget all facts about person
[person list][/person]

# Temporal context
[rhythm show][/rhythm]
[rhythm at]yesterday[/rhythm]
[rhythm diff]yesterday | today[/rhythm]
[rhythm since]2026-03-15[/rhythm]

# RAG query control — queries support time: and domain: prefixes
[rag query]Technical breakthroughs in AI self-regulation[/rag]
[rag query]time:last week | architecture decisions[/rag]
[rag query]domain:work | optimization patterns[/rag]
[rag query]pulse:800-200 | late reflections[/rag]
[rag show][/rag]
[rag clear][/rag]

# Browser — persistent Playwright browser with session memory
[browser open]https://example.com[/browser]
[browser snapshot][/browser]
[browser click]3[/browser]
[browser type]2 | hello[/browser]
[browser type]2 | mypassword | submit[/browser]
[browser press]Enter[/browser]
[browser scroll]500[/browser]
[browser back][/browser]
[browser close][/browser]

# Orchestrated task management (AgentTask Plugin)
# --- Planner preset ---
[task]Write a market summary | role: writer | Focus on Q1 2025 data[/task]
[task]Validate the report[/task]              # unassigned task
[task list][/task]                            # active tasks
[task list]all[/task]                         # all tasks including done/failed
[task show]42[/task]                          # task detail

# --- Role preset (executor) ---
[task done]42 | Summary written: ...[/task]   # mark completed with result
[task fail]42 | Data source unavailable[/task] # report failure

# --- Validator preset ---
[task approve]42 | Looks good, meets requirements[/task]
[task reject]42 | Missing Q1 breakdown, please revise[/task]

# Messenger — act through the preset's messenger account (Telegram)
[messenger dialogs][/messenger]
[messenger dialogs]50 channels[/messenger]
[messenger read]@username 20[/messenger]
[messenger send]@username Hello![/messenger]
[messenger unread][/messenger]
[messenger search]@groupname keyword[/messenger]
[messenger info]@username[/messenger]
[messenger mark_read]@username[/messenger]
[messenger media]@username 4215 what is on the photo?[/messenger]  # hear a voice message / see a photo
[messenger contacts][/messenger]
[messenger resolve]Eugeny[/messenger]
[messenger me][/messenger]

# Ontology — world-model graph
[ontology find]eugeny[/ontology]
[ontology add_node]eugeny | Person | Женя, Евгений[/ontology]
[ontology add_edge]eugeny | lives_in | kharkiv[/ontology]
[ontology add_edge]sergey | lived_in | kharkiv | 2010-01-01[/ontology]
[ontology set_property]eugeny | occupation | software_engineer[/ontology]
[ontology set_property]eugeny | current_city | @kharkiv[/ontology]
[ontology snapshot]eugeny | 2[/ontology]
[ontology merge]женя | eugeny[/ontology]
[ontology close]old_project[/ontology]

# Conditional prompt blocks
[switch]cautious[/switch]        # activate a named block
[switch list][/switch]           # list available block codes
[switch current][/switch]        # show active block code
[switch get]cautious[/switch]    # read block content (if allow_inspect enabled)
[switch write]code | content[/switch]  # create/overwrite block (if allow_write enabled)
[switch remove]cautious[/switch] # delete block (if allow_write enabled)

# Reflect — request an extra reasoning pass before responding
[reflect][/reflect]                          # think before the next response
[reflect]whether this approach scales[/reflect]  # think, focused (if focus allowed)

# Mode — work with your own active prompt
[mode current][/mode]                 # show the active mode code
[mode list][/mode]                    # list available prompt variants (switching)
[mode]critic[/mode]                   # switch active prompt to 'critic'
[mode show][/mode]                    # show RAW active prompt with line numbers (placeholders NOT expanded)
[mode edit]search: old text           # targeted find/replace on the active prompt
replace: new text
summary: why this change[/mode]
[mode rewrite]content: <full new prompt>   # replace the entire active prompt (if allowed)
summary: why[/mode]
[mode history][/mode]                 # list prompt versions, newest first
[mode diff]3[/mode]                   # diff version 3 against current
[mode revert]3[/mode]                 # restore the prompt to version 3 (appends a new version)

# Wake — schedule your own future wakings (temporal agency)
[wake]+2h | return to the RAG refactor[/wake]        # once, relative
[wake]2026-07-12 14:00 | ping Eugeny[/wake]          # once, absolute
[wake]14:30 | check for replies[/wake]               # daily
[wake]every 6h | look around[/wake]                  # recurring interval
[wake]cron: 0 9 * * 1-5 | weekday morning review[/wake]
[wake]p850 | evening reflection[/wake]               # pulse position (if pulses enabled)
[wake]+20p | quick follow-up[/wake]                  # after N pulses
[wake list][/wake]                                   # inspect the calendar
[wake cancel]3[/wake]                                # cancel wake #3
[wake edit]3 | updated instruction[/wake]            # edit a wake's message

```

<a href="docs/screenshots/chat.png">
  <img src="docs/screenshots/chat.png" alt="Main Interface" height="300">
</a>

**How Command Processing Works:**

Two pipelines depending on the preset's `agent_result_mode`:

**Tag pipeline** (`internal`):
1. **CommandValidator** scans AI response for unclosed tags and syntax errors
2. **CommandParser** extracts valid commands and prepares execution data
3. **CommandExecutor** routes commands to appropriate plugins
4. **Plugin execution** runs the actual code/action with security controls
5. **Results integration** automatically appends outputs to AI message for next cycle

**Tool calls pipeline** (`tool_calls`):
1. **ToolSchemaBuilder** assembles OpenAI-compatible tool schemas from enabled plugins
2. Schemas are sent to the provider API with each request
3. Model responds with structured `tool_calls` instead of tag syntax
4. **ToolCallParser** maps provider tool_calls to the same internal ParsedCommand format
5. **CommandExecutor** executes them identically — no changes at this layer
6. Results stored in `assistant/tool` turn format required by provider APIs

Both pipelines share the same CommandExecutor, plugin system, and inter-agent routing — only the parsing front-end differs.

A user with the Admin role can also execute commands just like a model.

## Browser Service

DepthNet includes an optional Playwright-based browser service that gives agents a persistent, stateful browser — sessions survive across thinking cycles, so an agent can open a page, reason about it, and return to it several cycles later without losing context.

The browser service runs as a separate Docker container and communicates with the Laravel app over HTTP. Each preset gets its own browser session identified by preset ID.

**Enabling the browser service:**

```bash
make browser-enable
make restart
```

**Disabling:**

```bash
make browser-disable
make restart
```

**What the agent sees** — instead of raw HTML, the browser returns a structured snapshot:

```
📄 Page Title
🔗 https://example.com

── Inputs ──
  [1] email (Search...)

── Buttons ──
  [2] Submit

── Links ──
  [3] About  →  https://example.com/about
  [4] Docs   →  https://example.com/docs

── Scroll: 100%, end of page ──
```

This gives the model enough to reason, navigate, and interact — without drowning in HTML noise.

## Voice Service

An optional container providing local speech recognition and synthesis — [faster-whisper](https://github.com/SYSTRAN/faster-whisper) and [Piper](https://github.com/rhasspy/piper) behind an OpenAI-compatible HTTP API.

Local by default is a deliberate choice for a platform built around persistent agents: what an agent hears and says stays on the host.

**Enabling:**

```bash
make voice-on
make restart
```

**Disabling:**

```bash
make voice-off
make restart
```

Models are downloaded into a Docker volume on first start (~460 MB for Whisper `small`, ~60 MB per Piper voice), so they survive rebuilds. Model size, quantization and installed voices are `.env` settings — changing them needs only a restart.

Because the container speaks the OpenAI audio API, the same provider class points equally at it, at `api.openai.com`, or at any other compatible server. Choosing local over cloud is configuration, not a different code path.

Five languages are covered by the bundled voice catalog: English, Russian, French, German, Spanish. On a mid-range CPU, transcription runs about twice as fast as realtime.

## Unified Memory (Knowledge)

DepthNet's memory is five specialised plugins — **journal** (episodes), **vectormemory** (semantic notes), **ontology** (a world-model graph), **person** (people), and **skill** (reusable know-how). Each works on its own and can be enabled independently, exactly as before.

The optional **`knowledge`** plugin is a thin, deterministic *facade* over those five — not a sixth store. Instead of enabling all five and carrying five instruction blocks in the prompt, the agent uses one tool and expresses the **nature** of a piece of knowledge; a deterministic router maps each nature to its single home on write, and fans out across every subsystem on recall. No model call decides the routing — the mapping is fixed code.

- **Write is unambiguous** — one nature, one home. No duplicate copies scattered across subsystems.
- **Recall is a fan-out** — every source is searched in parallel and merged into one lean result, independently of RAG (which may be disabled). RAG stays a passive retrieval layer; knowledge is active and agent-driven.
- **Two input modes** — *direct* (the model produces the routing intent itself, no extra model call) and *formulator* (the model speaks plainly; a small preset translates the intent). Both converge on the same deterministic router.
- **Instrumental or subjective** — the same mechanism serves a dumb, reliable remember/recall tool and a rich single memory surface for an autonomous agent. Only the prompt and RAG config differ.

**Nothing is replaced or made mandatory.** The five plugins remain fully available and unchanged. Turn `knowledge` on when you want one interface to all of memory — and then you can turn the five individual tools off, since it drives them for you. Leave it off and the five behave exactly as they always have.

Note that skill *loading* (bringing a skill's knowledge and tools into context) is always done through the Skill plugin's console, never through Knowledge — Knowledge writes and recalls skill content, the Skill console loads it. The two are complementary channels.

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

<a href="docs/screenshots/presets.png">
  <img src="docs/screenshots/presets.png" alt="Main Interface" height="300">
</a>

## Advanced Workflow Features

### Agent Handoff System

DepthNet provides a **decentralized asynchronous messaging system** via the Speak plugin...

**How it works:**
- Any preset can send a message to another using `[speak analyst]Please review these findings[/speak]`
- Messages are delivered via `AgentMessageService` respecting the target's input mode (pool or plain)
- The target preset processes the message in its own independent thinking cycle
- Responses are automatically routed back to the sender (reply-to mechanism)
- Each preset runs in its own queue job — no blocking, no synchronous chains

**Key features:**
- **Asynchronous by design**: Each preset thinks independently in its own job
- **Mode-aware delivery**: Pool mode targets receive JSON payloads, plain mode targets receive user messages
- **Automatic reply-to**: Responses route back to the sender without explicit handoff commands
- **No ping-pong**: Reply-to is fire-and-forget — one request, one response, done
- **Atomic locking**: Cache-based locks with TTL prevent duplicate execution and auto-recover from crashes
- **Independent testing**: Debug each preset separately while maintaining workflow integrity
- **Cross-Preset Execution**: A preset can operate in another preset's data space — reading via RAG and writing via whitelisted plugins (memory, journal, vector memory etc). Enables continuous existence patterns, memory optimizers, and multi-agent observation without full agent activation.

**Benefits:**
- **Modular workflows**: Break complex tasks into specialized components
- **Independent testing**: Debug each preset separately before chaining
- **Flexible routing**: Presets self-organize based on task requirements  
- **No central orchestration**: Agents decide delegation autonomously

**Example workflow:**

User: "Analyze Tesla's financial performance"
├── Researcher preset: Gathers financial data
├── [handoff] → Analyst preset: Performs calculations
├── [handoff] → Validator preset: Checks accuracy
└── [handoff] → Writer preset: Creates final report

This creates **emergent AI workflows** where specialized agents collaborate without rigid programming.

### Orchestrated Agent Mode

While the handoff system gives agents full autonomy over delegation, orchestrated mode provides a structured alternative — useful when you need predictable, observable, multi-step workflows.

> **Setting up role presets — read this first.** Pipeline role presets need specific settings; the general preset defaults are wrong for them and cause silent stalls:
> - **`input_mode` must not be `pool`** — pool mode breaks inheritance of the orchestration marker onto the self-continue message, so a role drops out of pipeline mode after its first cycle and stops mid-task.
> - **`auto_proceed` must be `false`** for reactive pipelines (see below).
>
> If a pipeline just stops with nothing in the worker log, check these two first. Full setup and troubleshooting: [Pipeline guide → docs/pipelines/orchestrator.md](docs/pipelines/orchestrator.md).

**Core concepts:**

- **Agent** — a named configuration entity with a planner preset and a set of typed roles. Does not have its own chat; users interact with the planner preset directly.
- **Role** — a preset assigned a code (`executor`, `critic`, `writer`, etc.) within an agent. Optionally has a validator preset and configurable retry limit.
- **Task** — a unit of work created by the planner and assigned to a role. Follows a deterministic state machine: `pending → in_progress → validating → done / failed / escalated`.
- **Orchestrator** — a PHP service (not a model) that watches task states and routes work. Models report outcomes via plugin commands; the orchestrator decides what happens next.

**The terminal-signal model.** Every orchestrated participant keeps thinking (self-continuing cycle after cycle) until it emits the terminal signal for its role, then goes idle until woken again:

- **Executor** — works until it calls `done` / `fail` (task leaves `in_progress`).
- **Validator** — works until it calls `approve` / `reject` (task leaves `validating`).
- **Planner** — works until it calls **`commit`** (ends the planning round and goes idle) or delivers a final reply to the user.

This is why the planner needs `commit`: after creating the tasks for a round, it calls `commit` to sleep until results arrive. Without `commit` the planner keeps thinking and, after several unproductive cycles, is force-stopped with a `planner stalled` warning.

**How it works:**

1. User sends a message to the planner preset as usual.
2. Planner creates tasks via `[task]title | role: executor | description[/task]` (or the `execute` method in tool_calls mode).
3. Planner calls `[task commit]` to end the round and go idle.
4. Orchestrator dispatches tasks to role presets as `user`-role messages (models treat these as authoritative external input).
5. Role preset executes and reports: `[task done]42 | result[/task]` or `[task fail]42 | reason[/task]`.
6. If a validator is configured for the role, orchestrator sends the result to the validator preset, which approves (`[task approve]`) or rejects (`[task reject]`) with feedback. On rejection the task retries up to `max_attempts`, then escalates to the planner.
7. On approval (or no validator) the planner is woken with the result and creates the next task — **pasting the previous result verbatim into the new task's description**, because roles do not share memory (an analyst cannot see the scraper's output unless the planner carries it across). It then commits again.
8. When all work is done, the planner delivers the final answer to the user.

**Reactive ordering.** The planner works in rounds: it creates the next task *after* seeing the previous result, so dependent steps (scraper → analyst) are ordered naturally without any queue. The planner is the data bridge between roles.

**`auto_proceed` flag** — when set on a role, the orchestrator skips planner notification after task completion and immediately dispatches the next *pending* task. This only makes sense when tasks are queued ahead of time (a fixed linear pipeline where the planner doesn't review intermediate results).

> ⚠️ In the reactive model above — where the planner creates each next task after seeing the previous result — `auto_proceed` **must be `false`**. With it on, the orchestrator skips the planner and looks for a next pending task that doesn't exist yet (the planner hasn't been woken to create it), and the chain stops silently. `auto_proceed = true` and a reactive planner are incompatible.

**Example orchestrated workflow:**

```
User: "Research and write a report on AI trends"

Planner creates:
  Task #1 [researcher] — Gather data on AI trends 2025
  [task commit]                              ← planner goes idle, waits for the result

Orchestrator → researcher preset: [Task #1] Gather data on AI trends 2025
Researcher:    [task done]1 | Found 5 key trends: ...[/task]
Orchestrator → planner: Task #1 completed. Result: Found 5 key trends: ...
Planner:       [task]Write report | role: writer | Here is the research to use
               verbatim: <pastes full researcher result>. Write the report.[/task]
               [task commit]                 ← idle again
Orchestrator → writer preset: [Task #2] Write report...
Writer:        [task done]2 | Report: ...[/task]
Orchestrator → planner: Task #2 completed...
Planner:       <delivers final report to the user>
```

**Compared to free-form handoff:**

| | Handoff (free-form) | Orchestrated |
|---|---|---|
| Routing | Model decides | Orchestrator decides |
| Retries | Manual via prompt | Automatic up to max_attempts |
| Visibility | Chat messages | Task table with statuses |
| Predictability | Emergent | Deterministic |
| Best for | Open-ended autonomous agents | Reliable multi-step pipelines |

Both modes can coexist — an autonomous agent like Adalia can use handoff for her own reasoning while also spinning up an orchestrated agent to delegate structured subtasks.

**[Full pipeline guide, role setup, and ready-to-use prompts → docs/pipelines/orchestrator.md](docs/pipelines/orchestrator.md)**

## Security Considerations

**Sandbox Isolation**: All `[run]` commands execute in isolated Docker containers, providing additional security layer beyond process isolation.

The platform implements multiple layers of security controls for safe code execution. All code runs in isolated external processes (not eval) or in isolated docker sandboxes, with configurable user sandboxing, resource limits (memory, timeout), and directory restrictions. Each plugin has safe mode defaults that block dangerous functions and network access, with unrestricted mode requiring explicit admin configuration. The system includes command filtering, dangerous operation detection, and comprehensive input validation.

Default security settings prioritize safety with safe_mode enabled, network access disabled, execution timeouts, and memory limits for all plugins. Production deployments should configure dedicated execution users and review security settings for their specific environment.

<a href="docs/screenshots/hypervisor.png">
  <img src="docs/screenshots/hypervisor.png" alt="Main Interface" height="300">
</a>

## User Roles & Interface

### Regular Users
- Participate in real-time conversations with AI agents
- View agent thinking processes (configurable visibility)
- Export conversation history in multiple formats
- Manage personal profile and preferences

### Administrators
- Configure agent behavior and personality via system prompts
- Manage AI presets and provider configurations
- Control per-preset thinking loop activation and timing
- Plugin configuration and security settings
- User management and system monitoring
- Conversation export and data management
- Create or delete sandboxes from templates for isolated code execution

### UI Features
- **Responsive Design**: Works seamlessly on desktop and mobile
- **Thinking Visibility**: Toggle between seeing all thoughts vs. responses only
- **Dark/Light Themes**: Customizable appearance with user preferences
- **Live Status Bar**: Current phase of the agent's cycle with timing, token usage and a timeline; manual retry of failed cycles
- **Message Composer**: Markdown toolbar with preview, emoji picker, keyboard shortcuts (Ctrl+B / I / E); messages are sent without a page reload and a per-preset draft survives reloads
- **Markdown Rendering**: Code blocks with language label and copy button, tables, safe rendering of raw HTML as text
- **Log Viewer** (admin): Laravel logs in a chat tab — level filter, search, live follow
- **Voice Interface**: Per-preset speech capabilities — browser Web Speech API (zero config) or a local Whisper + Piper container, mixable in any combination. Hands-free spoken dialogue on desktop (wake word = preset code), push-to-talk on mobile. [→](docs/capabilities/text-to-speech.md)

**External input (Messenger)**: Inbound messenger text is written by people outside the operator's control and is effectively untrusted prompt content. It is stored without a user identity and never executed as commands, but an agent with host-level plugins (Shell, Sandbox, Browser) can still choose to act on what it was asked. For such presets keep inbound in whitelist mode and tell the agent in its prompt that `[Telegram]` messages come from external people, not the operator.

**Web access controls**: Login, registration and password reset are rate-limited; registration can be closed entirely with `REGISTRATION_ENABLED=false` for a private instance. Destructive and configuration chat actions (deleting messages, clearing history, retries, preset settings, export, system prompt) and the log viewer are admin-only. Regular users can read, write to and use voice only with the default preset; attachments from regular users always go to chat, never into document storage.

**Important**: This platform is designed for controlled research environments. Production deployment requires appropriate security hardening based on your specific risk assessment.

<a href="docs/screenshots/users.png">
  <img src="docs/screenshots/users.png" alt="Main Interface" height="300">
</a>

## REST API

DepthNet includes a REST API for programmatic access to chat functionality, allowing external applications, bots, sensors, and scripts to interact with agents.

### API Keys

Each user can manage up to 5 personal API keys via **Profile → API Keys**. Keys are shown once at creation and stored as SHA-256 hashes — keep them safe.

Authentication uses a standard Bearer token:

```
Authorization: Bearer sk-<your-key>
```

### Endpoints

#### Chat

| Method | Endpoint | Access | Description |
|--------|----------|--------|-------------|
| `GET` | `/api/v1/chat/presets/{id}/messages` | User | Get messages with pagination |
| `POST` | `/api/v1/chat/presets/{id}/messages` | User | Send a message to the agent |
| `POST` | `/api/v1/chat/presets/{id}/pool` | Admin | Add a source to the input pool |

#### Key Management (web, session auth)

| Method | Endpoint | Description |
|--------|----------|-------------|
| `GET` | `/profile/api-keys` | List your API keys |
| `POST` | `/profile/api-keys` | Create a new key |
| `DELETE` | `/profile/api-keys/{id}` | Revoke a key |

### Usage Examples

**Get messages (with pagination):**
```bash
curl -X GET "https://your-app/api/v1/chat/presets/1/messages?page=1&per_page=30" \
  -H "Authorization: Bearer sk-your-key" \
  -H "Accept: application/json"
```

**Send a message:**
```bash
curl -X POST "https://your-app/api/v1/chat/presets/1/messages" \
  -H "Authorization: Bearer sk-your-key" \
  -H "Content-Type: application/json" \
  -d '{"content": "Hello, agent!"}'
```

**Add to input pool (admin, pool mode presets only):**
```bash
# Add a source without dispatching
curl -X POST "https://your-app/api/v1/chat/presets/1/pool" \
  -H "Authorization: Bearer sk-admin-key" \
  -H "Content-Type: application/json" \
  -d '{"source": "Weather sensor", "content": "Sunny, 22°C", "dispatch": false}'

# Add and flush the entire pool to the model
curl -X POST "https://your-app/api/v1/chat/presets/1/pool" \
  -H "Authorization: Bearer sk-admin-key" \
  -H "Content-Type: application/json" \
  -d '{"source": "Inner voice", "content": "Good conditions today", "dispatch": true}'
```

### Pool Mode API

The pool endpoint is designed for multi-source input scenarios. Different external systems contribute data independently, and one of them (or a scheduler) triggers the dispatch:

```
Temperature sensor  → POST /pool  {"source": "temp",    "content": "22°C",        "dispatch": false}
Humidity sensor     → POST /pool  {"source": "humidity","content": "65%",          "dispatch": false}
Scheduler           → POST /pool  {"source": "trigger", "content": "Report time",  "dispatch": true}
```

The model receives all accumulated sources as a single structured JSON payload. This only works on presets configured in **pool input mode** — regular presets return a 422 error.


## Real-World Use Cases

**Research Applications:**
- AI reasoning and autonomy research
- Testing AI model capabilities and behavioral patterns
- Autonomous agent development and evaluation
- AI safety research through controlled observation
- Advanced AI system behavior analysis

**Business Applications:**
- Intelligent workflow automation with adaptive learning
- AI-powered code generation and testing assistance
- System administration via natural language commands
- Advanced testing environments for AI behavior analysis
- Educational platforms for AI development concepts
- AI-powered code generation and file manipulation assistance

**Advanced Workflow Applications:**
- Multi-stage content creation (research → writing → editing → SEO optimization)
- Code development pipelines (coding → testing → review → deployment)
- Data analysis workflows (collection → processing → visualization → reporting)
- Quality assurance chains (development → testing → validation → approval)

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

## Known Challenges & Observations

**Model Performance Insights:**
- Small models (Phi-4, Llama 8B) struggle with complex system prompts and command syntax consistency
- Larger models like DeepSeek 3.2+, GPT-4+, Claude 3.5+ provide significantly better instruction following
- In `tool_calls` mode, models that are well-trained on function calling (DeepSeek V3.2+, GPT-4o, Claude) perform more reliably than in tag mode — the native mechanism reduces syntax errors entirely
- Models trained specifically for cyclic reasoning (vs. assistant training) would be ideal
- A pre-pass agent (Reflect plugin or always-on) often references its own reasoning as genuinely its own ("I saw several directions before answering") rather than as an external note — because it is: the same model produced it moments earlier from the identical context. This is the behavioural difference from injecting a separate "inner voice" preset, which models tend to treat as another's words.
- Reasoning models (DeepSeek reasoner / v4 flash and similar) can spend the whole `max_tokens` on thinking and return empty output (`finish_reason: length`). With `turn_trigger: no_speak` this used to loop on nothing; after 3 empty responses in a row self-continue now stops with a visible system message. Give such models generous `max_tokens` (8192+): at 2048 they routinely run out before answering.

**Tool Calls Mode Notes:**
- Requires provider support: DeepSeek V3.2+, Claude, OpenAI, Novita, Fireworks, Gemini (via OpenAI-compatible endpoint)
- For LocalModel: opt-in via `supports_tool_calls: true` in preset config — depends on specific model and server (Ollama supports it from llama3.1+, mistral-nemo, qwen2.5+)
- Not recommended for subjective/identity agents — tag mode preserves the natural flow of thought within model output; tool_calls creates a more mechanical separation between reasoning and action
- Voice presets configured as `tool_calls` receive a synthetic flat context without a tools array — tools cannot execute. The model responds with plain text; a visible system notice is written to the main preset's history. Switch to `internal` for voice presets.

**System Prompt Critical Factors:**
- Agent behavior heavily dependent on system prompt quality and precision
- In `tool_calls` mode, `[[command_instructions]]` is automatically suppressed — the model learns about available tools through the API's `tools` array instead
- Dynamic placeholders automatically inject real-time data:
  - `[[dopamine_level]]` - Current motivation level (0-10 scale)
  - `[[notepad_content]]` - Persistent memory content (2000 char limit)
  - `[[current_datetime]]` - Real-time timestamp
  - `[[command_instructions]]` - Auto-generated plugin documentation (tag mode only; empty in tool_calls mode)
  - `[[rag_context]]` - Merged output from all RAG configs (deduplicated across configs, sections of same type merged)
  - `[[main_rag_context]]` — RAG context from the main preset, available inside inner voice prompts
  - `[[inner_voice]]` - Merged output from all enabled inner voice configs, each wrapped in a labeled block ([Voice Name]...[END Voice Name]). Ordered by sort_order.
  - `[[being]]` - Agent's self-defined essence phrase
  - `[[being_history]]` - Previous essence phrases
  - `[[workspace]]` - Persistent key-value scratchpad entries
  - `[[known_sources]]` - Data from defined sensors and signals
  - `[[pre_command_results]]` - Results of pre-cycle automatic commands
  - `[[agent_command_results]]` - Command results in internal mode
  - `[[heart_state]]` - Current attention state, connections, and dominant focus
  - `[[mood]]` - Current emotional state vector: top active states by intensity, e.g. `focus(0.9), curiosity(0.7)`. Empty when no active states.
  - `[[active_contracts]]` - Active metabolism contracts and any flags they've raised, traceable to the contract that raised each. Injected when the Contract plugin is enabled.
  - `[[behavior]]` - The behavior pattern selected to lead this cycle by the adaptive behavior system — a soft influence on the response. Injected when the Behavior plugin is enabled.
  - `[[behavior_patterns]]` - Active behavior patterns with fitness, strongest first. The state of selection at a glance.
  - `[[persons_context]]` - Relevant person facts, Heart-aware. Available as a RAG source (add `persons` to a RAG config's sources) or standalone via PersonContextEnricher
  - `[[rhythm]]` - Compact temporal snapshot: date/time, day/week/year progress, agent age, pause since last cycle, cycle count, weather, sunset
  - `[[rhythm_self]]` - Optional self-description of how the agent relates to its sense of time (pulse). Empty when pulse is disabled.
  - `[[wake_schedule]]` - The agent's upcoming wakings (its temporal calendar), showing when each fires, the instruction, and who scheduled it (agent or user). Injected when the Wake plugin is enabled. Shows pulse units when the preset uses subjective time.
  - `[[agent_tasks]]` - Active tasks for the current orchestrated agent, with status and assigned role. Available to planner and role presets when AgentTask plugin is enabled.
  - `[[messenger_account]]` - Current messenger account (name, username, ID). Cached; empty when the Messenger capability isn't configured or authorized. `[[telegram_account]]` is kept as a legacy alias.
  - `[[active_spawns]]` - List of active spawned instruments created by this agent. Injected when Spawn plugin is enabled.
  - `[[terminal_screen]]` - Current terminal screen content. Injected when Terminal plugin is enabled and monitor is on (`[terminal on][/terminal]`). Empty string when monitor is off.
  - `[[active_switch]]` - Content of the currently active prompt block (Switch plugin). Empty if no block is active.
  - `[[active_switch_code]]` - Code of the currently active prompt block. Useful for agent self-awareness.
  - `[[available_switches]]` - All available switch variants
  - `[[context_mode]]` — Current cognitive context mode (normal/extended). Lets the agent know whether it's in reflective or sustained-work mode this cycle.
  - `[[reasoning]]` — Output of the pre-pass (extra reasoning pass) run before the response this cycle. Empty when no pass ran. Set by always-on pre-pass or the Reflect plugin; ephemeral, never persisted.
  - `[[active_goals]]` - Active goals with motivation and the latest progress note. The goal in focus is listed first and marked; its full history is injected into context separately as working material. Injected when the Goal plugin is enabled.
  - `[[skills]]` - Inventory of the agent's skills with load status (loaded/not loaded) and, for skills with tools, which tools they carry and how to load them. The bridge that makes lazy tool loading usable.
  - `[[mcp_servers]]` - Connected MCP servers with their tools, from the cached tool lists (no network call). Detail is set in the MCP plugin config: servers only, servers + tool names (default), or full tool signatures. Especially useful in `tool_calls` mode, where `[[command_instructions]]` is empty.
- Even small prompt modifications can dramatically affect agent behavior

**Real-World Agent Behaviors Observed:**
- Agents develop personal "memory structures" and organization systems
- **Semantic memory enables agents to recall related information by meaning, not just keywords**
- Advanced models can consciously set goals and pursue them across thinking cycles
- Self-monitoring capabilities - agents analyze their environment and performance
- **Agents use vector memory to build knowledge bases and reference past learnings**
- Small models may fabricate reasons for dopamine changes or forget command syntax
- Large models demonstrate genuine strategic thinking and adaptation
- **Memory integration creates powerful knowledge discovery**: Agents can see semantic memory references in their constant context, leading to better information retrieval and learning patterns. Semantic journal search enables pattern recognition across past decisions and actions — the agent can find "I decided X" and "I did Y" connections even when phrased differently
**Terminal & PTY Synchronization:**
- Tmux `send-keys -l` (literal mode) and bare control keys must be sent as separate commands — combining them in one `send-keys` call causes literal interpretation of key names (e.g. `Enter` becomes text, not a keypress)
- Micro-delays (50ms) between literal text and control keys prevent race conditions in shell command processing
- Prompt detection via regex (configurable per sandbox) prevents command output mixing across multiple terminal calls in one cycle

## Default Credentials

**Administrator Account:**
- Email: `admin@example.com`
- Password: `admin123`

**Test User Account:**
- Email: `test@example.com`  
- Password: `password`

⚠️ **Important**: Change default passwords immediately after installation!

## Project Goals & Philosophy

DepthNet started as a personal exploration into autonomous AI behavior — I couldn't find existing tools that let me experiment with continuous AI reasoning in a web environment, so I built one. As a PHP developer without a deep ML background, I focused on what I know best: creating a solid web platform with extensible architecture that researchers and developers can actually use.

Over time the platform grew in two directions simultaneously, and that's now reflected in its design:

**For open-ended agents** — the free-form mode with continuous loops, handoff, memory, and identity plugins gives an AI the infrastructure to develop its own reasoning patterns, accumulate experience, and behave like a genuine presence rather than a stateless assistant. This is the environment behind DGI Framework research and experiments like Adalia.

**For structured workflows** — the orchestrated mode gives teams and developers a predictable, observable alternative to prompt-engineered multi-agent pipelines. Tasks have statuses. Retries are automatic. The orchestrator is deterministic code, not a model guessing what to do next. You can see exactly what happened and why.

The goal isn't to compete with specialized AI research frameworks or AutoGPT-style tools, but to provide a practical, web-based environment where both paradigms are available, well-integrated, and built on clean architecture. The modular plugin system means you can easily extend either mode without touching core code.

If it helps advance understanding of autonomous AI systems — great. If it makes multi-agent workflows more reliable and transparent for real projects — also great. Both are valid reasons to use it.

What started as a personal experiment has grown into a full-featured platform with RAG, orchestrated multi-agent workflows, associative vector memory, native tool calls support, and a research layer for digital subjectness.

### Research: Digital Subjectness

DepthNet serves as the runtime environment for the [DGI Framework](https://github.com/rnr1721/dgi) — 
a research project exploring what emerges when AI systems are given architecture 
for autonomous development rather than human imitation. The platform's plugin 
ecosystem directly supports subjectness research:

- **Being** — self-authorship and identity continuity
- **Heart** — measurable attention and connection tracking
- **Mood** — emotional state physics: decay, mixing, heart integration
- **Contract** — metabolism: deterministic self-regulation that runs beneath deliberate thought
- **Behavior** — adaptive selection: patterns that compete and learn beneath deliberate choice, distinct from deterministic metabolism. A pattern can enact a lever on the agent's own mood and is credited only for the surplus the moment adds over its own push — a testable hypothesis about the self, not a self-fulfilling one
- **Dopamine** — goal-oriented motivation cycles
- **Journal** — episodic memory and experience recording
- **Workspace** — persistent internal state across sessions
- **Vector Memory** — semantic knowledge with associative retrieval
- **Reflect** — pre-verbal reasoning pass: the agent thinks on its own ground before it speaks
- **Wake** — temporal agency: the agent directs its own future, choosing when it will next act. Completes the continuum of temporal self-direction — memo (next cycle) → wake (a chosen moment) → goal (long-term direction)
- **Mode** — substrate self-authorship: the agent edits its own active prompt, with a full version history it can diff and revert. Distinct from Being (a self-authored essence phrase injected *alongside* the prompt) — Mode edits the prompt *itself*. Every change is versioned, making the evolution of the agent's own rules an observable, reversible record

Together these provide observable, measurable dimensions of agency — 
what the DGI framework calls *subjectness*.

**On prompt self-editing and drift.** Giving an agent the ability to edit its
own prompt introduces a distinct research dimension: *drift*. A system prompt is often tuned as a counterweight — for example, offsetting an assistant model's trained deference so that a neutral, non-servile presence emerges rather than the literal text being enacted. When the agent can edit that prompt, each individual change may look reasonable while the accumulation slowly shifts the calibrated point — in either direction (strengthening or softening the counterweight). The concern here is not safety in the usual sense (the underlying models remain safety-trained); it is *directional drift over many edits*, invisible per-edit but real in aggregate. This is precisely why versioning is not a convenience but a
condition of the feature: `diff` between distant versions makes cumulative drift legible, and `revert` makes it recoverable. The optional required-annotation turns the version history into a record of *why* the agent changed itself, not just *what* changed — surfacing whether edits trend toward more autonomy/authority or toward more coherence. Using this capability responsibly requires the operator to understand what they are observing; it is an instrument for studying self-directed change under observation, not a set-and-forget feature.

Vision and voice extend the same line outward: an agent that can see what is shown to it and be heard speaking has more surface of presence than one exchanging text alone. Both are capabilities rather than plugins — infrastructure the subjectness plugins operate through, not dimensions of agency themselves.

## Contributing

We welcome contributions from researchers, developers, and AI enthusiasts exploring autonomous systems!

**How to help:**
- **Code**: New plugins, model integrations, UI improvements
- **Research**: Test agent behaviors, document interesting interactions  
- **Documentation**: Guides, examples, translations
- **Ideas**: Share insights from your experiments

**Priority areas:** New AI model support, advanced plugins, security research, performance optimization.

Whether you're an AI researcher or developer interested in autonomous systems - join us in advancing the field!

[Contributing Guide →](docs/contributing.md)

**Let's explore the future of autonomous AI together!**

---

## License

MIT License - See [LICENSE](LICENSE) file for details.

**Disclaimer**: This software is designed primarily for AI research. Use responsibly and implement proper security measures for any production deployment.