# Home Capability

The Home capability connects a preset to a smart-home hub — Home Assistant today — so the agent can read sensors and look through cameras. It is infrastructure: the hub, the token, which entities the agent may see, and the thresholds that decide what is worth an alert.

> Status: the capability itself (connection, settings, **Test**) is in place. The service that reads states and history, raises alerts and takes snapshots, the plugin on top of it, placeholders and events come next. Until then the local `HomePlugin` keeps working as before.

## Setup (Home Assistant)

1. In Home Assistant create a **dedicated non-admin user** for the agent and, logged in as that user, a **long-lived access token** (Profile → Security). The token lives in the DepthNet database; a non-admin token limits what it can do if it ever leaks.
2. Open the preset → **Capabilities → Home**, choose **Home Assistant** and fill in:

| Field | Description |
|---|---|
| **Home Assistant URL** | As reachable from the DepthNet containers, e.g. `http://192.168.0.10:8123` |
| **Access token** | The token from step 1. Never shown to the agent. |
| **Cameras** | `alias=camera.entity`, one per line. Optional `\| covers=sofa, desk` says what the camera can see — so that "nobody on camera" is not read as "nobody home". |
| **Sensors** | `alias=entity`, one per line. A binary sensor with no device class: add `\| closed/open`. |
| **Batteries** | `alias=battery sensor` — not listed as sensors, only raised when low |
| Thresholds | Silent after (hours), low battery (%), open too long (hours) |
| PTZ | Allow turning, longest move, wait for a preset move, snapshot after turning |

The agent sees only aliases. Entity ids, the address and the token stay here.

3. Save, then **Test**.

## What Test checks

| Check | Fails when |
|---|---|
| Connection | The hub is unreachable or rejects the token (stops here) |
| Entities | A configured entity is not in the hub — usually renamed there |
| Cameras | A camera gives no frame |
| Decoding | Frames arrive but cannot be decoded — GD built without JPEG support. Without decoding, "wait until the picture stops moving" cannot tell anything |
| History | The `recorder` integration is not loaded, or history cannot be read |

Entities that exist but are `unavailable` right now are listed, not failed.

## Files

```
app/Contracts/Agent/Capabilities/
  HomeProviderInterface.php          — transport contract: ping, states, history, camera, service
  FrameSignatureInterface.php        — "did the picture change?"
app/Services/Agent/Capabilities/Home/
  HomeRegistry.php
  HomeTester.php
  HomeException.php                  — normalized failure reasons, scrubbed messages
  Config/EntityMapParser.php         — alias=entity | hints
  DTO/                               — EntityState, CameraFrame, HomeInfo, EntityRef, HomeSettings
  Drivers/HomeAssistantProvider.php  — REST
  Frames/GdFrameSignature.php
  Traits/ProvidesHomeFields.php      — settings shared by every home driver
```
