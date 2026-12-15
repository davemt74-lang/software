# Registered products · Hardware Phase 5

## Try the welcome mat

Run **Admin → Database Upgrade** with a backup. In **My hardware**, open a paid,
shipped manufactured product and register the serial on its current label.
Select **Use welcome mat profile**, review the controller, power and pressure
sensor, then save. Optional sensors and forwarding start off. Enable Main Feed
alerts and explicitly choose an approved owner phone if you want test alerts.
Both sides must allow updates on the communication profile.

Choose **Start simulator**, **Simulate step**, **Release pressure** and **Fail
pressure sensor**. A held reading produces one event. Select the fault in the
diagram or with the component buttons. **Review service request** opens the
existing form for review. **Restore sensor** sends a new unloaded report. The
battery and firmware controls change simulated reports only. Stop the simulator
to revoke its credential. If a tab exits abruptly, revoke the old connection
from My hardware before starting another.

Simulations may create real messages when enabled. Phone updates use the regular
request limits and notification switch. The newest event distinguishes saving
an update from queuing a push. Receipt on an actual phone requires separate
verification. Device activity never creates a new conversation. If no private
Main Feed exists, history shows that outcome. The owner may still use a selected
phone. Up to four alert attempts per minute per unit are allowed.

## Device interface

Use the standard HTTPS device endpoint and v1 envelopes. With the repository
Python client, call `start_pairing("manufactured-v5", kind="physical", serial="MAT-1")`
with the printed serial. Show the code to the owner. The owner reviews the code
on the matching unit and approves its capabilities. Use the existing verifier
exchange, session, policy, sequence and credential rotation operations. Pairing
validates the association claimed by the device. It does not attest the board.

The session and policy responses include the approved component IDs. A client
must honor both reporting permission and that list. A digital sensor in ready
state requires its reading. The following example shows only a state payload.

```json
{
  "firmware_version": "1.2.0",
  "sdk_version": "5",
  "source": "device_report",
  "board_link": "unverified",
  "components": {
    "controller": {"state": "ready"},
    "power": {"state": "ready", "measurements": {"battery_percent": 76}},
    "pressure": {"state": "ready", "measurements": {"pressed": 1}}
  }
}
```

Contact uses `open` in place of `pressed`. Both values are integers, 0 or 1.
Omitted, stale and unknown states never imply a working component. A pressure
fault can use `{"state":"error","error_code":"pressure_fault"}`. The diagnostic
rules use bounded states and readings. Device text cannot supply instructions.
Health expires after 90 seconds independently from a heartbeat. Firmware is
reported only. There is no firmware writer or hardware actuation path.

## Operations and limits

The installer adds product code, profile and history tables. The last 250
lifecycle events per purchased unit retain their original serial and origin.
Existing packing and warranty history stays in the Store. Authorization to
return a product revokes its link. Replacement hardware starts empty.

Set `vp3_hardware_connected_enabled_v5` to `0` to stop new connections,
monitoring and telemetry for these products. Revoke affected links in the
owner's device list before rolling back code. Retain the additive tables.
Existing starter kits use the original profiles.

## Verification

- Run `php tests/hardware-store-v1.php` on SQLite and a disposable MySQL database.
  The signed payment fixture includes the service test in
  `tests/hardware-device-products-v5.php`. Phone delivery uses a fake transport.
- Run `node tests/hardware-store-browser-v1.mjs` for QR registration, the
  rotatable monitor, fault handling, recovery and service. Screenshots appear in
  `artifacts/hardware-store/`.
- Run `php tests/hardware-device-v1.php` and
  `python3 tests/hardware_device_client_v1.py` for kit and HTTPS regressions.
- Verify the merged archive manifest, then repeat the disposable tests against
  the extracted application before publishing the ZIP. Physical qualification
  needs a real board, its firmware, a calibrated pressure input and a subscribed phone.
