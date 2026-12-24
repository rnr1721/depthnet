# Archive Plugin

A note, a journal entry, a fact about a person — each is the agent's own retelling. The archive leads from it back to the conversation it came from: what was actually said, and what came before and after.

## How the link works

Every message and every memory remembers the thinking cycle it was made in (`cycle_id`). The same id on both sides is the link; the agent does nothing for it. Records made before this existed, or outside a cycle (imports, defragmentation, edits by a person), have no link. For them the archive goes by time and says that the result is approximate.

## Setup

Attach the bundled **direct-memory** skill: it carries the tool, so the archive takes no context until the agent opens the skill. The plugin can also be enabled directly.

## Commands

| Command | Description |
|---|---|
| `[archive]note:123[/archive]` | The conversation behind a note (vector memory) |
| `[archive]episode:45[/archive]` | Behind a journal entry; for the recap of a fold — the end of the folded stretch |
| `[archive]person:7[/archive]` | Behind a fact about a person |
| `[archive]note:123 \| 10[/archive]` | Ten messages on each side (default 5, up to 20) |
| `[archive before]message:9870[/archive]` | Read on, earlier |
| `[archive after]message:9880[/archive]` | Read on, later |

## What it answers when there is nothing to show

- **There is no such record** — the id is wrong.
- **The conversation is no longer stored** — it was cleared, or removed by the preset's *Old messages* setting. The record is all that is left.
- **Written by another agent** — a shared memory can hold notes of other presets. Their conversations are not shown.

The archive is read-only.
