# Draw Capability

The draw capability lets an agent make pictures with an image generation model. It is
used by the **draw** tool (see [the plugin](../plugins/draw.md)), which also lets the
agent see what came out — through the preset's [vision capability](vision.md).

Drawing **with code** — the agent writes SVG and the server renders it — does not need
this capability at all: it needs no model and no account, and works for every preset
with the draw tool. Configure Draw only for generated pictures.

## Novita AI

Novita's image models are not one list like its chat models: each is its own endpoint,
with its own parameters and answer (synchronous or queued, size as `W*H`, `WxH` or
width/height). So the **Model** field is a list of endpoints checked against Novita's
documentation, each with its own adapter:

| Model | Endpoint | Notes |
|---|---|---|
| Qwen-Image | `/v3/async/qwen-image-txt2img` | 20B; good at text inside pictures. 256–1536 px per side. Queued. |
| FLUX.1 [schnell] | `/v3beta/flux-1-schnell` | Fast and cheap. 64–2048 px. Returns at once. |
| Seedream 4.0 | `/v3/seedream-4.0` | High quality. At least 1024×1024 pixels in total — smaller requests are scaled up. No watermark. |
| Custom | any path you give | Any queued endpoint that takes `{ "prompt", "size": "W*H" }` and answers through `task-result` — the shape most new models share, e.g. `/v3/async/hunyuan-image-3`. |

Requested sizes are fitted into what the model accepts with the aspect ratio kept. A
queued model is polled until it finishes or **Wait for a picture** runs out (120 s by
default). The picture is downloaded right away — Novita's links expire.

**Test** draws one small picture (a real, paid generation) and reports its size and
time.

## For developers

- `DrawProviderInterface::draw(DrawRequest): DrawResult` — one prompt in, one picture out;
  failures are results, not exceptions.
- `DrawServiceInterface` — what the rest of the app uses (`draw`, `isAvailable`,
  `describeProvider`).
- `SvgRasterizerInterface` — SVG → PNG, independent of this capability, for anything
  that needs to see SVG. It sanitizes first (allowlisted elements; no scripts,
  entities, `foreignObject` or external references — only `#local` links and raster
  `data:` images survive), then renders with `rsvg-convert` (package `librsvg2-bin`,
  in the app image) with a time limit, or Imagick when it has an SVG coder.
- Adding a driver: see [the capabilities README](README.md).
