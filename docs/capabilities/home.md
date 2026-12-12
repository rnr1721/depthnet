# Home Capability

The Home capability connects a preset to a smart-home hub — Home Assistant today — so the agent can read sensors and look through cameras. It is infrastructure: the hub, the token, which entities the agent may see, and the thresholds that decide what is worth an alert.

> Status: the capability (connection, settings, **Test**) and `HomeService` (readings, alerts with acknowledgements, history verdicts, snapshots, turning) are in place. The plugin on top of the service, placeholders and events come next. Until then the local `HomePlugin` keeps working as before.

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

## How the service is built

`HomeServiceInterface` is what the rest of DepthNet uses. It returns data (DTOs), never text; `HomeFormatter` is the one place that phrases it for the agent. Everything is injected:

| Seam | Default | Swap it to |
|---|---|---|
| `home.alert_detectors` (tag, order = precedence) | missing → unavailable → battery → doubt → open too long | add a rule: one class, one line in the tag |
| `PtzResolverInterface` | `ReolinkPtzResolver` | support another camera brand's PTZ entity names |
| `FrameSignatureInterface` | `GdFrameSignature` | another decoder |
| `SleeperInterface` | `LaravelSleeper` | tests: move the clock instead of waiting |
| `Psr\Clock\ClockInterface` | Carbon's default factory | tests: `CarbonImmutable::setTestNow()` |

Two caches carry over from the local plugin under the same keys, so moving to the capability loses nothing: our memory of when a value last changed (`home_val_*`, keyed by hub URL and entity) and acknowledgements (`home_acks_<preset>`).

One behaviour differs from the plugin: when camera frames arrive but cannot be decoded, waiting for a move to finish says *"could not compare frames"* instead of *"still changing"*.

## Files

```
app/Contracts/Agent/Capabilities/
  HomeProviderInterface.php          — transport contract: ping, states, history, camera, service
  HomeServiceInterface.php           — what the plugin, placeholders and events use
  FrameSignatureInterface.php        — "did the picture change?"
app/Services/Agent/Capabilities/Home/
  HomeRegistry.php
  HomeTester.php
  HomeService.php                    — the house for one preset (implements HomeServiceInterface)
  Alerts/                            — Alert, AlertSubject, one detector per rule
  History/                           — HistoryAnalyzer (Ada's verdicts), HistorySummary, Verdict
  Memory/                            — ValueMemory (held since), DoubtEvaluator, AckStore
  Camera/                            — SettleWaiter, SleeperInterface
  Ptz/                               — PtzResolverInterface, ReolinkPtzResolver
  Format/                            — HomeFormatter (all agent-facing text), BinaryLabels
  HomeException.php                  — normalized failure reasons, scrubbed messages
  Config/EntityMapParser.php         — alias=entity | hints
  DTO/                               — EntityState, CameraFrame, HomeInfo, EntityRef, HomeSettings
  Drivers/HomeAssistantProvider.php  — REST
  Frames/GdFrameSignature.php
  Traits/ProvidesHomeFields.php      — settings shared by every home driver
```
