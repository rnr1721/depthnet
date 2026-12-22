# Context Compaction & Mode-Aware Prompts

DepthNet agents are good at *remembering* — persistent memory, journal,
associative recall. But an agent that carries its entire raw history into every
cycle pays for it: prompts get noisy, tool work gets slow, and the model's
attention is split between "who I am and everything we ever said" and "the task
in front of me right now."

This pair of features lets an agent keep a continuous sense of self **without**
dragging the whole conversation through every cycle — and lets it shift its
cognitive register depending on whether it's *talking* or *working*. Both are
optional. Configured on the preset, inert until you turn them on; a preset with
neither behaves exactly as before.

They are two expressions of one idea — *narrow what's active without losing who
you are* — and both ride the same signal: the agent's **context mode**.

---

## Context mode: the shared signal

An agent is in one of two cognitive modes at any moment:

- **normal** — short context window, strong associative recall. Good for
  conversation, reflection, open-ended thinking. The agent "remembers
  everything and talks well."
- **extended** — longer procedural context. Needed when the agent drives
  stateful tools (browser, terminal, sandbox, code): the tool's real state
  lives outside the model, so the agent must remember its own steps or it acts
  blind. The agent "does the thing well."

The mode is chosen **automatically** by a hysteresis counter: sustained tool
work pushes the agent into extended; when work stops, it drifts back to normal.
A single stray tool call won't flip it — there's a dead band to prevent
flapping. The agent can see its own current mode through the `[[context_mode]]`
placeholder, so it has self-awareness of which register it's in.

Extended mode activates only if you've set an **extended context limit** on the
preset (`Extended context limit` field). Leave it empty and the agent stays in
normal mode permanently — mode-awareness is off, and so is everything below that
depends on it.

---

## Part 1 — Context Compaction

### What it does

When a topic closes or a task finishes, compaction folds a stretch of the
conversation window into a short **first-person recap** and drops that stretch
out of the active window. The recap is written as the agent's own memory
("earlier I talked with… what's still open is…"), not a third-party summary
about it. The agent picks up from the recap and keeps going, without the raw
back-and-forth weighing down every subsequent cycle.

How *much* of the window gets folded depends on **which trigger fired** — this
is the key distinction, see "Two triggers" below. The agent-driven trigger folds
everything; the watchdog folds only the settled head and leaves the freshest
turns live.

### Nothing is deleted

Folded messages don't leave the database — they leave the *active window*. They
stay visible to you in the chat. The recap is **also written to the journal**,
so even if the agent crystallised nothing itself, it still remembers *that* a
conversation happened and roughly what about.

The raw folded messages are **not** indexed for recall — recall finds the recap
and whatever the agent remembered itself, not the transcript. When a detail the
recap dropped is needed, the agent reads the fold back:

```
[compact unfold][/compact]        latest fold, page 1
[compact unfold]2[/compact]       the fold before it
[compact unfold]2 | 3[/compact]   page 3 of that fold
```

(tool_calls mode: `compact` with `method: "unfold"`.) The recap keeps the id
range it replaced, so the transcript comes back exactly, paged at ~8k characters,
long messages clipped.

That's what makes compaction safe: it's a *visibility* change, not a memory
loss. The window shrinks; the transcript stays reachable.

### Two triggers — and they fold differently

This is the part that matters most to get right, because the two triggers do
**not** behave the same way.

- **Agent-driven (primary).** With the **Compact plugin** enabled, the agent
  calls `[compact]` itself, on a logical boundary it recognises — a topic
  closed, a task done. This is the intended path. Here the fold is **total**:
  the whole foldable window is consolidated and the recap becomes the *opening*
  of the fresh window. The agent asked to consolidate; it gets a clean slate
  with its own summary as the new starting point.

