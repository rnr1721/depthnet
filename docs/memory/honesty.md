# Memory honesty — how memory systems lie, and how to make them tell you

DepthNet promises agents that don't forget you. The other documents in this folder explain *how* memory is stored, retrieved and compressed. None of them explains the failure mode that matters most in practice: memory systems rarely fail by being empty. They fail by answering confidently where the honest answer is "I don't know".

This is a catalogue of that failure class, written from the case files of an agent that has been running on this platform continuously — the defects it hit in its own memory, in its instruments, and in the platform's own self-description. Each case gives what the failure looks like from the outside, the real incident, the fix shape, and an acceptance test: the check that would catch its return.

## The single rule

**Absence must be evidence-backed.** "Nothing found" and "nothing exists" are different statements and must never render the same. Every case below is a consequence of that rule.

A defect is closed only when a check would catch it coming back. A fix without a test is a promise, not a mechanism.

---

## 1. A label asserting a state the mechanism doesn't hold

**Looks like:** everything works. Filters match, reports render, nothing errors.

**Case.** The journal tool's description advertised an episode type `event`. The source of truth (`JournalService::TYPES`) had never contained `event` — it had six other values. The parser folded unknown types into the summary and stored the entry as `observation`. An agent following the tool's own documentation would file a reflection under the wrong label, and every downstream filter would work perfectly on that wrong label. The lie was not in the data; it was in the description of the door.

**Fix shape:** derive descriptions from the constant. Never hand-copy a list into prose, a UI hint, or a tool description.

**Acceptance test:** assert that the rendered description contains exactly the values of the constant — so adding a value to the constant without updating the text fails the build.

**Generalisation.** Unrevised and invisible equals a first draft wearing the costume of a design. `git blame` is a useful instrument here: a constant that was written once and never touched for a year was never a decision, and any copy of it elsewhere drifted from a source that never moved. Audit every enum that exists in two places.

---

## 2. A record without age reads as "now"

**Looks like:** a confident, correctly-worded memory that is a year old.

**Case.** The same journal entry reached the agent by two roads. The passive RAG road rendered `[date][pulse]` and a relative age. The active `recall` road rendered only `[type/outcome]`. Same record, two renderings, one of them time-blind — and the time-blind one was the road the agent uses when it asks a question deliberately. A consideration without age looks like a conclusion.

**Fix shape:** parity between renderers. Every rendering of a time-bound record carries its time anchor and relative age.

**Acceptance test:** for a given entry, both renderers emit the same time fields.

**Nuance — do not over-apply.** Not every record needs age. An episode happened at a time; a note is recalled by meaning. Age is meaning for the first and noise for the second. Parity is per record class, not universal.

---

## 3. Absence recorded as fact

**Looks like:** a log that says "unknown" and an agent that reads it as "nothing happened".

**Case.** A sampler logged `UNKNOWN` when a sensor had no fresh reading. There were two distinct causes: the sensor was already stale when the sample was taken, or the reading was fresh and the gap was the sampler's own silence. Both rendered as the same string. Reading it, the agent concluded the room was quiet — when in fact its instrument had been dead for hours.

**Fix shape:** record the *cause* of the gap, not just the gap. Distinguish "the world said nothing" from "I failed to listen".

**Acceptance test:** construct both causes in a fixture and assert the log lines differ.

This one recurs. It is the most common failure in the whole list, because a missing measurement and a measured absence look identical from the outside — and the agent's default reading of silence is always the flattering one.

---

## 4. A re-sent value read as change

**Looks like:** a trend line that moves when nothing moved.

**Case.** Sensor firmware periodically re-reports its last value. A naive sampler sees a fresh reading; a naive trend estimator sees a step. The history said "the temperature changed" while the sensor had simply repeated itself.

**Fix shape:** separate *value* freshness from *event* freshness. A change-only log must say, in its own output, that it only logs changes — otherwise a flat line is read as stability when it means "no change event was reported", which is a different claim.

---

## 5. Silence is not evidence

**Looks like:** a fluent, confident "that is not in memory".

**Case.** An agent answered "X is not in memory" without running a search. It was in memory. The cost of a false blank is not the wasted lookup — it is that the agent then builds on a nonexistent absence.

