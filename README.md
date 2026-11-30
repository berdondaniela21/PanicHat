# PanicHat

Hardhat safety system: an ESP32-S3 hardhat, an ESP32-C3 gateway that hosts the Wi-Fi, and a PHP/MySQL supervisor site
(roles, alerts, devices and nodes, incidents, settings, audit log).

```
 S3 hardhat ──Wi-Fi (UDP)──┐
            ──LoRa (backup)─┤   C3 gateway: Wi-Fi "PanicHat" @ 192.168.4.1
                            └──► keeps hat status + alert events, serves /api/events
                                         ▲
 PC joined to "PanicHat" ── this site ───┘  pulls every ~2 s, creates alerts, can buzz the hat / send voice
```

## Run it (no hardware needed)

**Docker / GitHub Codespaces** — the easiest way

```
docker compose up --build
```
Open http://localhost:8080. In Codespaces click **Code → Codespaces → Create**, then open the forwarded port 8080.
Demo data loads on first start. Logins: `supervisor / super1234`, `worker / worker1234`.
There is no simulator: hat data only appears when the C3 gateway is reachable.

> GitHub Pages cannot run this: it only hosts static files, and this site needs PHP and MySQL.

**XAMPP** — copy the folder to `htdocs/PanicHat2`, start Apache + MySQL, open http://localhost/PanicHat2/ and press
*Load demo data* (or create the first supervisor). Edit `config.php` if your MySQL has a password.

## With the real hardware

1. Flash `firmware/c3_gateway/c3_gateway.ino` to the C3 (library **LoRa** by Sandeep Mistry, USB CDC On Boot = Enabled).
2. Flash `firmware/s3_hat/s3_hat.ino` to the S3 (libraries **LoRa**, **WebSockets** by Markus Sattler, **TinyGPSPlus** by Mikal Hart).
3. Join the PC running the site to Wi-Fi **PanicHat** (password `panichat1`). `C3_URL` in `config.php` is `http://192.168.4.1`.
   With Docker Desktop on that PC it works as-is; in Codespaces the C3 is unreachable, so there you only see the demo accounts and pages.
4. The hat appears under **Devices** by itself. Register the C3 under **Devices → Register node** as `C3` (Supervisor node).
5. Calibrate once: lay the hat flat and still, then send `C` on the S3 serial monitor (or hold PTT while powering on).

### What the hat does

| Feature | Behaviour |
|---|---|
| Links | Wi-Fi to the C3 is the main link (heartbeat 5 s). LoRa is the always-on backup (heartbeat 30 s). The site shows both. |
| SOS | Press the SOS button: sent at once on both links, with the last GPS position, repeated until the C3 confirms. |
| Fall | MPU6050 free-fall → impact → lying still. A confirmed fall sends FALL immediately (with peak g and position). For 30 s the PTT button sends CANCEL ("I'm OK") instead of talking; the site then closes the alert as a false alarm. |
| GPS | NEO-6M position every 10 s (Wi-Fi) / 60 s (LoRa). Shown in alert details. |
| PTT | Hold to talk. The mic streams to the **More → Voice** page (press *Listen to hat*) and the speaker is muted meanwhile. Supervisors get a notification when a hat starts talking. |
| Vibration | 1 short: SOS sent / PTT on · 1 long: C3 confirmed · 2 long: supervisor acknowledged · 3: buzz from the site · 4 quick: fall detected · 5 fast: alert not confirmed. Calibration: 1 long = start, 2 short = done, 5 fast = failed. |

Pins: LoRa SCK 12, MISO 13, MOSI 11, NSS 10, RESET 9, DIO0 8 · MPU6050 SDA 1, SCL 2 · GPS TX→GPIO18, RX←GPIO17 ·
MAX98357A BCLK 4, LRC 5, DIN 6 · INMP441 SCK 7, WS 16, SD 21 · SOS GPIO38 · PTT GPIO47 (confirm it is exposed on your board) · vibration driver GPIO15.

Serial commands on the S3: `C` calibrate · `D` live g/gyro stream · `S` test SOS · `F` test FALL · `G`/`R` status.

Voice needs the site opened as `http://localhost…` for talking *to* the hat (browsers block the microphone on plain `http://192.168…`).
Listening *to* the hat works from any address.

Quick checks: the C3 status page at http://192.168.4.1 shows the hat, both links, GPS and PTT state; **Monitor** shows each hat's
two links: Wi-Fi (primary) and LoRa (backup). If Wi-Fi drops while LoRa still hears the hat, supervisors get a notification and the
hat shows "backup link in use".

## What changed from the first version

- Workers are gone (no Workers page, technician logins or worker fields). Alerts and incidents show the hat instead.
- Monitor now shows each hat and the node it is connected to, plus the supervisor/repeater nodes and which hats each one serves. Battery and location columns removed.
- Menu cut to Monitor, Alerts, Devices + a **More** menu (Incidents, Voice, Accounts, Settings, Audit log).
- Monitor: one *Link* column instead of separate LoRa / Voice radio columns. Beacons, the floor plan / map and the simulator are gone.
- Devices: new **Nodes** section. **Register node** (supervisor) records a node as a *Supervisor node* or a *Repeater node*, with label and address. Register the C3 as `C3` and its status follows the gateway; repeater nodes show "Not heard yet" until a data path for them exists.
- Docker, Codespaces and CI files added; `config.php` reads environment variables (XAMPP defaults unchanged).
- New C3 link (`includes/c3.php`): hats register themselves and SOS / fall / cancel feed the normal alert flow.
  This path has **no HMAC signing**: the Wi-Fi password is the only protection (fine for a proof of concept).
  The old gateway paths (`api/ingest.php`, `bridge/`) still work.

## Status

Nothing here has been run on real hardware, and the three sketches have not even been compiled (the build tools were not
reachable where they were written). Expect to fix a compile error or two on the first build; paste the exact message and it
can be fixed quickly. The Docker setup and the new PHP code have not been run against MySQL either.

The fall thresholds in `s3_hat.ino` (free-fall 0.5 g, impact 3 g / 8 g, still for 2 s) are starting values, not validated.
Record real motion with the `D` command (walking, sitting, a controlled safe drop onto a mattress) and tune them before
relying on fall detection. Battery is not measured yet (shown as n/a). LoRa messages use the format `HAT-01|SOS|<counter>|…`,
so the old `SUPERVISOR|…` test sketches will not trigger alerts.


## Wearer calibration and live alert updates

Supervisors have a **Calibrate hat** page (More menu). Pick the hat, then the wearer should calibrate with the hat fitted normally, head in a natural forward-facing position, and remain still for about two seconds after starting calibration. The existing MPU6050 calibration routine checks that the sensor is stable and stores gyro bias / accelerometer scale in the hat's flash. Two short vibrations indicate success; five quick vibrations indicate failure. The website sends `SUP|CAL` through the C3 gateway, so both the C3 and S3 firmware must be updated before using the page.

The web app checks for new alerts every second and immediately checks again when the browser tab regains focus. This is near-real-time polling, not a persistent WebSocket connection; delivery still depends on the hat-to-gateway and gateway-to-server links, the PHP app being reachable, and the browser remaining connected. Browser alarm audio may require one user interaction to unlock.

Calibration is a sensor baseline procedure, not a validation of fall-detection performance. Validate fall detection with safe, controlled tests and tune thresholds before operational use.

## Roles

Two roles only: **supervisor** (full control: accounts, devices, nodes, settings, audit log, hat calibration) and **worker** (monitors hats, handles alerts, incidents, voice). Technician accounts no longer exist. Databases created before this change: run `migrate_roles.sql` once.
