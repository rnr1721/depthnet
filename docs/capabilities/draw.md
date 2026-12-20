# Draw Capability

The draw capability lets an agent make pictures with an image generation model. It is
used by the **draw** tool (see [the plugin](../plugins/draw.md)), which also lets the
agent see what came out — through the preset's [vision capability](vision.md).

Drawing **with code** — the agent writes SVG and the server renders it — does not need
this capability at all: it needs no model and no account, and works for every preset
with the draw tool. Configure Draw only for generated pictures.

## Novita AI

Novita is moving its image models onto one OpenAI-compatible protocol,
`POST /openai/v1/images/generations` — every model there is called the same way, with
the picture in the same answer. So **Image model ID** works like the model field of
Vision: type an ID or press **Load models** to pick from Novita's catalog. The catalog
is not split by kind, so models that look like image models are listed first.

| Model ID | How it is called |
|---|---|
| any catalog model, e.g. `ming-image-0.1-design` (default) | `images/generations`, size `WxH` — at least 1024 on the short side, aspect kept; base64 or URL answer |
| `seedream-4.0` | its own synchronous route `/v3/seedream-4.0`, at least 1024×1024 in total, no watermark |
| `custom` | any queued endpoint you give that takes `{ "prompt", "size": "W*H" }` and answers through `task-result` |

Older models with routes of their own are being retired: in December 2026 the
Qwen-Image route answered `route not found` and FLUX.1 schnell a 503 page — they are no
longer offered. When a route is down Novita may answer with an HTML page; the driver
reports that as "this endpoint is not available at Novita right now" instead of the
page itself. If a model rejects Novita's extra fields (`output_format`, `watermark`),
the request is repeated as plain OpenAI.

A queued model is polled until it finishes or **Wait for a picture** runs out (120 s by
default). Picture links expire, so pictures are downloaded right away.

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