- **Watchdog (safety net).** If you set a **watchdog slack**, a compaction is
  forced when the active window outgrows the *current mode's* context limit by
  that many messages — even if the agent never calls `[compact]`. But the
  watchdog fold is **partial**: it consolidates only the settled *head* of the
  window and **leaves the freshest turns live** (see "What the watchdog keeps
  live" below). The recap is then repositioned to sit *before* those live turns,
  not after them, so the agent reads "my memory of what came before" and then
  the still-open exchange — never the reverse. The threshold is relative to the
  mode, so it scales with normal vs extended limits and won't fire prematurely
  in work mode. Leave slack at 0 to rely only on agent-driven compaction.

The reason for the split: an agent-driven `[compact]` is a deliberate "I'm done
with this, wrap it up" — folding everything is correct. The watchdog is not a
boundary the agent recognised; it's a size guard tripping mid-flow. Folding
everything there would tear the thread exactly when the user has just re-engaged.
So the watchdog folds only what has clearly settled and keeps the live edge
intact.

### What the watchdog keeps live

The watchdog fold's boundary is **the agent's last completed turn**, not a fixed
message count. Everything up to and including the agent's most recent produced
turn is foldable; everything *after* it — the fresh user input, its tool-result
scaffolding, anything the agent has not yet responded to — stays in the active
window untouched.

This is what keeps the dialogue continuous: whatever the user most recently said
is, by definition, after the agent's last turn, so it is never swept into the
fold. The old failure mode — "compaction ran and didn't even capture the last
message" — is gone, because the last message is precisely what the boundary
protects.

Two supporting details make this hold up over time:

- **The recap is lifted into place.** A watchdog recap is created with a fresh
  (higher) row id, so on disk it lands *after* the live tail. At context-assembly
  time it is moved to the boundary — before the fresh incoming block — so the
  model always sees the recap as the memory *under* the new turns, not as a
  reply *after* them.
- **Old recaps are folded in.** Each new fold consolidates any *previous* recap
  into itself, keeping only the single most recent recap live in the window. Left
  unfolded, recaps would accumulate (they never leave the window on their own)
  and steadily inflate the window count, which would make the watchdog trip more
  and more often. Collapsing them keeps exactly one recap live and the window
  count honest.

### Loaded skills in the recap

Loaded skills and the focused goal are not part of the window — they are
re-injected every cycle, so a fold does not remove them. That is exactly why the
agent can forget they are there: the desk stays full after the conversation that
filled it is gone. So when skills are loaded at the moment of folding, a
deterministic line (no LLM) is appended to the recap in the window:

```
At the moment of folding, these skills were loaded: #1 pdf (~2.1k tokens, unused 14 cycles);
#4 Deploy (~600 tokens, used last cycle) — together ~2.7k tokens on the desk every cycle.
Unload what the next work will not need (`skill unload N`).
```

Facts only — the decision stays with the agent. The journal entry keeps the pure
recap without this line.

### What the compressor reads

The compressor gets the folded stretch as a transcript:

- the agent's turns — tool calls rendered as `plugin method: content`, not as
  provider JSON;
- **the result of every call** right after it (`RESULT: …`), in both
  persistence modes: `result` rows in tool_calls mode, `system` rows in tag
  mode. The result of the last folded turn — the row just past the fold — is
  included too;
- user turns and the previous recap (`PREVIOUS RECAP: …`);
- **not** the system's own "Continue" nudges.

Each result keeps its beginning and its end (the end of tool output is often
what matters); results share a budget of about 100k characters, so a stretch
with many large outputs gets shorter excerpts of each rather than losing some.

Before this, results were not passed at all. The compressor saw an agent calling
`cat note.md` six times and never what the note said — and wrote, honestly
from what it saw, that the note had not been read.

### What the system records next to the recap

Facts about actions don't go through a retelling. Next to the compressor's
recap, the system appends (no LLM):

**The action ledger** — always, when the stretch had any tool calls. Grouped,
with repeats counted and failures marked:

```
[Recorded by the system, not remembered — my actions in this stretch: 31, 9 different; ×N = the same action repeated N times]
- terminal: cat ~/notes/honest_audit_decision.md ×6
- terminal: sed -n '1,40p' src/helpers/calculate-uptime.ts ×4
- browser open: https://example.com (failed)
```

A recap can't claim a file was never read when the ledger beside it says ×6, and
a repeat count is itself a signal of a loop the agent can notice.

**The last steps, verbatim** — in extended (work) mode only: the last 2 calls
with their results, marked *already executed*. This is where the agent's hands
were when the fold came. They are quoted inside the recap, not left as live
rows: live rows would end up after the recap by id, and in tool_calls mode a
kept tail could split an assistant/tool pair.

The journal entry keeps only the compressor's recap.

### The compressor preset

Compaction summarisation is done by a **separate preset** you assign as the
*compressor*. Its system prompt defines the *compression profile*:

- a **task-state** prompt preserves constraints, decisions, and concrete values
  (IDs, paths, numbers) — losing one is a silent bug, so this profile keeps
  them carefully;
- a **salience** prompt preserves affect and what was left unresolved — the
  emotional and relational thread, the open questions.

One compressor per agent. A dedicated summariser preset works best: internal
mode, no tools, temperature a touch lower than the agent's own (salience wants
some life, ~0.6–0.7; task-state wants precision, ~0.3–0.4). The compressor
returns plain first-person prose — no headings, no tags, no preamble.

