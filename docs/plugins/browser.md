# Browser Plugin

The Browser plugin gives the agent a real, persistent web browser backed by [Playwright](https://playwright.dev/). The agent can open pages, click buttons, fill in forms, scroll, search the web, and read structured page snapshots — including on JavaScript-heavy sites and SPAs that plain HTTP requests can't handle.

What makes this different from a simple web fetch is **session persistence**: the browser session survives across thinking cycles. The agent can open a page in one cycle, reason about it, then come back and interact with it in the next — logged in, with the same browser state intact.

Each preset gets its own isolated browser session.

## Prerequisites

The Browser plugin requires the **browser-service** Docker container to be running. It is included in the Docker Compose setup under the `browser` profile. Start it alongside DepthNet:

```bash
make browser-enable
make restart
```

To disable it:

```bash
make browser-disable
make restart
```

## Setup

Enable the **Browser** plugin in your preset settings and configure:

| Setting | Description |
|---|---|
| **Browser Service URL** | URL of the Playwright service. Default: `http://browser-service:3001`. |
| **Request Timeout (seconds)** | How long to wait for a browser action to complete (10–120). Default: `60`. |
| **Snapshot text size** | Characters of page text per snapshot or `read` (500–50000). Default: `3000`. |
| **Links per snapshot** | How many links get a number (5–300). Default: `30`. |
| **Allowed Domains** | Comma-separated whitelist. If set, only these domains (and their subdomains) can be visited. Leave empty to allow all. |
| **Blocked Domains** | Comma-separated blacklist of domains (and their subdomains) the agent is not allowed to open. |
| **Browser vision** | `Off`, `On demand` (default) or `Auto`. Needs the preset's [vision capability](../capabilities/vision.md). See [Seeing the page](#seeing-the-page). |
| **Downloads go to** | `Sandbox` (default: `~/downloads` of the preset's sandbox; documents when it has none) or `Documents` (indexed for RAG). The agent can choose per download. |
| **Developer tools** | `source`, `html`, `console`, `network` — read-only. On by default. |
| **Allow JavaScript eval** | `eval` runs JavaScript inside pages. Off by default — see [Developer tools](#developer-tools). |
| **Search Engine** | Where `search` types its queries: Google, Bing, DuckDuckGo, Brave, or **Custom**. |
| **Custom search page** | For Custom: any page with a search box — a site's own search, a SearXNG instance, an intranet search (internal hosts need `BROWSER_PRIVATE_ALLOWLIST`). |
| **Browser language** | Language reported to sites (`Accept-Language`, `navigator.languages`), e.g. `uk-UA`. Empty = `BROWSER_LOCALE` (default `en-US`). |
| **Browser time zone** | IANA time zone the browser reports, e.g. `Europe/Kyiv`. Empty = `BROWSER_TIMEZONE` (default `UTC`). Changing language or time zone reopens the session; logins are kept. |

## How the agent sees a page: numbered snapshots

Instead of raw HTML, the browser returns a **structured, numbered snapshot**. Every interactive element — input, button, link — is given a number in `[brackets]`, and the agent acts on elements **by that number**. This is the core idea that makes the browser reliable for a model: it works with small numbers, not fragile CSS selectors it has to guess.

```
📄 Login - Example
🔗 https://example.com/login

── Content ──
Welcome back! Sign in to your account.

── Inputs ──
  [1] email (Enter your email)
  [2] password (Password)

── Buttons ──
  [3] Sign in

── Links ──
  [4] Forgot password?  →  https://example.com/forgot

── Scroll: 85%, more below ↓ ──
```

The agent then clicks `[3]` by writing `[browser click]3[/browser]`, types into `[1]` with `[browser type]1 | me@example.com[/browser]`, and so on.

Snapshots also include:

- **Current values** of input fields (so the agent can see what's already entered), `[x]`/`[ ]` for checkboxes, the options of a dropdown, `(disabled)` where it applies
- **Labels** of fields as a person sees them — `<label for>`, `aria-label`, `aria-labelledby` — rather than generated `name`s
- **Rich editors and web components**: `contenteditable` areas (web messengers, editors), `role=textbox/combobox/checkbox`, and elements inside open shadow DOM
- A **scroll position** hint (`Scroll: 85%, more below ↓`) so the agent knows whether there's more content below
- The **HTTP status** when a page is an error (`(HTTP 404)`)
- A **dialog/modal warning** when a modal is open, so the agent knows to act inside it or close it first

### Text and long pages

The text comes from the live, rendered page: from `<main>` when the page has one,
otherwise from the body without navigation, header, footer and side columns. Hidden
text is not included.

One snapshot shows a window of the text (**Snapshot text size**, 3000 characters by
default). The window starts at what is on screen, so scrolling reads on; the header
says where you are — `── Content (part 2 of 7) ──`. `read` continues the text without
scrolling and without repeating the element lists, which is the cheap way through a
long article; `find` jumps to a phrase.

Elements are numbered nearest-to-the-view first: after a scroll, the links you see get
numbers even on a page with hundreds of them. When a list is cut, its header says so —
`── Links (30 of 214, nearest to the view first) ──`.

## Automatic snapshots after actions

After any action that changes the page — `click`, `press`, `back`, `scroll`, and `type` with submit — the browser **automatically returns a fresh snapshot** of the resulting page. The agent doesn't need a separate `snapshot` call to see what happened: it acts and sees the consequence in the same cycle. This keeps interactions tight and reduces wasted cycles.

## Commands

Elements are referenced by their **number** from the snapshot (preferred). A CSS selector or `text=...` is also accepted where it makes sense.

| Command | Description |
|---|---|
| `[browser open]https://example.com[/browser]` | Open a URL (a bare `example.com` gets `https://`) |
| `[browser snapshot][/browser]` | Get a structured snapshot of the current page |
| `[browser click]3[/browser]` | Click element number 3 from the snapshot |
| `[browser type]2 | hello world[/browser]` | Type text into input number 2 (`number \| text`) |
| `[browser type]2 | mypassword | submit[/browser]` | Type, then press Enter to submit (`number \| text \| submit`) |
| `[browser select]4 | Ukraine[/browser]` | Choose an option in dropdown 4 by its text (several: `4 \| a; b`). `type` into a dropdown does the same |
| `[browser check]5[/browser]` / `[browser uncheck]5[/browser]` | Tick / untick checkbox, switch or radio 5 (custom-styled ones too) |
| `[browser press]Enter[/browser]` | Press a keyboard key |
| `[browser scroll]500[/browser]` | Scroll down by N pixels (negative to scroll up); the snapshot text then starts at what is on screen |
| `[browser read][/browser]` | Next part of the page text — text only, no element lists. `[browser read]3[/browser]` reads part 3 |
| `[browser find]delivery terms[/browser]` | Find text like Ctrl+F: scrolls to the match, lists where else it occurs. `text \| 2` goes to the 2nd match |
| `[browser back][/browser]` | Navigate back |
| `[browser screenshot][/browser]` | Screenshot of what is on screen with the element numbers drawn on; `screenshot full` takes the whole page (cut at 6000 px). Not available when vision is off |
| `[browser look]4[/browser]` | Show image or element 4 — an image in its original size, anything else (canvas, chart, a block of the page) as a picture of the element |
| `[browser download]5[/browser]` | Download link or image 5, or a URL. `5 \| documents`, `5 \| sandbox`, `5 \| sandbox:reports/q4.pdf` choose where it goes. A click that starts a download saves the file too |
| `[browser upload]3 \| ~/files/cv.pdf[/browser]` | Put a file into file field 3 — or into the file dialog button 3 opens. From the sandbox (path relative to its home) or documents (`doc:12`); several with `;` |
| `[browser source][/browser]` | The page's HTML as the browser has it now (after scripts), in parts: `source 2` |
| `[browser html]4[/browser]` | outerHTML of element 4 |
| `[browser console][/browser]` | Console messages and JS errors of the current page; `console errors` for errors only |
| `[browser network][/browser]` | Recent requests of the current page: method, status, type, URL. `network failed`, `network xhr`, `network doc`, or a part of the URL |
| `[browser eval]document.title[/browser]` | Run JavaScript in the page and get the value back as JSON (only with **Allow JavaScript eval**) |
| `[browser tabs][/browser]` | List the open tabs |
| `[browser tab]2[/browser]` | Switch to tab 2. `tab close` closes the active tab, `tab close 2` closes tab 2 |
| `[browser close][/browser]` | Close the browser session **and forget its logins** |
| `[browser search]query[/browser]` | Search like a person: opens the engine, types the query into its search box, presses Enter, returns the results page. `[browser open]` with words instead of an address does the same |

The `type` command also accepts a legacy JSON form — `{"selector":"...","text":"...","submit":true}` — for backward compatibility, but the `number | text` pipe form is simpler and preferred.

## Direct image links

When the agent opens a URL that points straight at an image, Chromium shows it in its
built-in viewer and the snapshot contains no pixels — just the title. The plugin
detects this, takes the image bytes the browser itself received (up to 10 MB — so
cookies of the session apply and the network guard stays in front) and passes them to the preset's
[vision capability](../capabilities/vision.md):

- **Native driver** — the agent sees the image itself with its next input; the
  snapshot ends with `👁 Image opened — attached to your next input as "photo.jpg"`.
- **Described driver** — a description is appended: `👁 Vision: …`.
- **No vision** — `👁 Vision: not configured for this preset — image received but not analysed.`

Only the file name from the URL path is used as the image label — query strings,
which may carry access tokens, are never shown to the model or logged.

## Seeing the page

Snapshots are text. When the agent needs to *see* — a chart, a photo, a layout that
doesn't make sense as text, a captcha it should recognise and report rather than act
on — the browser hands pictures to the preset's vision capability:

- **`screenshot`** — what is on screen, or the whole page, with every numbered element
  outlined and labelled with its number (pink labels), so what the model sees matches
  the numbers it acts on. The snapshot comes with it.
- **`look N`** — one image or element. Snapshots list pictures (images, canvases,
  video posters of at least 40×40) under `── Images ──`; an image shown smaller than
  it is comes in its original file, fetched in the same session (cookies apply) and
  behind the same network guard.
- **Auto mode** — every page change (open, click, submit, scroll, back, select, find,
  tab switch) also brings a screenshot. The agent sees every page, at the cost of an
  image per step; with a described (non-native) vision driver that is also a vision
  call per step.

With the **native** vision driver the picture goes to the model itself with its next
input; with a described driver the result ends with `👁 Vision: …`. Native pictures
age out of view like other tool images; browser screenshots carry a short
description ("Browser screenshot of Title — site/path"), so an aged one is remembered
as that and never sent off for a description.

## Searching, and how the browser presents itself

Search engines answer a bare `?q=` result URL from a fresh automated browser with a
captcha. `search` therefore does what a person does: opens the engine's page (or stays
on it), types the query into its search box with human pauses and presses Enter. If a
consent dialog or a captcha stands in the way, the result says so and shows the page,
so the agent can answer the dialog — or go elsewhere. Thanks to persistent sessions,
an answered consent dialog stays answered.

The browser also no longer gives itself away on the first request:

- **One consistent identity.** The user agent, the `Sec-CH-UA` client-hint headers and
  `navigator.userAgentData` all report the real Chromium version of the image, as
  Chrome on Linux. (Before, the UA said Chrome 120 while the client hints told the
  truth — the first mismatch bot checks look for — and Playwright's own UA says
  "HeadlessChrome".)
- `navigator.webdriver` is `false`, as in a browser a person uses.
- **Language and time zone** per preset, or service-wide via `BROWSER_LOCALE` /
  `BROWSER_TIMEZONE`. A time zone that fits the IP is one less oddity.

This removes obvious tells; it is not a promise to get past bot protection. When a
site asks for a captcha, the agent is told not to solve or bypass it (see the skill).

## Files

**Downloads.** A click on a download link, a server sending `Content-Disposition:
attachment`, or the `download` command: the file is fetched with the session's own
cookies, behind the network guard and the domain policy (redirects are followed hop
by hop and each hop is checked), and put where the preset wants it:

- **Sandbox** — `~/downloads/<name>`, numbered when the name is taken
  (`report (2).pdf`), or the path the agent gave. Paths are relative to the sandbox
  home; absolute paths and `..` are refused. Works with Docker and SSH sandboxes alike.
- **Documents** — stored like an uploaded document and processed (text extraction,
  chunks, embeddings), so RAG finds it and the `documents` tool can show it.

The result says where each file went: `📥 Saved report.pdf (1.2 MB) to the sandbox:
~/downloads/report.pdf`. Files wait in the browser-service only until the app picks
them up (at most an hour). `BROWSER_DOWNLOAD_MAX_MB` caps a single file (default 100).

**Uploads.** `upload 3 | ~/files/cv.pdf` puts a sandbox file into file field 3;
`doc:12` takes document 12. Many sites hide the real file field behind a button —
give the button's number, and the browser answers the file dialog it opens. Up to
25 MB per call.

## Developer tools

Agents reach for these when the snapshot isn't enough — a page that renders nothing,
a form that fails silently, data that lives in the page's scripts:

- `source` and `html N` — the HTML as the browser has it now, after scripts ran.
- `console` — messages and uncaught errors of the current page (like DevTools
  without "preserve log").
- `network` — the page's requests with status codes: an API answering 500, a
  resource blocked by policy.
- `eval` — runs JavaScript in the page. It is off by default and lives in the plugin
  settings: code there acts as the logged-in user of that site — it can read what the
  page can read and press anything. The network guard still applies to everything it
  fetches.

## Network safety

The browser-service runs on the same Docker network as the app, MySQL, Redis, the
sandbox manager and phpMyAdmin, and its gateway leads to the host's LAN. A page — or
an agent following instructions planted on a page — must not reach any of that.

- **Private networks are closed.** Every connection of the browser goes through a
  small guard proxy inside the service (`browser-service/guardproxy.js`). It resolves
  the host, refuses private and internal addresses (RFC 1918, loopback, link-local,
  CGNAT, IPv6 ULA, docker service names, `.local`), and connects to exactly the address
  it checked. Redirects, WebSockets, service workers and subresources (`<img>`, `fetch`)
  are covered — a public page answering `302 → http://phpmyadmin/` gets nowhere.
- **Opening internal hosts** is an operator decision, made at the service level so an
  agent able to edit its own preset can't change it: `BROWSER_PRIVATE_ALLOWLIST`
  (hosts, IPs or CIDRs, comma-separated) or, to switch the guard off,
  `BROWSER_ALLOW_PRIVATE_NETWORK=true`.
- **Domain lists apply to every navigation**, not only `open`: clicked links, form
  submits, popups and redirect targets. Subresources are not filtered, so CDNs and
  embeds of an allowed site keep working.
- Only `http://` and `https://` pages can be opened.
- **Passwords are not echoed.** Snapshots show `••••••` for filled password fields, the
  confirmation for typing into a password or one-time-code field doesn't repeat the
  text, and the service logs only the length of typed text. The agent's own command
  still contains what it typed — keep credentials out of prompts where you can.

When something was refused, the result says so in one line:
`⛔ Not loaded by policy: 10.0.0.5 (private network address)`.

## A typical login flow

```
[browser open]https://example.com/login[/browser]
→ snapshot shows: [1] email, [2] password, [3] Sign in

[browser type]1 | me@example.com[/browser]
[browser type]2 | my-password | submit[/browser]
→ auto-snapshot shows the page after login
```

## How agents use it

- **Research tasks**: open multiple pages across cycles, extract and compare information
- **Form automation**: navigate to a page, fill in fields by number, submit, check the result
- **Monitoring**: open a page periodically and check for changes
- **Web search**: `search` a query, follow result links to dig deeper
- **Authenticated sessions**: log in once, then interact with pages behind the login across subsequent cycles
- **Content management**: combined with DepthNet's memory layers and RAG, an agent can hold context about a site across visits — navigate an admin panel, recall what it did last time, and work as a persistent operator rather than a stateless one

## Sessions, restarts and tabs

All sessions live in **one Chromium process**, each in its own browser context — the
same isolation (cookies, storage, cache) as a browser per preset, at a fraction of the
memory.

A session's cookies, localStorage and IndexedDB are saved after every action and when
the service stops, in the `browser_data` volume. After a restart (a power cut, a
redeploy) or after the session was closed for inactivity (TTL), the next action
reopens it: logins are kept and the agent is back on the page it was on, with a line
saying so. Other tabs are not reopened. Set `BROWSER_PERSIST_SESSIONS=false` to keep
sessions in memory only. The saved files are as sensitive as the logins themselves.

`close` is the agent's "log out of everything": it ends the session and deletes what
was saved.

New tabs and popups (`target=_blank`, OAuth "Sign in with…") become the active tab and
the agent is told so; earlier tabs stay open. `tabs` lists them, `tab N` switches back,
`tab close N` closes one. Snapshots show `🗂 Tab 2 of 3` while more than one is open.

Actions of one session run one at a time, so two calls never fight over the same page.

## Notes

- The browser session is tied to the preset and persists across cycles and service restarts until explicitly closed with `[browser close]`.
- The agent works with **element numbers**, which are assigned fresh on each snapshot. After the page changes, take a new snapshot before acting on numbers.
- Typing uses real keystroke events, so React/Vue-controlled inputs and live-validating login forms register the input correctly.
- For simple page reads without JavaScript requirements, a plain HTTP request via the Sandbox plugin's shell commands may be faster and lighter.
- Domain allow/block lists are evaluated on every navigation — the agent receives an error or a `⛔` notice when a blocked or non-whitelisted domain is involved. Access control is the operator's responsibility: giving an agent a browser means letting it act on the web as a person would, so scope its domains and account access deliberately.