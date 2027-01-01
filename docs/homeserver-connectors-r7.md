# R7 Cloud scheduling, commerce and approvals

These changes live in VP3 Cloud. The joint checks use the unmodified HomeServer
R7 release at `22beb998882bab110912e6913cf81c79b108ba29`. The existing booking
and Profile Commerce services still perform the work. Pairing, device credentials,
workspace sync and Fitness are outside this change.

## Upgrading a Cloud installation

1. Back up the database and run the existing Cloud upgrade before enabling
   connectors. The existing scheduling and commerce setup hooks create
   `homeserver_connector_grants`. A fresh install uses the same hooks.
   Keep receipt rows through upgrades and rollback. Drain prior workers before
   switching versions. A pre-R7 worker cannot enforce the new grant checks.
2. Check **Settings → HomeServer → Scheduling and Commerce**. Each connector
   needs its own permission. Old credentials are unbound and cannot be
   promoted automatically. A missing grant table or unique index keeps the
   affected connectors disabled. Correct the schema before enabling access.
3. For a compatible, online custom WebSocket relay, enable the desired connector
   and confirm its scope. Cloud sends a new inactive credential and waits for
   HomeServer to confirm its binding, version and capabilities. A delayed
   acknowledgment cannot reactivate a replaced grant.
4. **Revoke access** disables only that connector. If a write failed, use
   **Confirm revocation** and check the current state before trying setup
   again. A failed confirmation keeps the credential blocked.

The standard outbound HTTPS session still supports ordinary requests and R7
approval decisions. It cannot configure reverse connectors. Cloud keeps their
credentials out of the general HTTPS queue. Do not disconnect or replace a
working session to clear a connector warning.

## Resolving a missing reply

| Action | Safe next check |
| --- | --- |
| Booking, reschedule or cancellation | R7 can look up the original key, operation and arguments once. Confirm the booking in Scheduling if the lookup is inconclusive. |
| Fulfillment | Commerce v1 has no receipt lookup. Check the existing order and fulfillment history in Cloud. Do not automatically issue another update. |
| Approve or deny | Check the decision receipt. If it stays unverified, inspect the original request on HomeServer. An expired decision never re-enters the queue. |

A reservation is committed before the business operation starts. A verified
replay returns the recorded result for the same owner, grant, action and input.
A reserved key without a proven result remains on hold. This includes a crash
before dispatch. Do not delete the reservation or create another key to bypass
review. New approvals cannot repeat the current fulfillment stage or move a
fulfilled order back to processing through this connector.

HTTPS approval delivery requires an R7 worker that advertises deadline support.
The original server deadline travels with the request. An older worker can
still process ordinary messages. A timeout, stale contact, mismatched result
or changed authorization cannot establish successful completion. Custom relay
approval handling retains its existing transport behavior.

## Reproducing the joint checks

Use the workflow in `.github/workflows/homeserver-r7-status-phone.yml` with
PHP, Node, Chromium, Python and a disposable loopback MySQL server. The
database account must be allowed to create and drop test databases and
triggers. The tests use synthetic bookings and orders. They do not contact
payment providers or a physical PC.

    php tests/homeserver-readiness-r7.php
    php tests/homeserver-connector-grants-r7.php
    php tests/homeserver-decision-r7.php
    node tests/homeserver-decision-r7.mjs
    node tests/homeserver-connector-settings-r7.mjs
    python -B tests/homeserver-connectors-joint-r7.py ../native
    python -B tests/homeserver-approval-joint-r7.py ../native

The PHP and joint tests use `VP3_CONNECTION_MYSQL_DSN`,
`VP3_CONNECTION_MYSQL_USER` and `VP3_CONNECTION_MYSQL_PASSWORD`. The separate
inference concurrency test needs MySQL performance schema lock tables.
