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
