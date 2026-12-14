# DepthNet

![PHP Version](https://img.shields.io/badge/PHP-8.4%2B-777BB4?style=flat-square&logo=php)
![Laravel](https://img.shields.io/badge/Laravel-12.0-FF2D20?style=flat-square&logo=laravel)
![License](https://img.shields.io/badge/License-MIT-green?style=flat-square)
![Self-hosted](https://img.shields.io/badge/Self--hosted-Docker-2496ED?style=flat-square&logo=docker)
![MCP](https://img.shields.io/badge/MCP-supported-blue?style=flat-square)

**A self-hosted platform for persistent AI agents — memory, tools, schedules and messengers built as one system.** | v1.0.0

DepthNet runs AI agents that don't forget you after the chat window closes. An agent remembers people, facts and past events, works with real tools (code sandbox, terminal, browser, MCP servers), answers you in Telegram or by voice, wakes itself up on a schedule, and keeps working on its goals between your messages.

Most agent setups are assembled from parts: one library for memory, another for tools, a cron job for scheduling, a bot wrapper for the messenger. DepthNet takes the other approach — everything is designed to work together as **one system**, configured from a web UI, running on your own server, with the model provider of your choice.

<a href="docs/screenshots/welcome.png">
  <img src="docs/screenshots/welcome.png" alt="DepthNet interface" height="300">
</a>

## What you can build

- **A personal assistant in Telegram** that knows who you are, remembers what you told it last month, and can be reached like any contact — text, voice messages, photos.
- **A coding or research agent** with its own Docker sandbox, persistent terminal and browser, working on a task across many cycles without losing its place.
- **A home agent** connected to Home Assistant — reads sensors, looks through cameras, raises alerts.
- **Scheduled agents** that wake up on their own: a morning review, a check every 6 hours, a follow-up in two days.
- **Multi-agent pipelines** — planner, executor and validator roles under a deterministic orchestrator with retries and a task table you can watch.
- **Long-running autonomous agents** with identity, mood and self-authored goals — for research into AI agency and anyone curious what an agent becomes with time.

Same platform, same plugins — the difference is the preset and the prompt.

## Key features

**Memory that lasts**
- Persistent notes, episodic journal, semantic vector memory with associative recall, people with aliases, a world-model graph
- One `knowledge` tool over all of them — the agent says *what kind* of thing it knows, a deterministic router stores it
- Multi-config RAG, context compaction into first-person recaps, episode-aware context window

**Tools that do things**
- Code execution in isolated Docker sandboxes (PHP, Python, Node.js, shell), persistent tmux terminal, LSP-aware code editing
- Persistent Playwright browser that survives between cycles
- Any MCP server per agent; document storage with semantic search
- Standard `SKILL.md` skills (agentskills.io format) and lazy tool loading — tools stay hidden until a skill needs them

**Channels**
- Telegram through a real user account (not a bot), with voice and photo understanding
- Voice: browser speech or a bundled local Whisper + Piper container — nothing leaves your host
- Vision: native (the model sees the image itself) or described by a vision model
- REST API with a multi-source input pool for sensors and external systems

**Autonomy**
- Continuous thinking loops or classic request–response, per agent
- Self-scheduled wakings (once, interval, daily, cron), goals with focus, Home Assistant events

**Models**
- Claude, DeepSeek, Qwen, Grok, OpenRouter, Novita, Fireworks, and local models (Ollama, LM Studio, any OpenAI-compatible API)
- Native tool calls or tag-based commands, per preset

**Operations**
- Docker setup with an interactive installer, live status of every agent cycle with token usage, automatic retries on flaky networks, optional OpenTelemetry with a ready Grafana dashboard
- Import/export of complete presets and agents between instances

→ [Full feature reference](docs/features.md)

## Quick start

Requires Docker, Docker Compose, Git and Make.

```bash
git clone https://github.com/rnr1721/depthnet.git
cd depthnet
chmod +x ./docker/manager.sh
make setup            # interactive: URL, timezone, DB password
make browser-enable   # optional: browser for agents
make start
make logs             # first start builds for a few minutes
```

Then open your `APP_URL` and log in:

| Account | Email | Password |
|---|---|---|
| Administrator | `admin@example.com` | `admin123` |
| Test user | `test@example.com` | `password` |

⚠️ **Change both passwords right after the first login.**

Configure a model provider and its API key in the admin panel, pick or create a preset, start it, and talk to it.

Other ways to install: [Docker (full guide, production)](docs/installation/docker.md) · [Composer](docs/installation/composer.md) · [Manual](docs/installation/manual.md) · [Reverse proxy](docs/installation/reverse-proxy.md) · [Observability](deploy/observability/README.md)

> Without Supervisor agents can't think autonomously — the Docker setup includes it. Sandboxed code execution needs the Docker installation.

## How it works

- A **preset** is an agent: a model, a system prompt, and a set of enabled plugins and capabilities.
- Each preset runs its own **cycle**: assemble context (history, memory, RAG) → call the model → execute the tools it asked for → store the results → repeat or wait for input.
- **Plugins** are the agent's tools (memory, sandbox, browser, goals, …). **Capabilities** are its senses and channels (vision, voice, Telegram, Home Assistant, embeddings).
- Agents can delegate to each other freely, or work as roles under a deterministic orchestrator.

→ [How agents work](docs/agent-concepts.md) · [Architecture](docs/architecture.md)

<a href="docs/screenshots/chat.png">
  <img src="docs/screenshots/chat.png" alt="Agent chat" height="300">
</a>

## Documentation

| Topic | |
|---|---|
| Core concepts | [How agents work](docs/agent-concepts.md) |
| Everything it can do | [Feature reference](docs/features.md) |
| Plugins and command syntax | [Plugins](docs/plugins/README.md) |
| Memory and RAG | [RAG](docs/memory/RAG.md) · [Compaction](docs/memory/compression.md) · [Inner voice](docs/memory/inner-voice.md) · [Ontology](docs/memory/ontology.md) · [Memory honesty](docs/memory/honesty.md) |
| Capabilities | [Telegram](docs/capabilities/messenger.md) · [Voice](docs/capabilities/text-to-speech.md) · [Vision](docs/capabilities/vision.md) · [Home Assistant](docs/capabilities/home.md) |
| Multi-agent | [Handoff and orchestrated mode](docs/workflows.md) · [Pipeline guide](docs/pipelines/orchestrator.md) |
| Prompts | [Reference prompts](docs/prompts) · [Placeholders and model notes](docs/observations.md) |
| Integration | [REST API](docs/api.md) · [Preset exchange](docs/exchange.md) · [Sandboxes](docs/sandboxes/manager.md) |
| Operations | [Security and roles](docs/security.md) · [Architecture and CLI](docs/architecture.md) |

## Built for any use

DepthNet started as a research platform for autonomous AI agents and grew into a general one. The same infrastructure serves a plain, reliable tool-using assistant and an open-ended agent that develops its own memory, goals and identity over time. You don't have to care about the second to use the first — but if you do, it's there: DepthNet is the runtime for the [DGI Framework](https://github.com/rnr1721/dgi), research into digital subjectness.

→ [Goals and philosophy](docs/philosophy.md)

## Security

Agents can run code and act on the web, so treat a DepthNet instance like a server you give a shell to. Code runs in Docker sandboxes, plugins default to safe mode, and inbound Telegram messages are never executed as commands — but harden any public deployment for your own risk profile. → [Security and roles](docs/security.md)

## Contributing

Plugins, model providers, UI, docs, translations, and reports from your own agents are all welcome. → [Contributing guide](docs/contributing.md)

## License

MIT — see [LICENSE](LICENSE).
