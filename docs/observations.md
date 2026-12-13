# Known challenges, prompts and placeholders

Notes from running agents on real models, plus the full list of prompt placeholders.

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
