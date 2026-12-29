# R7 System Health in VP3 Cloud

The HomeServer button reports saved contact, the time of the latest known
heartbeat, the time of this Cloud check and the browser's request duration.
That duration includes the Cloud request. It cannot measure a phone stream,
the HomeServer round trip or disk performance.

The new GET uses the current account, the account ID on the rendered button
and existing account access controls. Its projection reads current records.
Polling and opening this view must never reconcile a connection, start a
relay, send a command, update pairing or select a recovery action. With a
missing route or uncertain identity, expect unavailable evidence. The
existing explicit details and administration controls remain separate.

On the PC, a local owner can open **Setup & Diagnostics → System Health**.
Only the local application can read the passive storage report. This release
adds no Cloud transfer of backup or save evidence. A working Cloud connection
alone says nothing about protected commits or physical drive survival.

## Disposable checks

Run from this repository with PHP SQLite and Playwright installed.

    php tests/homeserver-status-r7.php
    python3 -B tests/homeserver-health-http-r7.py
    node tests/homeserver-status-r7.mjs

Run the HomeServer R7 recovery and qualification suites with this checkout
selected by VP3_CLOUD_SOURCE for the separate, existing HTTP sync test.
Rollback the matching scripts, sidebar and endpoint together. Do not alter
connection records, device permissions or grants.

## Connected phone diagnostics

Open **HomeServer** in DDD or the Agent Chat sidebar on the HomeServer PC.
The phone check links to a static guide at the default loopback address.
Enter the existing local owner view to see private storage and media evidence.
A Cloud connection alone never proves sensor delivery. No status request opens
a device or sends diagnostic results to Cloud.

On a connected owner phone, go to **Phone settings → Connection health → Test
camera & microphone**. Preview either camera or test the microphone locally.
Start a request from local System Health to check delivery. Enter the one-time
key from the receiver, verify the last six characters of the HomeServer ID
and review each input. For video without sound leave the mic off. Microphone
only works with the camera closed. To share sound select **Include microphone**
and **Share for test**. The direct route lasts up to 60 seconds after approval.
Stop either input on the phone or end the whole test from either screen.

The new actions use the original holder cookie path and the active native
HTTPS session as separate credentials. They check the account, current phone
role, credential generation, policy revision, expiry, device identity, calls
and existing media use. They never issue or refresh pairing or sensor grants.
The device-only bootstrap loads the normal account permission functions
without starting a browser session or running background work. No migration,
Chat post, remote command, media upload, recording or network fallback is used.

The server stores one short-lived signaling slot per owner in a private
directory outside the application under the PHP temporary directory. PHP
workers must share that filesystem with private permissions and file locking.
It holds encrypted peer descriptions and opaque session metadata. The key
never enters the requests. Explicit stop clears ciphertext, abandoned slots
expire on the server and stale files are pruned on subsequent opens in that
lock group. A direct WebRTC connection carries the test and delivery evidence.
The browser software at both ends must be trusted. No cellular relay, remote
recovery view, A/V sync certification or OB1 access is added.

Run `php tests/homeserver-status-r7.php`, `node tests/homeserver-status-r7.mjs`
and `node tests/private-capture-r7.mjs` with PHP SQLite and Playwright Chromium.
The corresponding HomeServer test `tests/phone_joint_r7.py` uses this checkout
through VP3_CLOUD_SOURCE. Both copies of the direct transport must match.
Physical browser, phone and Windows qualification is separate.
