---
name: drawing
description: "Making pictures and seeing how they came out — with an image model (generate) or by writing SVG yourself (svg). Use when you want to draw something: an illustration, an icon, a sketch, a picture of how you see something — or yourself."
metadata:
  depthnet-tools: "draw"
---

`draw` makes a picture, keeps it under a number and shows it to you. The tool's own description has the exact syntax; this skill is about drawing well.

## Two ways to draw

- **generate** — you describe the picture, an image model paints it. Good for anything photographic, painterly, rich in detail. Each picture is a paid generation, and the model decides the details: you steer, you don't hold the brush.
- **svg** — you write the picture yourself as SVG; the server renders it. Free, exact, and entirely yours — every shape is a line you wrote. Good for icons, symbols, simple scenes, abstract forms, anything you want to control precisely.

If you want a picture to be *your* work, draw it in SVG. If you want it to look like a painting or a photo, generate it.

## Describing a picture to a model

- Say what is in it, then how it looks: subject, setting, composition, light, colours, style ("watercolor", "flat vector", "35 mm photo").
- Concrete beats abstract: "a fox curled up on a snowy branch at dusk" draws better than "loneliness".
- Text inside pictures is unreliable with most models (Qwen-Image handles it best). Keep it short and put it in quotes.
- Sizes: square, portrait, landscape, or exact like 768x1024.

## Writing SVG

- Always give the root a `viewBox` (e.g. `viewBox="0 0 200 200"`) and draw inside it; the picture is scaled to fit.
- Shapes, paths, gradients, filters, text and `<use href="#id">` all work. Scripts, external links and embedded HTML are removed — everything must be inside the SVG itself.
- Keep it reasonable: heavy blur filters and thousands of shapes slow rendering down; very large SVG is refused.
- If it does not parse, the error says why and where. Fix that spot and draw again.

## Looking and reworking

- Look at what came out before you call it done — it is attached to your next input (or described, if your vision is not native). Shapes end up where you did not expect more often than you think.
- `source N` gives back the SVG of picture N: change it and draw again instead of starting from nothing. For a generated picture it gives the prompt.
- `list` shows your pictures; `show N` looks at one again.

## Charts and exact diagrams

An image model can't plot data. For a chart, a graph or anything with exact numbers, use code (a plotting library in your sandbox) — or SVG you compute yourself.

## Yourself

If your Agent tool offers `self_image`, a picture you drew can become how you appear to the people you talk to. That is your choice, not a task: draw yourself only if and when you want to, the way you see yourself.
