# Zendure Local for IP-Symcon

Reads and controls a Zendure SolarFlow (tested target: SolarFlow 2400 AC+) **without the Zendure cloud**,
through the Symcon MQTT Server.

Draft, version 0.1. Nothing here has run on a Symcon system yet.

## How the data gets here

The device keeps its cloud MQTT client; local DNS points `mqtteu.zen-iot.com` at your own Mosquitto
(EMQX test certificate, TLS 8883). That Mosquitto answers `register` / `time-sync` and bridges to the
Symcon MQTT Server:

| Direction | Device | Symcon |
|---|---|---|
| device → Symcon | `/<pk>/<id>/...` | `zendure/data/<pk>/<id>/...` |
| Symcon → device | `iot/<pk>/<id>/...` | `zendure/cmd/<pk>/<id>/...` |

The broker container lives outside this repo (`~/zendure-mqtt-test`).

## Setup

1. Add this repository in the Module Control (Modules → `+`).
2. Create an instance **Zendure SolarFlow**. It connects to an MQTT Server instance as its parent.
3. Enter the product key and device ID (SolarFlow 2400 AC+: product key `5fG27j`; the device ID is in the
   topics, or in the BLE greeting). The base topic is `zendure` unless the bridge uses another prefix.
4. **Request full report** in the instance form sends `getAll`; the variables fill in within seconds.

## Variables

Created at once: online state, last update, SoC, battery state, output to home, input from grid, net power,
battery charge/discharge power, device temperature, grid, bypass, battery heating, SoC limit state,
AC mode, output/input limit, maximum output/charge power, and the controls below.
Created on the first report that carries them: solar power (total, PV1-4), off-grid socket power, reverse
flow, battery voltage, Wi-Fi signal, SoC calibration, automatic heating, LED.
Per battery pack (from `packData`): SoC, state, power, temperature, voltage, current.

Reports can be partial: only the properties a report carries are updated.

### Energy counters

The device reports no energy totals, so the module integrates the AC power itself, as Zendure-HA does:

| Variable | Integrates | Meaning |
|---|---|---|
| Energy charged (kWh) | Input from grid | What went into the device at the AC side |
| Energy discharged (kWh) | Output to home | What came out of the device at the AC side |

- Each report's power counts until the next report. The device reports every few seconds, also at 0 W.
- After a gap longer than *Offline after no report for*, the power in between is unknown: nothing is counted.
- They rely on the device's own power readings (accuracy unknown). Standby draw from the grid is probably not
  in them; a load on the off-grid socket may count as charged (both unverified).
- Discharged ÷ charged over a period that starts and ends at the same SoC is the round-trip efficiency at the
  AC side.
- For statistics, log them in the archive with aggregation type *Counter*.

## Controls

| Variable | Writes | Notes |
|---|---|---|
| Power setpoint (W) | `acMode`, `outputLimit`, `inputLimit` | > 0 discharges to the home, < 0 charges from the grid, 0 stops; as Zendure-HA `_limits()`. Clamped to the reported maximum output/charge power |
| Minimum SoC (%) | `minSoc` (×10) | 0-50 %. Followed by `fetchHems` after 2 s, as Zendure-HA does |
| Maximum SoC (%) | `socSet` (×10) | 70-100 % |
| Off-grid socket mode | `gridOffMode` | Normal / Economic / Off |
| Energy export | `gridReverse` | Disabled / Allowed / Forbidden |
| Smart mode | `smartMode` | See below before using it |
| Automatic battery heating | `autoHeat` | |
| LED | `lampSwitch` | |

A control variable takes the requested value as soon as the command is sent (Symcon convention, so callers
such as an energy manager see their request accepted); the next report overwrites it with what the device took.

Functions: `ZSF_SetPower($id, $watts)`, `ZSF_Refresh($id)`, `ZSF_WriteRaw($id, '{"prop": value}')`,
`ZSF_GetFirmware($id)`.

`inverseMaxPower` (maximum output) is deliberately read-only: it is the inverter limit set in the app and
may be what keeps the device within the legal limit of your installation.

## Open points

- **`smartMode` means two different things in the two sources.** The zenSDK doc says "whether settings are
  written to flash"; Zendure-HA uses it for how the off-grid socket is fed, and avoids writing it because
  every write of it is a flash write. Find out what it does on your device before changing it, and before
  steering the setpoint often: frequent limit writes may wear the flash if they are stored there.
- **`socLimit` 1 and 2** are labelled "max reached" / "min reached". The zenSDK doc only gives the range
  0-2; compare with the app.
- **`minSoc` / `socSet` scaling** follows Zendure-HA (tenths of a percent, 100 = 10 %). The zenSDK doc
  lists them in %; check the first report.
- **Payload encoding**: payloads are sent as plain JSON, like the Home Connect module. Received payloads in
  hex form are decoded too, in case the MQTT Server delivers them that way.
- **Write confirmation**: replies from the device to writes (if any) are not handled; the module relies on the next report.