The journal entry type follows the mode automatically: `observation` in extended
(work) mode, `reflection` in normal mode.

### A separate compressor for work mode

A conversation and a stretch of hands-on work need different memories. The
salience prompt keeps what was left unresolved and how the footing changed;
for a stretch of terminal and browser work that drops exactly what matters —
what was found, where, and what is already done.

So a preset can have a second compressor, **Work-mode compressor**, used when a
fold happens in extended (work) mode. Empty = the main compressor serves both
modes. If the work compressor is missing or inactive, the main one is used —
the fold is never skipped over it.

A work-state prompt that fits what the compressor now receives:

```
You are the working memory of an AI agent in the middle of hands-on work.
Below, between the CONVERSATION markers, is a stretch of the agent's own work:
its tool calls (AGENT), what the tools returned (RESULT), messages from people
(USER), and possibly the recap of the stretch before it (PREVIOUS RECAP). The
stretch is about to leave the agent's working window. Write what the agent
needs to continue the work without redoing it.

Write in first person, as the agent. Short labelled lines are fine.

Keep, in this order:
- Goal: what I am working on and why, in a line or two.
- Established: facts I learned, each with where it came from ("the note
  ~/notes/x.md says …", "update.ts:199 returns null when …"). Concrete values
  — paths, names, numbers, line numbers, commands that worked — exactly as
  they appeared. Only what matters for the work.
- Already read: files, pages and outputs I went through, so I don't open them
  again — with their gist where it matters.
- Decisions: what I decided and why, a line each.
- Open: what I was in the middle of, what is unverified, the next step I meant
  to take.
- People: anything someone asked of me or told me that still stands.

Rules:
- Only what the transcript shows. Never say something was not read, not found
  or not done unless the transcript plainly shows it; if unsure, say "unclear
  whether …".
- Results are excerpts; "… [cut] …" marks a cut. Don't fill the gaps.
- An action repeated many times is one line.
- The system adds a list of my actions and my last steps verbatim after your
  text, so don't list every command — say what they established.
- No preamble. If nothing of substance happened, say so in a line.
```

Temperature low (~0.3). The main (salience) compressor needs no change — it now
also sees the tool results, which is all a conversation-heavy stretch needs.

### "The fold is near" — a notice in work mode

When a watchdog fold is about 8 messages away and the agent is in work mode,
the agent is told once, in the continuation turn:

```
[Notice from the system: your working window will be folded in about 6 messages.
After the fold you keep a recap, a list of your actions and your last steps — not
the full outputs you have read. If something from this stretch matters for what
comes next (facts, paths, findings, a half-made decision), write it to a note now.
If you are at a natural boundary, you can also fold yourself with a focus, if the
compact tool is available to you: [compact]what to keep[/compact]]
```

Once per window: the flag resets after every fold. A retelling is lossy and a
chain of retellings more so; the agent's own notes are the durable path, and
the notice gives it the chance to use them before the fold rather than after.
Normal mode gets no notice — there a fold is ordinary, like sleep.

The notice is attached only to the system's own continuation turn, never to a
turn with real input, so it does not displace what a person said.

### Setting it up

1. Create a summariser preset (system prompt in first person — see the
   reference prompts below).
2. On your agent's preset, open **Context Compaction** and select that preset as
   the compressor. For an agent that does hands-on work, optionally create a
   second one with the work-state prompt above and select it as the
   **work-mode compressor**.
3. Optionally set a watchdog slack (start with something modest above your
   context limit).
4. To let the agent compact on its own, enable the **Compact plugin** on the
   preset.

### Known limitation — mid-work watchdog folds

*Softened since: the fold notice gives the agent a chance to save its state or
fold on its own before the watchdog does, and the verbatim last steps keep
the step it was on. The gate below is still not built.*

The agent-turn boundary keeps the watchdog from folding a *fresh, unanswered*
turn, and that fully covers conversational use. It does **not** yet fully cover
an agent in the middle of a multi-step tool run.

The reason is subtle: the boundary protects everything *after* the agent's last
produced turn. But in a long tool sequence, the last produced turn *is* the
in-flight step — the most recent `command` in an unfinished chain. So a watchdog
fold that trips mid-sequence can still consolidate the middle of active work,
leaving the agent to resume from a recap of "I opened the browser and was
reading something" instead of its live step stack.

