# Live kit diagnostics v1

This milestone connects the existing bench firmware's **read-only driver status**
to an owner-approved Cloud installation and the existing Hardware Builds diagram.
It follows Cloud #1046 / HomeServer #395. It does not flash, deploy, sign firmware,
transfer media or operate physical components.

## Owner experience

In Hardware Builds, choose a matching **Purchased kit**, then its exact
**Installation** under Live kit diagnostics. Identical kits remain distinct by
unit and installation IDs. There is no model-name inference or automatic binding.
The diagram stays a planning schematic; its saved configuration and manual notes
are unchanged by diagnostics. Changing the build configuration clears selection.
Use My hardware for enrollment, permissions, connection tests and revocation.

Click a part or its accessible component button for driver state, report age,
error code and measurements actually supplied. The board inspector separates
controller and microphone; the LCD inspector separates display and touch.
Power remains unknown because neither bench SDK measures supply or battery.
Cables, charger fit and planned Wi-Fi lines have no measured status. The USB
gateway's authenticated contact does not prove a physical board or wireless link.

The view polls every ten seconds and expires component readings independently
after ninety seconds using server time plus a monotonic browser clock. Failed
reads, revoked/expired sessions, owner context changes and changed configurations
withdraw cached readings. Recovered readiness needs a fresh valid component report.
Simulated installations and ready labels remain visibly marked as simulations.

## HomeServer reader

From the HomeServer repository, with Python 3.10+ and pyserial installed for a
physical port:

```sh
python tools/connected-devices/diagnose.py https://YOUR-SITE/api/device-link-v1.php --port COM7
python tools/connected-devices/diagnose.py https://YOUR-SITE/api/device-link-v1.php --profile screen-camera-starter-v1 --port COM8
python tools/connected-devices/diagnose.py https://YOUR-SITE/api/device-link-v1.php --simulate
```

Select a local port explicitly. Remote serial URLs and automatic port scanning
are rejected. Approve the displayed pairing code for the exact purchased unit
in My hardware before the tool opens serial. Credentials remain in RAM; restarting
requires a new pairing, so revoke unused records. No service starts automatically.
Only one process may own the serial port; close the bench GUI before connecting.

Both readers reuse the released SDK parsers and bounded HELLO/STATUS operations.
They never record, play, start a camera, test a screen, cancel or erase RAM on
close. Hardware driver flags mean initialization, not functional testing or consent.
Cloud reporting permission and the current session are freshly checked by the read-only
`report_authority` operation before port access, each STATUS
and publication. Any policy/authentication uncertainty closes serial and clears
the local reading. USB loss, malformed status, incompatible firmware, reboot or
Audio Starter identity change produces unavailable/unknown components and closes
the port. The gateway can stay online while its board link is disconnected.
Enter `r` to explicitly review/reconnect the selected port; this opens a fresh
Cloud session and fences old acknowledgements. There is no automatic reconnect.
S31 has no persistent authenticated board identity; selecting the same port cannot
establish that it is the same physical kit. This remains an operator association.

The optional strict report fields are `source` (`device_report`, `usb_driver`,
`simulation`) and `board_link` (`connected`, `disconnected`, `unverified`). Old
reports retain safe defaults. Simulated enrollments cannot claim USB provenance
or a physical link; physical enrollments cannot claim simulation provenance.
Disconnected reports cannot contain ready components. All fields remain untrusted
claims under the existing installation/session/policy/replay fences.
Connection-test acknowledgements establish gateway delivery only, including
when USB is disconnected; they never refresh or fabricate component readings.

## Qualification and scoring

The bounded software target is 10/10 for each row below after its current-head
hosted gates pass. Local evidence is complete; publication, hosted qualification
and merge are recorded in the follow-up PRs. No unrun gate counts as passing.

| Section | Completion criteria | Local evidence |
| --- | --- | --- |
| Typed diagnostics and authority | Strict provenance; fresh policy; exact unit/session; stale/revoked data withdrawn | 105 service checks on SQLite and MySQL; six actual verified-HTTPS/PHP/database scenarios |
| Both read-only board readers | Real retained parsers; no mutations on connect/read/close; faults, unplug, reboot, explicit reconnect | 15 native tests with fragmented serial doubles; existing SDK suites retained |
| End-to-end gateway | Actual parser bytes reach verified HTTPS and real database; lost reply, reconnect, revoke and policy withdrawal | Three native-to-Cloud HTTPS scenarios for both physical gateway profiles and explicit simulation |
| Live diagram and owner isolation | Exact purchased unit and installation; clickable parts; separate mic/touch; no manual-state writes | 27 Chromium checks, actual backend and two identical purchased kits |
| Recovery, privacy and responsive UI | Stale/offline/revoked/error clears; no sensor access; existing Chat; no nested scrolling | Same browser/bridge regressions; desktop/tablet/mobile screenshots |

CI extends existing Section 15 storage/MySQL/browser jobs and native Windows/Linux
plus PR Core; CI-G1 and the 26-workflow Cloud inventory stay intact. The native
vendored client/CLI/contract digests pin an exact published canonical Cloud commit.

Physical acceptance remains **pending hardware**: both USB adapters/ports,
actual driver flags, cold starts, power, touch, screen, microphone, speaker and
camera must be checked on the purchased units. Authenticated embedded identity,
protected persistent credentials, media transport, signed updates and per-kit
Tracky federation remain later work. This milestone does not earn a full production
Device OS 10/10 or authorize a live-site deployment.
