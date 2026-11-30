# PanicHat

Hardhat safety system: an ESP32-S3 hardhat, an ESP32-C3 gateway that hosts the Wi-Fi, and a PHP/MySQL supervisor site
(roles, alerts, workers, devices, incidents, settings, audit log, simulator).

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
Demo data loads on first start. Logins: `admin / admin1234`, `supervisor / super1234`, `tech1 / tech1234`.
Use **More → Simulator** (admin) to send fake hat messages and watch alerts appear.

> GitHub Pages cannot run this: it only hosts static files, and this site needs PHP and MySQL.

**XAMPP** — copy the folder to `htdocs/PanicHat2`, start Apache + MySQL, open http://localhost/PanicHat2/ and press
*Load demo data* (or create the first admin). Edit `config.php` if your MySQL has a password.

## With the real hardware

1. Flash `firmware/c3_gateway/c3_gateway.ino` to the C3 (library **LoRa** by Sandeep Mistry, USB CDC On Boot = Enabled).
2. Flash `firmware/s3_hat/s3_hat.ino` to the S3 (libraries **LoRa**, **WebSockets** by Markus Sattler).
3. Join the PC running the site to Wi-Fi **PanicHat** (password `panichat1`). `C3_URL` in `config.php` is `http://192.168.4.1`.
   With Docker Desktop on that PC it works as-is; in Codespaces the C3 is unreachable, so use the simulator there.
4. The hat appears under **Devices** by itself. Assign it to a worker on **Workers**. Press the SOS button: the hat buzzes
   once when the C3 confirms, the alarm pops up on the site, and **Acknowledge** makes the hat buzz twice.
5. **More → Voice**: the hat's IP is filled in automatically. Voice needs the page opened as `http://localhost…`
   because browsers block the microphone on plain `http://192.168…` addresses.

Quick checks: the C3 status page at http://192.168.4.1 shows the hat and recent events; **Monitor** shows the gateway as
online and the hat's Link as *Both OK* (Wi-Fi) or *Voice down* (heard over LoRa only).

## What changed from the first version

- Menu cut to Monitor, Alerts, Workers, Devices + a **More** menu (Incidents, Voice, Accounts, Settings, Audit log, Simulator).
- Monitor: one *Link* column instead of separate LoRa / Voice radio columns; the floor plan only shows when a map or beacons exist.
- Docker, Codespaces and CI files added; `config.php` reads environment variables (XAMPP defaults unchanged).
- New C3 link (`includes/c3.php`): hats register themselves and SOS / fall / cancel feed the normal alert flow.
  This path has **no HMAC signing**: the Wi-Fi password is the only protection (fine for a proof of concept).
  The old gateway paths (`api/ingest.php`, `bridge/`) still work.

## Status

Not tested on real hardware, and the Docker setup has not been run yet. The C3 sketch, S3 sketch and the C3 ingest code
were written and reviewed but never executed against MySQL or real boards. Not in the S3 sketch yet: fall detection, GPS,
microphone, PTT, battery reading (the site shows battery as n/a). LoRa messages use the format `HAT-01|SOS|<counter>`,
so the old `SUPERVISOR|…` test sketches will not trigger alerts.
