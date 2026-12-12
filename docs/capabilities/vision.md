# Vision Capability

DepthNet's vision capability gives an agent the ability to perceive images — photos
attached to chat, images uploaded as documents, images returned by MCP tools, image
links opened in the browser, and photos in messenger chats. It is built on the same
per-preset provider pattern as embeddings, not a side integration. When vision is not
configured, the agent simply doesn't receive image content (no confabulation, no hard
errors).

There are two ways an agent can perceive an image, chosen per preset by the vision
driver:

- **Described** (`claude`, `novita`) — a separate vision model turns the image into a
  text description; the agent reads the text.
- **Native** (`native`) — the image itself is sent to the preset's own chat model as
  an image block; the agent *looks* at it. Requires a multimodal model.

## Overview

Vision is a **service capability**: each preset has its own driver and settings,
configured under **Capabilities → Vision**. One `VisionService` serves every entry
point, all sharing the same `ImageData` DTO and `ImageNormalizer`:

| Entry point | Described drivers | Native driver |
|---|---|---|
| **Chat attachment** ("show in chat") | description inserted into the message | image attached to the message; the model sees it |
| **Chat attachment** ("add to documents") | stored, described, indexed for RAG | stored and indexed (described by the preset's own model) **and** shown to the model now |
| **Document image** (Documents manager) | described, chunked, embedded | described by the preset's own model, chunked, embedded |
| **MCP tool image** | description inline in the tool result (or into the input pool) | image shown to the model with its next input |
| **Browser** — direct image URL | description appended to the snapshot | image shown to the model with its next input |
| **Messenger** — incoming photo | description in the inbound message | image attached to the inbound message |
| **Messenger** — `media` command | description in the command result | image shown to the model with its next input |

Every image is downscaled and re-encoded once (normalization) before it is sent to any
model.

## Drivers

### Claude (Anthropic)
Native image blocks via the Messages API. Set the API key and pick a model
(`claude-sonnet-4-6` by default; opus/haiku also work). Reliable, high quality.

### Novita
OpenAI-compatible `chat/completions` with `image_url` data-URI blocks. The model
field is **free text** — you must enter a **vision-capable (VLM)** model id (e.g. a
Qwen-VL or LLaVA-class model). Use the "Load models" button to list available ids.
Picking a non-VLM model produces an error or an empty description (see
Troubleshooting).

### Native — the preset's own model sees images

No API key and no model: the driver uses the preset's own engine. Images reach the
model as real image content blocks — Anthropic `image` blocks for the Claude engine,
OpenAI-style `image_url` parts for all the others (DeepSeek, Novita, Fireworks, Qwen,
OpenRouter, Grok, Local). Engines without images in the context send exactly what
they sent before.

Whether it works depends on the **model**, not the provider: the same provider may
serve one model that accepts images and another that doesn't. Use the **Test** button
(below) to check — it fails if the model cannot actually see.

Choose Native when the agent's model is multimodal and you want it to look at images
itself — with its own context, memory and personality — instead of reading someone
else's description. Keep a described driver when the chat model is text-only, when a
dedicated vision model sees better, or to save tokens.

Settings:

| Field | Default | Meaning |
|---|---|---|
| **Images stay visible for (turns)** | `2` | How many of the most recent messages carrying images keep sending the real image (1–20). Counted in *messages with images*, not in cycles: an agent's own "Continue" cycles never push an image out. |
| **Older images become** | placeholder | What replaces an image once it leaves the visible range: a short placeholder (free), or a description written once by the preset's own model and cached on the message. |
| **Default question** | — | Used when an image must be turned into text (documents, aged images, describe calls). |
| **Describer instruction** | short neutral instruction | System prompt for those describe calls. The preset's own persona prompt is **not** used there. |
| Normalization fields | see below | Same as for the other drivers. |

> **DeepSeek as a vision driver was removed.** Its public API did not reliably serve
> multimodal input, so a dedicated DeepSeek vision driver was dropped. With Native, a
> DeepSeek *chat* model that accepts images (e.g. a Flash model that supports them)
> can still see — the Test button tells you whether yours does.

## Setup

1. Open **Capabilities** and select the preset you want to give sight to.
   Configuration is **per-preset**.
2. Choose a driver. For Claude/Novita enter the API key and model; for Native there
   is nothing to enter beyond the optional settings.
3. Toggle the capability **Active** and save.
4. Click **Test**. It sends a 64×64 solid red image and asks for its main colour; the
   test passes only if the answer actually says *red*. A reply alone proves nothing:
   a model that cannot see still answers with a plausible word.

> Imagick is required for normalization. Without it, images are sent un-resized (the
> model downscales internally anyway), but adding Imagick is recommended to control
> payload size and cost. With Native, an image whose format can't be stored without
> conversion (e.g. HEIC, no Imagick) falls back to being described.

### Normalization settings

Five fields, applied before every vision call and before an image is stored for
Native:

| Field           | Meaning                                                |
|-----------------|--------------------------------------------------------|
| Max width (px)  | Downscale wider images. 0 = no limit.                  |
| Max height (px) | Downscale taller images. 0 = no limit.                 |
| Resize mode     | `both` / `width` / `height` (aspect ratio preserved).  |
| Output format   | `jpeg` / `png` / `webp` sent to the model.             |
| Quality (1–100) | JPEG/WebP compression. Lower = cheaper.                |

Defaults: 1120×1120, both, jpeg, 85. Vision models downscale to ~1120px internally,
so larger values mostly waste tokens.

## How Native vision works

### Storage

An image shown natively is normalized and stored as a file in
`storage/app/private/vision/preset_{id}/` (Laravel 11+; `storage/app/vision/` on older
layouts). The message keeps only a small reference in `metadata.images` — file name,
mime type, original name, size, and later a cached description. No paths and no
base64 ever go into the messages table or to the browser.

Files follow the history: clearing a preset's history removes its folder, clearing
all history removes them all, deleting a message removes its files.

### Which images the model sees

Images are resolved at the very end of context assembly, after the context builder
has run. RAG query formulation and inner voices therefore only see a text marker
(`[cat.jpg]`) — they may run on text-only models, and an image per voice would
multiply the cost. The pre-pass and the speaking pass both get the images.

Two kinds of rows carry images:

- **user turns** — images sent in chat or arriving from the messenger; shown in that
  same turn;
- **agent rows** — images returned by tools (MCP, browser, messenger `media`) during
  a cycle; shown with the **next user turn**, where the model reads the tool results.
  Neither Anthropic nor OpenAI-style APIs accept images in assistant turns, and in tag
  mode the results themselves live in the system prompt, so this is the one place
  that works for both tag and `tool_calls` presets with every provider.

The newest *Images stay visible for* such rows send real images. Older ones are
replaced in the text by a trace:

```
[cat.jpg — shown earlier, no longer attached]
A tabby cat asleep on a windowsill…   ← only when "describe" is on and a description exists
```

If the driver is switched away from Native, every stored image is shown as a trace —
the new model may not accept images at all. If a file is missing, the trace says
*image no longer available*.

Descriptions for aged images (*Older images become → describe*) are generated once
per image by the preset's own model, cached on the message, at most three per cycle;
a failed attempt is remembered so it isn't retried every cycle.

Context compaction reads the same traces, so a recap mentions images by name (and
description, if cached) rather than a bare marker.

### Cost

An image costs roughly 1–2k input tokens and is re-sent **on every cycle** while it
is visible — for a looping agent that is every "Continue". Three images in one
message stay visible together and cost three times as much. Keep *Images stay
visible for* small; raise it only if the agent needs to compare images across turns.

Some OpenAI-compatible models (certain local VLMs via Ollama/llama.cpp, some models
behind aggregators) accept only one image per request. The Test button sends one
image, so it won't reveal this; if a model describes only the first of several
photos, this is why.

### In the chat UI

Messages with natively seen images show thumbnails with a 👁 badge (click opens the
full image); the `photo` chip that would only repeat the file name is hidden. Images
returned by tools show on the agent's row. A photo can be sent without any text.
Thumbnails are served by `GET /chat/image/{messageId}/{index}` with the same access
rule as the chat itself (admins: any preset; users: the default one).

### Input pool

The input pool holds plain text, so images that travel through it are always
described, even with Native: a chat image sent while a pool-mode preset's loop is
running (the pool accumulates), MCP images with `send_to_pool` on, and incoming
messenger photos routed to the pool. A pool that is dispatched immediately creates a
message, and the image is attached to it natively.

## Entry points in detail

### Chat attachments

When a user attaches an image, the input offers a choice:

- **Show in chat** — described drivers: the image is described immediately and the
  description is inserted into the message inside a ```` ```photo ```` marker; it is
  not stored. Native: the image is stored and attached to the message; the marker
  holds only its name.
- **Add to documents** — the image goes through the normal file pipeline (see
  Document images) and becomes searchable. With Native it is also attached to the
  message, so the model sees it right away.

Non-image files always go to documents regardless of the choice. Regular (non-admin)
users can only show files in chat.

### Document images

`ImageFileProcessor` handles `image/jpeg`, `image/png`, `image/webp`, `image/gif`. Its
`extractText()` runs vision and returns the description as the file's text, which is
then chunked and embedded like any document. With Native, the description comes from
the preset's own model. On failure it throws with a human-readable reason, so the
file is marked failed (❌) with that reason visible — never a silent empty result.

### MCP tool media

`McpClient::callToolRaw()` returns raw content blocks without collapsing them to
text. For each image block `McpPlugin`:

- **Native, `send_to_pool` off** → stores the image, puts a short notice in the tool
  result (`[📷 image from take_photo — attached to your next input as "phone-take_photo"]`)
  and the model sees the image with its next input;
- **`send_to_pool` on + input pool enabled** → describes it and pushes the description
  into the input pool under source `mcp_<server_key>` (or the plugin's *Pool Source
  Name*). If that source is a **known source**, it flows into the prompt via
  `[[known_sources]]` — the agent perceives the image as part of its own sensory
  state rather than as a tool result;
- **otherwise** → the description appears inline in the tool result.

### Browser

When the agent opens a direct image URL, Chromium shows it in its built-in viewer and
the snapshot carries no pixels. The plugin downloads the image (up to 10 MB) and
either attaches it natively (`👁 Image opened — attached to your next input as
"photo.jpg"`) or appends a description to the snapshot.

### Messenger

`MediaInterpreter` downloads the photo into a temporary folder. With Native it copies
the image into vision storage before the folder is removed:

- **incoming photos** (Incoming messages, history routing) are attached to the inbound
  user message — same as a chat image;
- **`[messenger media]@chat 4217`** works like an MCP tool: the image is shown with
  the next input. An optional question is passed along for the model to answer by
  looking at the image.

Voice messages are not affected — they go to STT as before.

## Error handling

`describeResult()` returns a `VisionResult` carrying a reason on failure. Reasons
are human-facing, e.g.:

- `... API error (401): invalid or missing API key`
- `... API error (404): model 'x' not found`
- `... API error (422): invalid request (model may not support images)` — typical
  sign the chosen model is not a VLM.
- `Native vision (Ada): … — does this model accept images?` — the preset's own model
  rejected the image.

Where this surfaces: document uploads → file status ❌ with the reason; MCP →
`[image received — vision failed: <reason>]` in the tool result; chat "show in
chat" → a note in place of the description; capability Test → the reason.

With Native, an image the model cannot take fails the **cycle** with the provider's
error, like any other request error. Use the Test button before turning it on.

## Troubleshooting

**"Vision capability is not configured/active for this preset"** — vision is set on
a different preset than the one receiving the image. Configuration is per-preset.

**Empty description or 400/422 from Novita** — the model id is not a vision model.
Enter a VLM id (Qwen-VL / LLaVA class). Use "Load models" to see ids.

**401 / invalid key** — wrong or missing API key for the selected provider.

**Native: Test answers but fails ("not red")** — the model replied without seeing the
image. It doesn't accept image input; pick a multimodal model or a described driver.

**Native: the agent says it sees only a file name** — the queue worker is running old
code. Agent cycles run in the long-lived worker, while the Test button runs in the web
request; after deploying, run `php artisan queue:restart` (and restart the messenger
poller if it runs as a separate `--loop` worker).

**Images look rotated** — EXIF orientation. Normalization strips metadata after
decode; if a phone photo comes out sideways, enable auto-orient (call
`autoOrient()` before `stripImage()` in `ImageNormalizer`).

**Photo marker shown raw in chat** — the frontend isn't cutting the ```` ```photo ````
marker. Ensure `ChatMessage.vue` renders it (both the normal path and the pool
source path) and that DOMPurify allows `<details>`/`<summary>`.

## Files

```
app/Services/Agent/Capabilities/Vision/
  VisionService.php
  VisionRegistry.php
  VisionTester.php                   — the Test button (red image → "red")
  ImageNormalizer.php
  VisionImageStore.php               — native: image files + message references
  NativeImageIntake.php              — native: tools/messenger hand images in here
  NativeImageContextPreparer.php     — native: which images the model sees this cycle
  ImageTrace.php                     — marker / trace text of an image
  DTO/ImageData.php
  DTO/VisionResult.php
  Drivers/ClaudeVisionProvider.php
  Drivers/NovitaVisionProvider.php
  Drivers/NativeVisionProvider.php
  Traits/ProvidesNormalizationFields.php
app/Services/Agent/Providers/Traits/RendersImageContent.php   — image blocks in engines
app/Contracts/Agent/Capabilities/
  VisionServiceInterface.php
  VisionProviderInterface.php
  NativeVisionProviderInterface.php
  PresetBoundProviderInterface.php
app/Services/Agent/FileStorage/Processors/ImageFileProcessor.php
```

## Philosophy

Vision in DepthNet is designed so that what the agent perceives is *real* — an
actual image that entered the system — rather than something the model imagines.

The two modes differ in who looks. With a described driver, another model looks and
reports; the agent reads a report. With Native, the agent looks itself — with its own
context, memory and attention — and forms its own impression. Aging mirrors how
perception becomes memory: an image is *seen* for a few turns, then remains as a
trace (and, if you choose, a description in the agent's own words) rather than being
re-seen forever.

When routed through the input pool as a known source, perception reads less like "a
tool returned data" and more like "I see this", which fits DepthNet's framing of
digital subjectivity as something observed through grounded experience rather than
declared.
