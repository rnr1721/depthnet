# Draw Plugin

`draw` lets an agent make pictures and see how they came out. It is meant for
subjective and instrumental agents alike: an illustration for a post, an icon, a sketch
of an idea — or a picture of how the agent sees itself (see [self-image](agent.md#self-image)).

## Two ways to draw

| Method | What happens | Needs |
|---|---|---|
| `generate` | The agent describes a picture; the preset's [Draw capability](../capabilities/draw.md) (an image model) paints it. | Draw capability configured |
| `svg` | The agent writes SVG; the server sanitizes and renders it to PNG. No model, no cost — every shape is the agent's own. | nothing (renderer is in the app image) |

Either way the picture is kept in the agent's gallery under a number and handed to the
agent's [vision](../capabilities/vision.md): with the **native** driver the picture is
attached to its next input; otherwise a vision model describes it, told that this is
the agent's own picture and to point out flaws. Without vision the agent is told plainly
that it cannot see the result.

## Commands

| Command | Description |
|---|---|
| `[draw generate]a fox in a snowy forest, watercolor \| portrait[/draw]` | Generate; size optional: `square`, `portrait`, `landscape` or `WxH` |
| `[draw svg]<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 200 200">…</svg>[/draw]` | Render the agent's own SVG |
| `[draw show]17[/draw]` | Look at picture 17 again |
| `[draw source]17[/draw]` | The SVG of picture 17 (to rework it), or the prompt of a generated one |
| `[draw list][/draw]` | The agent's latest pictures |

A bare `[draw]…[/draw]` draws SVG when the content contains `<svg`, and generates
otherwise.

## Settings

| Setting | Description |
|---|---|
| **Generate with an image model** | `generate` on/off. Each picture is a paid generation. |
| **Draw with SVG** | `svg` on/off. |
| **SVG render size** | SVG pictures are rendered to fit this square (256–2048, default 1024). |

## The drawing skill

The bundled skill **drawing** declares this tool (`depthnet-tools: "draw"`). With lazy
skills the tool stays out of the agent's tool list until the skill is loaded — import
the skill for the preset and the agent loads it when it wants to draw. The skill
explains when to generate and when to write SVG, how to describe a picture, how to
look and rework, and that charts belong to code, not to an image model.

## Safety

SVG from an agent is untrusted input. It is sanitized against an allowlist before
rendering: no scripts or event handlers, no `foreignObject`, no DOCTYPE or entities,
and no references outside the document — `href` and `url(…)` may only point to
`#ids`, `<image>` may only carry raster `data:` URIs. Rendering runs as a separate
process with a time limit. See [Draw capability → For developers](../capabilities/draw.md#for-developers).

Pictures are stored on the local disk under `storage/app/drawings/<preset>/` and in the
`agent_drawings` table.