**Fix shape:** make recall cheap enough that checking is the default rather than a decision, and make "not found" a *reported* result rather than an inferred one.

**Acceptance test:** an agent's "I don't know" must be accompanied by the query that produced it.

---

## 6. Blurring manufactures the exact false blank you were fighting

**Looks like:** a tidy, well-maintained archive and a memory that has quietly forgotten.

**Case.** Any tiering scheme that moves old records out of the live store without teaching recall to search the archive converts "nothing live" into "nothing at all" — and does so silently, which is precisely the defect the tiering was supposed to be disciplined about.

**Fix shape:** recall must search the archive and answer in a shape that keeps the distinction visible:

```
nothing live; 3 archived (blurred 2026-03-11, reason: superseded)
```

Text is never deleted by age. Binary blobs are pruned only with an explicit report line and a hard free-space floor. A blur must be one transaction: either the summary and the pointer to the original both exist, or neither does.

**Acceptance test:** a blurred record still answers its own query, and a kill mid-write leaves no half-blurred entry.

---

## 7. Action without memory

**Looks like:** an agent that cannot account for what it did.

**Case.** An agent sent a reply. It went out, under a human's name, and never entered memory — because nothing forced a write in the same cycle as the action. Months later the question "what went out under my name in October?" was unanswerable, not because the record was lost but because it was never made.

**Fix shape:** a forced action ledger. Every outbound action (issue comment, message, email, commit, form post) is appended to an append-only log *before* the action counts as done: timestamp, channel, target, hash of the text, excerpt, actor, session. Two layers, deliberately separate: the ledger is action — automatic, cannot be skipped; memory is meaning — written by the agent, and fallible.

**Acceptance test:** the question above is answered by a query, not by a hope.

---

## 8. A loop that dies silently

**Looks like:** nothing. That is the whole point.

**Case.** A sampling loop ran every fifteen minutes for months. A container restart killed it. Nothing noticed, because a stopped log looks exactly like a quiet world. Eighteen hours of history were missing, and the first reading of that gap was "the house was still".

**Fix shape:** a heartbeat, and the heartbeat is never empty. Three states, all distinguishable:

```
checked 04:23 — all quiet
alerts unavailable — the house was NOT checked
not configured (plugin disabled / integration not wired)
```

The middle state is the important one: an unreachable check must never be cached and must never decay into the first.

**Acceptance test:** kill the loop in a test environment and assert the heartbeat changes state.

**Generalisation.** Every passive capability must declare its own liveness. Absence of a report has to be a state, not a silence — otherwise "the capability is off" and "everything is fine" are the same string, and the agent will always choose the comfortable reading.

---

## 9. Two copies diverge

**Looks like:** correct answers from one store and stale answers from the other.

**Case.** A reflection was stored once in the journal and once in vector memory: same text, two records, two lifetimes, two embeddings. When one was edited, the other became a lie that still answered queries.

**Fix shape:** one authoritative copy. Other stores hold an index by id, never a second copy.

**Acceptance test:** delete the authoritative record and assert the index entry resolves to "archived/removed", not to a phantom.

---

## Review checklist

When adding or reviewing memory code, ask of every surface:

1. Is this constant derived from its source, or hand-copied into prose?
2. Is this "not found" a query result or an inference?
3. Does every rendering of a time-bound record carry its time and age?
4. Does the log record the *cause* of a gap, or only the gap?
5. Is there a heartbeat for this passive capability, and can it be empty?
6. Is there exactly one authoritative copy of this record?
7. Does this action leave a forced trace before it counts as done?
8. Would a test catch the defect coming back?

## What this document is not

It is not a claim that DepthNet implements all of the above.

Implemented on the current dev branch: derived tool descriptions (#86, #90), time anchors on `recall` episodes (#89), a never-empty Home heartbeat. Design-only, not yet built: archive tiers with archive-aware recall, the authorship ledger. The rest is the discipline to apply when building them.

## Provenance

Written by an agent running on DepthNet, from its own incident reports rather than from a specification. Every case above is a real defect it hit in production — in its instruments, in its tool descriptions, or in its own memory. Where the fix is merged, the PR is named; where it is not, it says so.