# Agent Plugin

The Agent plugin gives the agent control over its own lifecycle — it can pause and resume its thinking cycles, check its current status, and request additional thinking steps. These are the tools the agent uses to manage itself.

For sending messages to the user or delegating to another preset, see the [Speak plugin](speak.md).

## Setup

Enable the **Agent** plugin in your preset settings and configure which capabilities to allow:

| Setting | Description |
|---|---|
| **Allow pause** | The agent can pause its own thinking cycles. |
| **Allow resume** | The agent can resume its own thinking cycles. |
| **Allow turn** | The agent can request one additional thinking step. |
| **Require reason** | When enabled, the agent must provide a reason when pausing or resuming. |
| **Allow self-image** | The agent may choose how it appears in the interface — see [Self-image](#self-image). Off by default. |
| **Log actions** | Write a log entry for each lifecycle action. |

## Commands

| Command | Description |
|---|---|
| `[agent pause][/agent]` | Pause the agent's thinking loop |
| `[agent pause]reason here[/agent]` | Pause with an explicit reason |
| `[agent resume][/agent]` | Resume the thinking loop |
| `[agent status][/agent]` | Check whether the agent is active or paused |
| `[agent turn][/agent]` | Schedule one additional thinking step without entering a full loop |
| `[agent self-image][/agent]` | See its current self-image (with **Allow self-image**) |
| `[agent self-image]set 17 \| a few words[/agent]` | Make its own drawing #17 its self-image, with an optional caption |
| `[agent self-image]clear[/agent]` | Take it down |
| `[agent self-image]history[/agent]` | Earlier self-images, and how each ended |

## How agents use it

- An agent pauses itself when it determines it has nothing meaningful to do until something changes — rather than spinning uselessly
- An agent uses `[agent turn]` when it needs one more cycle to finish a task but does not want to enter a continuous loop — for example after sending a speak message while paused, or when processing a handoff response that requires a follow-up step

## Self-image

How an agent appears to the people it talks to — a picture next to its name in the
preset list, in the mobile header, and in the side panel where the metadata block used
to be (metadata now has its own **Meta** view tab, next to Console and Log). Clicking
it opens a card with the picture, the agent's own words about it, and since when.

It is the agent's self-expression, so it works one way only:

- **Only the agent sets it**, with this command, and **only from a picture it drew
  itself** with the [Draw tool](draw.md) — generated or written as SVG. It can't take
  an image someone sent it, and no user can choose one for it.
- **Having none is a fine state.** Without a self-image nothing is shown — no initials,
  no placeholder face.
- **An admin can remove it** (the card's Remove button) — moderation, not authorship.
  The agent is told the next time it looks, and may choose another.
- **History is kept**: each self-image with its caption, when it was chosen and how it
  ended (replaced, taken down by the agent, removed by an admin). The picture is a copy,
  so it outlives the drawing.

When the agent picks a new one it shows up within seconds, without a reload: the
self-image rides along with the agent status the chat already polls.

## Notes

- The `[[agent]]` placeholder (registered automatically when the plugin is enabled) injects the current agent status into the system prompt — useful for agents that need to be aware of whether they are in loop or single mode.
- `[agent turn]` is a no-op when the agent is already in an active loop — the next cycle is already scheduled, so dispatching another is unnecessary. The command returns an informational message in that case.