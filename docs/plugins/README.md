# Plugins

Every tool an agent can use is a plugin. Each one is enabled and configured per preset in the UI.

## Advanced Plugin System

**Built-in Plugins:**

| Plugin | Description | Docs |
|---|---|---|
| **Sandbox** (`run`) | Execute PHP, Python, Node.js, and shell commands in isolated Docker containers. Requires a sandbox assigned to the preset. | [→](sandbox.md) |
| **Terminal** (`terminal`) | Persistent interactive terminal (tmux) inside the sandbox. Working directory, running processes, and shell history survive between cycles. Supports special keys (`C-c`, `F10`, `Up`, etc.) for interactive programs, mixed input mode (`text | Enter`), and configurable prompt detection patterns for command synchronization. Monitor mode auto-injects screen via `[[terminal_screen]]`. Built with literal text mode (`send-keys -l`) for safe handling of special characters, pipe-aware parsing (shell pipelines vs mixed mode disambiguation), and micro-delay timing for reliable PTY synchronization. |
| **Shell** | Run shell commands directly on the host as the PHP process user. Use only for trusted operational tasks — prefer Sandbox for code execution. | [→](shell.md) |
| **Memory** (`memory`) | Persistent flat notepad injected into every cycle via `[[notepad_content]]`. Best for identity anchors, rules, and always-visible facts. Supports export/import. | [→](memory.md) |
| **Workspace** (`workspace`) | Persistent key-value scratchpad for structured working state — plans, drafts, intermediate results. Accessible via `[[workspace]]`. | [→](workspace.md) |
| **Knowledge** (`knowledge`) | **Facade over the five memory plugins below** (journal, vectormemory, ontology, person, skill) — one tool for remember / recall / relate / forget; a deterministic router picks the home. Enable to replace the five separate tools with one interface. | [→](knowledge.md) |
| **Vector Memory** (`vectormemory`) | Semantic memory with TF-IDF and dense embedding search. Two retrieval modes: flat top-K and associative graph traversal. Organised into agent-managed domains. Supports temporal filtering, circadian (pulse) filtering, cross-domain bridges, defragmentation, export/import, and embedding backfill. | [→](vector-memory.md) |
| **Document Manager** (`documents`) | File storage and semantic search for agents. Upload PDFs, images, spreadsheets, code and text — files are chunked and indexed automatically. Two storage modes: Laravel storage (read-only reference) or sandbox (full agent access). Integrates with RAG pipeline as a `files` source. | [→](documents.md) |
| **Journal** (`journal`) | Episodic memory chronicle. Records typed, timestamped events (actions, decisions, errors, reflections) with semantic and temporal search — ISO dates, calendar months/years, ranges, and multilingual relative keywords (`yesterday` / `вчера` / `last week`). | [→](journal.md) |
| **Archive** (`archive`) | From a memory back to the conversation it came from: what was really said when a note, an episode or a fact was written. Comes with the `direct-memory` skill, so it takes no context until needed. | [→](archive.md) |
| **Skill** (`skill`) | Structured knowledge base of named skills with items, semantically searchable via TF-IDF. Also provides **lazy tool loading**: a skill can carry tools that stay hidden from the agent until it loads the skill, keeping the tool list lean. Loading is explicit (`load`/`unload`/`list`); hidden ≠ blocked. Visible via `[[skills]]`. Imports **standard SKILL.md skills** from the library (your `shared/skills/` plus the skills bundled in `resources/skills/`); `read` lists and reads their files, and their folder is delivered into the sandbox on use. | [→](skill.md) |
| **Person** (`person`) | Structured memory for people — facts, aliases, semantic search. Aliases stored as `Primary / Alias1 / Alias2`. Heart-aware via `[[persons_context]]`. | [→](person.md) |
| **Goal** (`goal`) | Persistent goal tracker with progress history and statuses (active / paused / done / dropped). Active goals always visible via `[[active_goals]]`. One goal can be put **in focus**: its full progress history is injected into context as working material, survives compaction, and is released automatically on done / pause / drop. | [→](goal.md) |
| **Wake** (`wake`) | Temporal agency — the agent schedules its own future wakings. A wake is a temporal handoff from the agent-now to the agent-later: an instruction left for a specific moment (once, interval, daily, or cron), fired by an external tick so a sleeping agent can be woken from rest. Optional pulse-unit scheduling when the preset uses subjective time. The agent can inspect, cancel, and edit its own calendar; the user can design schedules via admin CRUD. Both surface in `[[wake_schedule]]`. | [→](wake.md) |
| **MCP** (`mcp`) | Connect any Model Context Protocol server per-preset. Supports Streamable HTTP (MCP spec 2025-03-26) and legacy SSE (2024-11-05). Tools are listed as signatures; `schema` shows one tool's full argument schema; `[[mcp_servers]]` puts the servers into the prompt. Agent can optionally connect/disconnect servers autonomously (whitelist matches domains and their subdomains; local and private hosts only when whitelisted). | [→](mcp.md) |
| **Messenger** (`messenger`) | Act through the preset's messenger account (Messenger capability; Telegram via [tgcli](https://github.com/rnr1721/tgcli)) — read/send, dialogs, contacts, unread, search, chat info, mark read, and `media` to hear a voice message or see a photo via the preset's STT/Vision. Per-preset session isolation. | [→](messenger.md) |
| **Code** (`code`) | Structured sandbox filesystem access with LSP code intelligence. Navigate, read, search, edit (replace/patch/batch), plus symbols, references, hover, definition, diagnostics. Requires sandbox. | [→](code.md) |
| **Browser** (`browser`) | Persistent Playwright browser with session memory surviving across thinking cycles. Returns numbered page snapshots — the agent acts on elements by number. Auto-snapshots after each action. Direct image links are seen natively or described via the Vision capability. Requires `browser` Docker profile. | [→](browser.md) |
| **Draw** (`draw`) | Pictures the agent makes and sees: `generate` with an image model (the [Draw capability](../capabilities/draw.md)) or `svg` — the agent writes SVG and the server renders it, free and entirely its own work. Every picture is kept under a number (`show`, `source`, `list`). The bundled `drawing` skill carries the tool. | [→](draw.md) |
| **Dopamine** (`dopamine`) | Self-motivation system. Agent rewards/penalises itself; level visible via `[[dopamine_level]]`. Optional auto-decay. | [→](dopamine.md) |
| **Heart** (`heart`) | Attention and connection engine. Tracks named connections, emotional signals, dominant focus, and gravity. State visible via `[[heart_state]]`. Not an emotion simulator — a measurable attention system. | [→](heart.md) |
| **Ontology** (`ontology`) | World-model graph — temporal property graph of entities and relationships. Stores durable facts about people, places, concepts and how they connect over time. Integrates with RAG pipeline as an `ontology` source. | [→](ontology.md) [→](../memory/ontology.md) |
| **Being** (`being`) | Self-authorship. Agent writes its own essence phrase, injected at the top of the next cycle via `[[being]]`. History via `[[being_history]]`. | [→](being.md) |
| **Rhythm** (`rhythm`) | The agent's own clock — temporal sense injected via [[rhythm]], plus an optional [[rhythm_self]] self-description of how the agent relates to its own time. Snapshot covers date/time, day-of-life and pulse position (subjective time unit, optional), cycle rhythm, day/week/year progress, weather, sunset/sunrise. Commands for past snapshots (at), intervals (diff), and elapsed time (since). Open-Meteo, no API key needed. | [→](rhythm.md) |
| **RAG Query** (`rag`) | Explicit RAG search control — agent queues specific queries for the next cycle. Queries support time:, domain: and (optionally) pulse: circadian filters, allowing the agent to retrieve memories from a specific window, domain, or part of day on demand. Applies only to the primary RAG config; secondary configs always use model-formulated queries. | [→](rag.md) |
| **Agent** (`agent`) | Lifecycle control — pause/resume thinking cycles, check status, request additional steps. | [→](agent.md) |
| **Speak** (`speak`) | Outbound communication channel — send visible messages to the interlocutor and delegate to other presets via handoff. Speaking is an action; the agent can speak and act in the same cycle. | [→](speak.md) |
| **Mode** (`mode`) | Work with the agent's own active prompt. Three independently-gated capabilities: **switch** between named prompt variants; **self-edit** the active prompt (targeted find/replace or full rewrite); and **versioning** — every content change is snapshotted, so the agent can view history, diff versions, and revert. `show` reveals the RAW prompt (placeholders un-rendered) — the exact source edits operate on. Changes take effect from the next cycle. Rewrite is off by default (a safeguard against wiping the prompt in one shot); optional required-annotation forces a rationale on every edit. | [→](prompt.md) |
| **Switch** (`switch`) | Conditional prompt block switching. Activates named text blocks inside a designated placeholder without replacing the full preset prompt. Useful for context-aware behaviour changes within a stable identity. | [→](switch.md) |
| **Reflect** (`reflect`) | Extra reasoning pass before responding. Runs one additional generation over the full current context before the main response; output is injected via `[[reasoning]]`. The agent thinks first, then answers. Character set by the preset's pre-pass instruction (analytical, deliberative, pre-verbal). Always-on per preset, or on-demand via this plugin. Ephemeral — never persisted. | [→](reflect.md) |
| **Mood** (`mood`) | Emotional state vector with decay physics. Agent maintains a weighted mix of arbitrary emotional states that decay over cycles, reinforce on attention, and mix simultaneously. State visible via `[[mood]]`. Integrates with Heart if both are active. | [→](mood.md) |
| **Contract** (`contract`) | Metabolism layer — cheap deterministic rules over the agent's own traces (journal, state vector) that raise flags when a threshold is crossed, with no thinking cycle. Four forms (THR_T, THR_C, ACC, DEC), four passive actions (set_flag, create_goal, nudge_state, inject_memo), reversible lifecycle (hypothesis → active → suspended). Contracts are data, authored by the agent at runtime, by config, or by template. Active contracts and raised flags visible via `[[active_contracts]]`. | [→](contract.md) |
| **Behavior** (`behavior`) | Adaptive behavior system — a population of competing patterns ("when X, lean toward Y") under selection pressure. Each cycle one pattern leads and all that triggered learn from the outcome via differentiated credit assignment. Triggers are structural (mood/pulse); immune patterns with a forced-activation quota are protected reservations that don't learn. A pattern may carry a **lever** — a small nudge to one mood dimension when it leads — and earns fitness only for the dimension's movement *beyond* its own push (the moment's surplus over the pattern's intention). Reversible lifecycle (hypothesis → active → retired). Active population and fitness visible via `[[behavior_patterns]]`. | [→](behavior.md) |
| **Agent Task** (`task`) | Task management for orchestrated workflows. Planner creates and assigns tasks to roles; roles complete or fail them; validators approve or reject. Orchestrator handles routing. Active tasks via `[[agent_tasks]]`. | [→](task.md) |
| **Spawn** (`spawn`) | LLM-driven orchestrator — dynamically create, manage, and communicate with ephemeral child presets ("spawns") at runtime. Agent writes a system prompt, spawns an instrument, delegates a task via handoff, and kills it when done. Spawns are stateless by default (no identity or memory plugins). Alternative to the deterministic orchestrator for flexible, model-driven task decomposition. Active spawns visible via `[[active_spawns]]`. | [→](spawn.md) |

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

<a href="../screenshots/plugins.png">
  <img src="../screenshots/plugins.png" alt="Main Interface" height="300">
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

<a href="../screenshots/chat.png">
  <img src="../screenshots/chat.png" alt="Main Interface" height="300">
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
