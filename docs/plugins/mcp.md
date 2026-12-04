# MCP Plugin

The MCP plugin connects the agent to external [Model Context Protocol](https://modelcontextprotocol.io/) servers, giving it access to tools hosted outside of DepthNet — GitHub, databases, APIs, or any other MCP-compatible service.

Each MCP server exposes a set of named tools. The agent can discover what tools are available and call them directly from its thinking cycle.

## Setup

MCP servers are configured per-preset. Go to the preset's **MCP Servers** tab in the UI and add server connections there. Each server needs a URL, a name, and a unique key (short identifier the agent uses to reference it).

Then enable the **MCP** plugin in the preset's plugin settings.

| Setting | Description |
|---|---|
| **Allow agent to connect servers** | When enabled, the agent can connect and disconnect MCP servers on its own using `[mcp connect]` and `[mcp disconnect]`. Disabled by default — servers are normally configured by the operator. |
| **Connection whitelist** | If set, the agent can only connect to domains listed here (one per line). Leave empty to allow any domain when agent-connect is enabled. |
| **Tools cache TTL (minutes)** | How long to cache the tools list fetched from each server (1–1440). Default: `60`. |

## Transport

DepthNet supports both MCP transport protocols. The transport is selected per-server when adding it in the **MCP Servers** tab.

| Transport | When to use |
|---|---|
| **Streamable HTTP** (default) | MCP spec 2025-03-26. The modern transport used by most current servers — a single endpoint with request/response over POST. |
| **Legacy SSE** | MCP spec 2024-11-05. Older servers that expose an `/sse` endpoint: the client opens a persistent stream, posts requests to a message endpoint discovered from that stream, and reads responses back through it. |

Leave it on **Streamable HTTP** unless the server only speaks legacy SSE — a good hint is a connection URL ending in `/sse`. When a legacy server later upgrades to Streamable HTTP, just switch the transport in the UI; nothing else changes.

## Commands

**Discovering servers and tools:**

| Command | Description |
|---|---|
| `[mcp list][/mcp]` | List all connected servers and their available tools |
| `[mcp tools]server_key[/mcp]` | Fetch and list tools from a specific server (also refreshes the cache) |

**Calling tools:**

| Command | Description |
|---|---|
| `[mcp server_key]tool_name[/mcp]` | Call a tool with no arguments |
| `[mcp server_key]tool_name: {"key": "value"}[/mcp]` | Call a tool with JSON arguments |

The `server_key` is the short identifier configured for the server. The `tool_name` is exactly as listed by `[mcp tools]`.

**Agent-managed connections** (only when `allow_agent_connect` is enabled):

| Command | Description |
|---|---|
| `[mcp connect]{"url":"https://...","name":"Label","server_key":"key"}[/mcp]` | Connect a new MCP server |
| `[mcp disconnect]server_key[/mcp]` | Disconnect a server |

## Example

Given a GitHub MCP server connected with key `github`:

```
[mcp tools]github[/mcp]
```
→ Lists available tools like `list_repos`, `create_issue`, `get_file`, etc.

```
[mcp github]list_repos: {"owner": "rnr1721"}[/mcp]
```
→ Calls the `list_repos` tool with the given arguments and returns the result.

## How agents use it

MCP dramatically extends what an agent can do without any custom plugin code. Common use cases:

- Connecting to a GitHub MCP server to read issues, create PRs, or browse code
- Connecting to a database MCP server to run queries
- Connecting to any internal API exposed as an MCP server
- Using multiple MCP servers in the same preset for different services

The agent can use `[mcp list]` to orient itself at the start of a task, then call specific tools as needed across multiple cycles.

## Image results (vision)

Some MCP tools return images rather than text — a phone camera tool, a screenshot
service, a chart generator. What the agent gets depends on the preset's
**[vision capability](../capabilities/vision.md)**:

- **Native driver** — the agent *sees* the image itself. The tool result carries a
  short notice, e.g. `[📷 image from take_photo — attached to your next input as
  "phone-take_photo"]`, and the image is sent to the model with its next input (the
  same place it reads the tool results), in both tag and `tool_calls` mode. It stays
  visible for the capability's *Images stay visible for* turns, then remains as a
  text trace. Several images from several calls in one cycle are all kept.
- **Described driver (Claude, Novita)** — the image is turned into a text
  description, which appears inline in the tool result, e.g. `[image: image/jpeg]`
  followed by what the vision model saw.

The **"Route recognized media to input pool"** (`send_to_pool`) setting on the
vision capability takes precedence over Native: the input pool holds text, so with
`send_to_pool` on and the preset in pool input mode the image is described and the
description is pushed into the pool under the source name `mcp_<server_key>` (or the
plugin's *Pool Source Name*). If that source is configured as a **known source**, it
flows into the system prompt via `[[known_sources]]` — the agent perceives the image
as part of its own sensory state (e.g. "what the camera sees") rather than as a tool
result.

If vision isn't configured, the agent receives a short note that an image arrived
but could not be described, instead of silently losing it.

> Example: an agent with a phone-mcp server connected calls
> `[mcp phone]take_photo[/mcp]`. With Native vision, it looks at the photo on its
> next step. With a described driver, `send_to_pool` on and `mcp_phone` set as a
> known source, the description surfaces in the prompt as a live sensory input.

## Notes

- Tool lists are cached per server to avoid redundant network calls. Use `[mcp tools]server_key` to force a refresh and update the cache.
- Server health status is tracked automatically — a failed tool call marks the server as unhealthy until it succeeds again.
- Servers added by the agent via `[mcp connect]` are flagged as agent-added, which makes them easy to identify and review in the UI.
- Legacy SSE servers are stateless per call in DepthNet — each tool call opens a short-lived stream with a fresh session. This is slightly less efficient than Streamable HTTP (an extra handshake per call) but requires no persistent connection, which suits the per-cycle execution model. Imperceptible on a local network.
- Tools that return images are seen natively or described, depending on the vision capability; see Image results above. Without vision configured, image results are noted but not described.