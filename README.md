# ZeroMOUSE for IP-Symcon

Module for the **ZeroMOUSE** AI prey detection (add-on for microchip cat flaps such as SureFlap, and the ZeroMOUSE cat flap) via the manufacturer cloud.

> **Unofficial.** ZeroMOUSE does not publish an API. The module uses the cloud interface of the app, reconstructed by the
> Home Assistant integration [JoergWall/zeromouse-homeassistant](https://github.com/JoergWall/zeromouse-homeassistant) (MIT).
> It can stop working after updates by the manufacturer. Not affiliated with ZeroMOUSE.

## Features
- Online state of the device, last event (prey, no prey, undecidable, went out …) with image, last prey with image
- Prey today / this month, entries and exits today, list of the recent events in the tile
- Settings (tile and variables): prey block on/off, behaviour when undecidable, lock time after prey; with the ZeroMOUSE cat flap also entry and exit mode
- Name of the cat: cat profiles of the ZeroMOUSE app, otherwise from **SureFlap Connect**
- **Message list (Meldungszentrale)**: prey (orange), offline (red), online again (green)
- **Info Announcements Gateway**: spoken announcement on prey (can be switched in the tile), optionally when offline
- Announcement interface `ZMOUSE_GetAnnouncement` for the scheduled **Info Announcements**
- Optional script on events (`EVENT`, `TEXT`, `CAT`, `TIME`, `INSTANCE`)

## Requirements
- IP-Symcon 7.1 or newer, PHP extension GMP (included in Symcon)
- ZeroMOUSE account without two-factor login

## Setup
1. Install the module from the Module Store, create an instance **ZeroMOUSE**.
2. Enter e-mail address and password of the ZeroMOUSE app, optionally select SureFlap Connect, message list and announcement gateway.
3. Add the instance to the tile visualization.

## Functions
| Function | Description |
|---|---|
| `ZMOUSE_Update(int $id)` | Reads state and events now |
| `ZMOUSE_SetPreyBlock(int $id, bool $on)` | Prey block on/off |
| `ZMOUSE_SetUndecidableMode(int $id, int $mode)` | 0 smart, 1 always open, 2 always block |
| `ZMOUSE_SetPreyBlockTime(int $id, int $seconds)` | 10, 15, 30, 60, 120, 300, 600, 900, 1800, 3600 |
| `ZMOUSE_SetEntryMode` / `ZMOUSE_SetExitMode` | only ZeroMOUSE cat flap |
| `ZMOUSE_GetAnnouncement(int $id, string $context)` | announcement interface v1 (JSON) |
| `ZMOUSE_GetState(int $id)` | device, state and events as JSON |
| `ZMOUSE_TestLogin(int $id)` | tests the login |

## License
CC BY-NC-SA 4.0 (see LICENSE). The cloud protocol follows JoergWall/zeromouse-homeassistant (MIT, Copyright (c) 2026 JoergWall).
