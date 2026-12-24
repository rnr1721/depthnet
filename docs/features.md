# Features in depth

The full feature reference. For the short overview see the [README](../README.md).

## Core Concept

DepthNet enables autonomous AI agents through:

- **Continuous Reasoning**: Agents operate in persistent thinking loops beyond simple request-response
- **Messenger**: Agents can be reached through a real messenger account — Telegram today (MTProto user account via [tgcli](https://github.com/rnr1721/tgcli), not Bot API), with the provider abstraction open for others. Configured per preset as a capability, including interactive login (phone → code → 2FA) right in the preset UI. Incoming messages are optional: off, whitelist, or everyone; groups ignored, mentions only, or all. A direct message or a mention acts as a call — it wakes a sleeping agent. Messages arrive as one marked user message per batch, or into the input pool in pool mode. Voice messages are transcribed through the preset's STT; photos are described through its Vision — or, with native vision, seen by the agent itself. Inbound text is never executed as commands. Delivery is at-least-once: the read cursor advances only after delivery. [→](capabilities/messenger.md)
- **Code Execution**: Direct execution of PHP, Python, Node.js code, shell commands, and API calls
- **Persistent Memory**: Cross-session knowledge retention and learning capabilities
- **Unified Memory (Knowledge)**: An optional single interface over all five memory subsystems. The agent states the *nature* of what it knows — episode, person, relation, skill, or note — and a deterministic router (no LLM in the loop) writes it to exactly one home, while recall fans out across every subsystem and merges the results. Distinct from RAG: RAG is a passive, pre-assembled retrieval layer; knowledge is active, driven by the agent on demand, and bypasses RAG entirely on read. Two input modes — the model emits the routing intent directly, or a lightweight formulator preset translates plain natural-language intent into it. Works for instrumental agents (a reliable remember/recall tool) and subjective ones (a single memory surface) alike — the difference is prompt and RAG config, not the mechanism. [→](plugins/knowledge.md)
- **Vector Memory with Associative Mode**: Two retrieval modes — standard (finds relevant memories) and associative (finds the most relevant memory, then expands to related ones for deeper context).
- **Service Capabilities**: Modular per-preset provider system for embeddings, vision, speech (STT/TTS) and messengers. GUI-driven configuration with per-driver config fields — no code changes needed to add new providers.
- **Vision**: Agents can perceive images — attached to chat, uploaded as documents, returned by MCP tools, opened in the browser, or arriving in messenger chats. Two modes per preset. **Described**: a dedicated vision provider (Claude or Novita) turns the image into text the agent reads. **Native**: the image itself goes to the preset's own multimodal model as an image block, so the agent looks with its own context and memory rather than reading another model's report — works with every engine (Anthropic blocks for Claude, `image_url` parts for the OpenAI-compatible ones) and in both tag and `tool_calls` mode. Native images stay visible for a configurable number of turns, then remain as a text trace (optionally with a one-time description in the agent's own words), so a looping agent doesn't re-pay for every picture on every cycle; images returned by tools reach the model with its next input. The capability Test sends a red square and passes only if the model really says *red* — a plain reply is not proof of sight. Configurable normalization (resize/format/quality) for both modes; MCP images can still be routed into the input pool as a known source, perceived as sensory state. When vision is not configured, no image content reaches the agent (no confabulation). [→](capabilities/vision.md)
- **Voice (STT/TTS)**: Agents can listen and speak. Speech-to-text and text-to-speech are separate per-preset capabilities, each with its own provider — browser (Web Speech API, zero config) or any OpenAI-compatible endpoint. An optional bundled container runs faster-whisper and Piper locally, so nothing spoken to or by an agent leaves the host. Because the two capabilities are independent, they combine: browser recognition keeps hands-free wake-word dialogue working while a local neural voice handles output. Server-side providers work outside the browser entirely, so a voice message from any channel can be transcribed into the agent's input and replies synthesized back. Telegram voice messages via the Messenger capability. [→](capabilities/text-to-speech.md)
- **RAG (Retrieval-Augmented Generation)**: Multi-config RAG pipeline — attach one or more RAG presets to any agent, each with its own sources, retrieval mode, and limits. Results are deduplicated across configs and merged into a single unified `[[rag_context]]` block, with sections of the same type from different configs combined into one. Each config also writes its own system message to the chat for per-config visibility; failures appear as `[RAG ERROR — <preset>]` messages so operational issues are immediately visible. Sources per config: vector memory (flat or associative), journal, skills (experience skills only; a loaded skill is never repeated), persons, ontology, files. Queries formulated by the RAG model can carry `time:` and `domain:` prefixes — temporal scoping and domain selection become part of the query formulation, not a separate config axis. The first (primary) config supports agent-queued queries via the RAG Query plugin; secondary configs always use model-formulated queries. Configs are ordered via drag-and-drop in the UI. Assembly is cached across silent cycles and prewarmable configs can be warmed in the background after the agent speaks, so heavy retrieval doesn't re-run every cycle or block the next response. [→](memory/RAG.md)
- **MCP Integration**: Connect external Model Context Protocol servers per-preset, giving agents access to GitHub, databases, APIs and any other MCP-compatible service. Built for the model's side of the table: tools are shown as compact signatures (`create_issue(owner: string, title: string, labels?: string[])`, ⚠ for destructive ones), a full argument schema is one `schema` call away, and the connected servers can sit in the prompt via `[[mcp_servers]]` (names only, or full signatures). In `tool_calls` mode the real server keys are offered as an enum and arguments travel as a JSON object, not as JSON escaped inside a string. Errors are written to be acted on — the available servers, "did you mean" for a mistyped tool, the expected signature for wrong arguments — and every hint is phrased in the syntax the preset actually uses (tags or tool calls). Tool-level failures (`isError`) are reported as errors without marking the server unhealthy; long results are capped with a note. Sessions follow the spec (`Mcp-Session-Id`, re-initialize on expiry). Images returned by tools are seen by the agent natively or described, per the Vision capability. [→](plugins/mcp.md)
- **Multi-Source Input (Pool Mode)**: Two input modes — `single` (classic user message) and `pool` (aggregates messages from multiple sources into a JSON payload, cleared on send). In loop mode, user and other source messages accumulate in the pool and are sent together on the next cycle
- **Inner Voice**: Multi-voice pipeline — attach one or more voice presets to any agent, each running independently and contributing a labeled block to [[inner_voice]]. Works in both single and loop modes. A separate cycle prompt preset can be configured for loop mode as an anti-loop mechanism — its output goes into the input pool rather than the system prompt.[→](memory/inner-voice.md)
- **Self-Motivation**: Internal reward system for goal-oriented behavior
- **Multi-User Interaction**: Users can interact with agents during their autonomous reasoning cycles
- **Sandbox Isolation**: Code execution in isolated Docker containers for enhanced security
- **Agent Handoff**: Seamless delegation between specialized AI presets within single workflows
- **Known Sources**: Named data sources (sensors, projections, signals) defined per-preset. Their values are excluded from the regular input pool JSON and instead injected into the system prompt via `[[known_sources]]`, allowing the agent to treat sensor data as part of its own context rather than incoming messages
- **Pre-Run Commands**: Automatic command execution before each thinking cycle via CommandPreRunner. Results available in the system prompt via `[[pre_command_results]]` — useful for gathering fresh data before each cycle without explicit agent action
- **Document Manager**: File storage layer for agents — upload PDFs, spreadsheets, code and text files, chunk and index them for semantic search. Files live in Laravel storage (read-only reference) or directly in the sandbox (full agent access). Integrates with the RAG pipeline as a source (files in RAG config sources). Agents can search, inspect and delete files via the documents plugin. [→](plugins/documents.md)
- **Code Plugin**: Structured filesystem access with code intelligence (LSP). Navigate directory trees, read files with precise line control, search by text, apply targeted edits via replace/patch/batch, and understand code through symbols, references, hover, definition, and diagnostics — all without rewriting entire files. Paths are auto-normalized (tilde expansion, `../` collapse, key prefix stripping). Includes file size caps and structured error reporting [→](plugins/code.md)
- **Auto-Handoff Chains**: Presets can be configured with `preset_code_next` to automatically hand off to the next preset after every response, enabling pipeline workflows without prompt engineering
- **LLM Orchestrator (Spawn Plugin)**: Agents can dynamically create, manage, and communicate with ephemeral child presets ("spawns") at runtime — without human intervention. An agent writes a system prompt, spawns an instrument, delegates a task via handoff, and kills it when done. Spawns are stateless by default (no identity, memory, or personality plugins), but can be configured freely. This enables model-driven orchestration as an alternative to the deterministic   orchestrator — flexible and dynamic, with the agent itself deciding decomposition and delegation. [→](plugins/spawn.md)
- **Multi-Agent Parallel Execution**: Multiple presets can be run in a loop simultaneously, independently of each other
- **Orchestrated Agent Workflows**: Structured agents with a planner preset and named roles (executor, critic, validator). A deterministic orchestrator manages task lifecycle — pending → in_progress → validating → done — without relying on prompt engineering for routing. Optional per-role validators retry or escalate tasks automatically. See [Orchestrated Mode](workflows.md#orchestrated-agent-mode).
- **Native Tool Calls**: Presets can operate in `tool_calls` mode where plugin schemas are sent to the provider API and the model invokes plugins through the provider's native mechanism instead of tag syntax. Supports all major providers. See [Command Execution Modes](#command-execution-modes) below.
- **Context Modes**: Per-preset dual context profiles — normal (short context, full RAG; reflection and conversation) and extended (long procedural context, filtered RAG; sustained work with stateful plugins like browser, terminal, sandbox). The agent switches automatically via a hysteresis detector: cycles that invoke stateful plugins build a work-streak that flips the profile after sustained activity and reverts it once work stops. RAG configs are tagged per-mode (normal/extended/both) so heavy associative retrieval can be silenced during task execution. Off by default — set an extended context limit to enable. Current mode visible via [[context_mode]].
- **Episode-Aware Context Window**: History is assembled by meaning, not by count. Messages are grouped into cycles (one input + everything the agent did in response) and episodes (from a real input — user, API, handoff, recap — to the next one, or until the agent speaks). The window never starts mid-cycle; recent episodes go in whole, older ones as a single outline row (time, input → reply, tools used), so the agent always sees the shape of what came before. When the current task outgrows the budget, its opening input stays pinned with a note on how many cycles are skipped, followed by the latest steps. Empty cycles (a continuation answered with nothing) are dropped. `max_context_limit` is the budget; a whole episode may overshoot it by about a quarter rather than be cut.
- **Context Compaction & Mode-Aware Prompts**: Agents fold closed conversations into first-person recaps and clear the working window — staying continuous without carrying raw history through every cycle (faster tool work, less prompt noise, less forgetting). The recap is kept in the journal, and the raw folded messages stay in the database — the agent can read any fold back with `unfold`. Prompts can be tagged to auto-activate per context mode (a lean prompt while working, a reflective one while conversing). [→](memory/compression.md)
- **Desk**: A prompt has a second field next to the system message, with the same placeholders. The system message is who the agent *is*; the desk is what it has before its eyes *now* — memo, RAG, clock, sensors, the goal in focus. It is rendered anew every cycle and sent at the end of the request, right before the last message. Providers cache a request only up to the first thing that changed, so data kept in the system message makes the whole history cost full price every cycle; on the desk it costs only itself. Each prompt has its own desk, so normal and work mode can show different things. Never stored in the history, not versioned; an empty desk changes nothing
- **Lazy Tool Loading (Skills)**: Tools can be attached to skills and hidden from the agent's tool schema until the relevant skill is loaded — cutting cognitive load without ever blocking a capability (hiding ≠ blocking). The agent sees an inventory of its skills with load status via `[[skills]]`, brings a skill into context with an explicit `load` command (by number or name), and its tools appear; a skill's full knowledge is injected into context while loaded. Tool-bearing skills auto-unload after several idle cycles to keep the list lean; the same tool can belong to several skills. Complements the Knowledge plugin: Knowledge is the content channel, the Skill console is the load channel. [→](plugins/skill.md)
- **Standard Skills (agentskills.io)**: Drop a standard `SKILL.md` skill folder (the open format used by Anthropic's skills and others) into the library `shared/skills/<name>/` and connect it to any preset from the Skills manager. DepthNet also ships its own skills for its tools in `resources/skills/` (MCP, coding, terminal, browser, messenger); a user folder with the same name overrides a bundled one, so customising means copying, not editing the original. A skill can declare the DepthNet tools it carries (`metadata.depthnet-tools`) — they are hidden until it is loaded, and follow the file on refresh until you edit them. The SKILL.md is imported as a regular, read-only skill, cut into items by its sections; its scripts and reference files stay in the library. When the agent loads the skill (or reads its files with `skill read`), the whole folder is delivered into the preset's sandbox at `~/.skills/<name>`, and a header tells the agent where it is, how to install packages in *this* sandbox, and which DepthNet tools stand for the skill's "bash"/file instructions. Skills also split into **experience** (what the agent learned itself — reaches it through RAG) and **classic** (instructions you hand it — brought in deliberately by loading); loaded skills never repeat through RAG. The inventory shows each skill's size and how long a loaded one has sat unused, compaction recaps list what is still loaded, and a cap evicts the least recently used skill. [→](plugins/skill.md)
- **Archive — memory with sources**: Every note, journal entry and fact about a person remembers the thinking cycle it was written in. The agent can go from a memory back to the original conversation, read what was really said, and correct itself. Old records without a link are placed by time, marked as approximate. [→](plugins/archive.md)
- **Old Messages**: Per preset — keep everything (default), clear only the stored copies of the system prompt, or delete messages older than N days (handy for RAG formulators and other helpers). Never by age alone: the latest messages and everything not folded yet stay, so an agent that was silent for months still wakes up with its context. Memory is not touched. Runs hourly; `php artisan messages:clean --dry-run` shows what would go
- **Token Usage & Cost**: Every model call is recorded — which agent it was for, what it went on (answer, RAG queries, voices, compaction, background work), input, output, and how much of the input came from the provider's cache. *Admin → Token usage* shows it by agent, purpose, model and day, for all agents or for one; the link opens it for the preset currently selected in the chat. Prices are entered by hand (USD per 1M tokens, with templates to start from) and dated: a price change is a new entry, so past days keep the price they were billed at. Peak-hour pricing is supported (weekly windows, timezone, holidays, multiplier); OpenRouter's own reported cost is used as is. A call without a price counts as *unknown*, never as free. After changing prices for older periods run `php artisan usage:recalculate`.
- **Goal Focus**: The agent separates *what it wants* from *what it is doing now*. All active goals stay in the system prompt as intentions via `[[active_goals]]`; one goal can be put in focus with an explicit `focus` command, and its whole progress history — why, since when, every note, how long since the last step — is injected into context as working material, the same way loaded skills are. The focused goal is listed first and marked; progress notes and status changes default to it, so recording progress is cheap. It survives context compaction (the watchdog also tells the compressor which goal is in focus), and is released automatically when the goal is done, paused or dropped. No timeout — staleness is shown to the agent, the decision is its own. [→](plugins/goal.md)
- **Pre-Pass Reasoning**: An optional extra generation over the full assembled context *before* the main response. The agent reasons first on the same ground (history, RAG, inner voice, mood) it will answer from, and sees that reasoning via `[[reasoning]]`. Runs every cycle (always-on per preset) or on demand when the agent itself invokes the Reflect plugin. Output is ephemeral — never written to history or memory. Neutral by design: the preset's pre-pass instruction sets the character, from step-by-step planning for working agents to pre-verbal reflection for subjective ones. [→](plugins/reflect.md)
- **Preset & Agent Exchange** — portable import/export of complete presets and agents between instances. Secrets are automatically stripped; no lived state (memory, vectors, dialogues) travels. Two-step import with preflight validation ensures integrity. [→](exchange.md)
- **Live Agent Status**: The chat shows what the agent is doing *right now* — preparing, compacting, assembling context, RAG (query formulation, search; silent / warm / cold assembly), inner voices, cycle impulse, pre-pass reasoning, generation with the model name, each tool call — with elapsed time per phase and a timeline of the current or last cycle. Each model call reports its token usage (`11k↑ 790↓`), per step and per cycle. Queued, stopping, sleeping (with time to the next cycle), retrying and error states are shown explicitly. Admins see the full timeline; regular users see only the agent state.
- **Resilience to Unstable Networks**: Transient provider failures (connection drops, timeouts, 429, 5xx, 529 overloaded) are retried twice: quickly at the HTTP level inside the engine, and — if the call still fails — the whole cycle is rescheduled with exponential backoff, also for unattended wakes when nobody is watching. Fatal errors (bad key, exhausted quota, invalid request) are not retried. A failed cycle can be retried manually from the chat with one button; a pending automatic retry can be run immediately. All built-in engines share one retry policy (`ai.global.retry`).
- **Observability (OpenTelemetry)**: Optional, off by default. DepthNet emits standard OTLP — one trace per agent cycle (`invoke_agent` → context → RAG → voices → `chat {model}` → `execute_tool {plugin}`) and metrics for cycle and phase duration, token usage by model / preset / phase, and HTTP retries. Attribute names follow the OpenTelemetry GenAI semantic conventions. Only structure, timing and token counts are exported — never prompts, responses or memory content. Point `OTEL_EXPORTER_OTLP_ENDPOINT` at any OTLP backend, or run the bundled single-container Grafana stack with a ready-made dashboard; raw data for research is a Collector config away. [→](../deploy/observability/README.md)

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


### UI Features
- **Responsive Design**: Works seamlessly on desktop and mobile
- **Thinking Visibility**: Toggle between seeing all thoughts vs. responses only
- **Dark/Light Themes**: Customizable appearance with user preferences
- **Live Status Bar**: Current phase of the agent's cycle with timing, token usage and a timeline; manual retry of failed cycles
- **Message Composer**: Markdown toolbar with preview, emoji picker, keyboard shortcuts (Ctrl+B / I / E); messages are sent without a page reload and a per-preset draft survives reloads
- **Markdown Rendering**: Code blocks with language label and copy button, tables, safe rendering of raw HTML as text
- **Log Viewer** (admin): Laravel logs in a chat tab — level filter, search, live follow
- **Voice Interface**: Per-preset speech capabilities — browser Web Speech API (zero config) or a local Whisper + Piper container, mixable in any combination. Hands-free spoken dialogue on desktop (wake word = preset code), push-to-talk on mobile. [→](capabilities/text-to-speech.md)
