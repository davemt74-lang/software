# R7 private incident delivery and Cloud notifications

HomeServer keeps incident evidence in the encrypted local authority. The checkpoint monitor supplies ordered observations bound to the current vault, writer generation and permission revision. A missed backup can raise an attention notice. A missing heartbeat supplies no evidence of a failed drive. Storage transitions require a separate verified source.

A fresh trusted-channel grant is required on every read and acknowledgement. Closing Chat leaves the current incident on HomeServer. Reopening retrieves the latest state. There is no private browser push, deep link, caption, URL, receipt upload or Cloud history fallback. A grant for an ordinary paired phone confers no private alert access.

## Delivery evidence

The local ledger stores the latest observation per source, up to 32 superseded transitions and up to 64 account and device bindings per current transition. It allocates a delivery ID when an authorized endpoint first requests a transition. The endpoint checks the delivery ID on retries and acknowledges only its own current delivery. A newer transition supersedes an unacknowledged predecessor.

The disposable HomeServer test exercises this sequence. Letters below stand for randomly generated identifiers.

| Observation | Current incident and revision | Owner result | Phone result |
| --- | --- | --- | --- |
| Healthy baseline 2 | None | Empty | Empty |
| Attention 3 | A, revision 1 | Twelve concurrent reads return delivery B. | C stays pending while offline. |
| Attention 6, delayed recovery 5 | A, revision 1 | B stays current. Repeat acknowledgement is safe. | C remains current. |
| Recovery 7 with forced transaction abort | A, revision 1 | No new delivery | C remains current. |
| Committed recovery 7 | A, revision 2 | D acknowledged once | C is stale. E acknowledged once. |
| Delayed warning 6, healthy 8 | A, revision 2 | Empty | Empty |
| New attention 9 | New incident, revision 1 | New delivery ID | Independent delivery on next read |

## Cloud boundary

The Cloud sender checks storage provenance before enqueueing, at dispatch and on source resolution. Reserved markers and home-only destinations are refused. The existing ordinary Cloud service supplies a narrow title and body only after its own recipient and preview checks. A network failure can therefore reuse an authorized ordinary caption. Explicit withdrawal suppresses it. The paired phone's private preview setting displays the generic hidden-details message. A queued provider payload already handed to an older worker cannot be recalled. Keeping private data out of that payload is essential.

## Disposable checks

Run these from the Cloud repository. The optional legacy test reads the two shipped scripts from the indicated pre-upgrade revision. Browser tests use loopback and simulated notification delivery.

```sh
php tests/private-alerts-r7.php
php tests/phone-push-worker-v1.php
node tests/main-feed-push-v1.mjs
node tests/phone-push-service-worker-v1.mjs
node tests/phone-push-http-v1.mjs
node tests/alert-workers-v4.cjs
legacy=$(mktemp -d)
for worker in main-feed-worker-v1.js phone-service-worker-v1.js; do
  git show "5a31820b017bdb36dd1b83ab0f3d843d5e9fd29d:$worker" > "$legacy/$worker"
done
VP3_R7_LEGACY_WORKERS="$legacy" node tests/private-alerts-r7.mjs
```

Run `python -B tests/private_incidents_r7.py` from the HomeServer repository. These checks use synthetic records and mock notification delivery. They cannot certify a live provider, a physical lock screen or drive-failure recovery.