In practice this stays quiet as long as the extended-mode threshold sits high
enough that work sessions finish (and the agent drifts back toward normal)
before the window outgrows it. The clean fix — a gate that defers a watchdog
fold while the agent is actively in a tool chain in extended mode — is
**deliberately deferred** until there are real instrumental runs to observe,
rather than built against a guessed shape. It's a known, bounded gap, not a
forgotten one.

---

## Part 2 — Mode-Aware Prompts

### What it does

Different modes want different framing. When an agent is *conversing*, a
reflective, personality-rich system prompt fits. When it's *working* through a
multi-step task, that same reflective layer becomes noise — it wants a lean,
procedural prompt.

Mode-aware prompts let you tag individual prompts with a context mode. The active
prompt then follows the mode automatically: a prompt tagged **extended** becomes
active while the agent works; a prompt tagged **normal** while it converses.

This is *narrowing, not swapping identity* — the agent is plainly the same agent
in both modes; only the framing shifts to match what it's doing.

### How to set it

Each prompt in a preset has a **Context mode** selector: `none` / `normal` /
`extended`.

- **none** (default) — the prompt is outside mode switching. Every existing
  prompt is `none`, so nothing changes until you opt in.
- **normal** — auto-activated in normal mode.
- **extended** — auto-activated in extended (work) mode.

Only one prompt per preset can hold each mode. Assigning `extended` to a prompt
automatically clears it from any other — like a radio button. You don't manage
the conflict; the system keeps the invariant for you.

If no prompt is tagged for the current mode, nothing switches — the agent stays
on whatever prompt is active. So you can tag only `extended` (leaving normal on
your default prompt), or both, or neither.

### One caveat: manual mode switching

If you also use the **Prompt plugin's** manual `[mode]` switching, note that
automatic mode-aware switching **overrides it** — each cycle, the active prompt
is re-aligned to the context mode. Use one or the other, not both: either let
the agent switch prompts by hand via `[mode]`, or let context mode drive it
automatically. The prompt editor shows a warning when you assign a mode role,
as a reminder.

---

## Putting it together

A subject-mode agent (like a long-running companion) benefits from **both**: a
salience compressor keeps its sense of the relationship continuous across
compactions, and a reflective normal-mode prompt / lean extended-mode prompt let
it drop into focused work without losing itself.

An instrumental agent benefits mainly from **compaction** (a task-state
compressor keeps long tool-work from bloating the window) and often runs with
manual mode off, so mode-aware prompts drive its framing cleanly with no
conflict. Note the known limitation above: for heavy tool runs, size the
extended threshold so folds land between tasks rather than inside them.

Both features scale their benefit inversely to how much you lean on them — an
agent that never needs to work stays in normal mode and never compacts; one that
works hard gets the most from both. The machinery is one; the payoff differs per
agent.

---

## Reference: compressor system prompts

These are starting points — tune to your agent's voice.

### Salience (subject-mode)

```
You are the consolidating memory of an AI agent. Below, between the
CONVERSATION markers, is a stretch of the agent's own recent dialogue that is
about to leave its working memory. Fold it into a first-person recap the agent
will wake up with — the way a person remembers yesterday's conversation: not
word for word, but its gist, its turns, and above all what was left open.

Write AS the agent, in first person ("I talked with…", "we landed on…", "what
stayed unresolved was…"). This is the agent's own memory, not a report about it.

Preserve, in order of priority:
- what remains UNRESOLVED — open questions, things promised, threads left
  hanging. This matters most.
- shifts in relationship or tone.
- decisions reached and why, one line each.
- emotional texture, only where it actually mattered.

Drop verbatim wording, repetition, mechanical back-and-forth.

Write plain prose in the agent's own voice. No headings, no bullet points, no
tags, no preamble. Just the memory itself. A few sentences to a short paragraph
— dense, not long.
```

### Task-state (instrumental)

```
You are the state-consolidating memory of a working AI agent. Between the
CONVERSATION markers is a stretch of the agent's recent working context that is
about to leave its window. Fold it into a first-person working recap the agent
will continue from — so it resumes the task without re-reading everything.

Write AS the agent, first person ("I'm working on…", "I decided…", "still
open:…").

Preserve with care — dropping any of these silently breaks the work:
- active CONSTRAINTS still in force.
- DECISIONS already made, and why, briefly.
- concrete VALUES that carry forward: IDs, names, paths, numbers, versions.
- open SUB-GOALS — done, in progress, next.

Drop abandoned dead-ends, verbatim tool output, chatter.

Accuracy over brevity: a lost constraint causes silent wrong behaviour. When
unsure whether a detail matters, keep it.

Write plain prose in first person. No headings, no bullets, no tags, no
preamble. Tight but complete.
```