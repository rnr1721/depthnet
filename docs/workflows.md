# Multi-agent workflows

Two ways to make agents work together: free-form handoff and the deterministic orchestrator.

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
> If a pipeline just stops with nothing in the worker log, check these two first. Full setup and troubleshooting: [Pipeline guide → docs/pipelines/orchestrator.md](pipelines/orchestrator.md).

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

**[Full pipeline guide, role setup, and ready-to-use prompts → docs/pipelines/orchestrator.md](pipelines/orchestrator.md)**
