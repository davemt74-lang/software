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

Cloud checks the source before adding an alert to a queue, again at dispatch, and when a recipient opens it. A protected storage marker, a Home-only destination, or a native incident record in structured context blocks delivery. The policy recognizes the records in an `alerts.read` response even without an outer label. It does not try to infer private provenance from words in ordinary messages. Producers must preserve the source metadata.

The bell, activity history, Chat cards, saved return digests, extension and voice presentation filter historical notices as well. These checks leave stored rows intact. A paired phone's private Cloud conversations and ordinary HomeServer connection updates remain eligible under their existing permissions.

An ordinary Cloud push carries a bounded title and body only after recipient and preview checks. A temporary network failure can reuse that authorized caption. Explicit withdrawal, an unknown preview scope or malformed preview JSON suppresses it. The phone's hidden-details setting shows a generic notice only while the ordinary source remains valid. Workers reject unknown fields and reuse the existing event reference for duplicate suppression. Cloud cannot recall a payload already handed to a provider.

## Disposable checks

Run these from the Cloud repository. The optional legacy test reads the two shipped scripts from the indicated pre-upgrade revision. Browser tests use loopback and simulated notification delivery.

```sh
php tests/private-alerts-r7.php
php tests/phone-push-worker-v1.php
node tests/main-feed-push-v1.mjs
node tests/phone-push-service-worker-v1.mjs
node tests/phone-push-http-v1.mjs
node tests/alert-workers-v4.cjs
node tests/private-alerts-r7.mjs
```

For the optional compatibility check, use a checkout containing the pre-upgrade Cloud commit.

```sh
legacy=$(mktemp -d)
for worker in main-feed-worker-v1.js phone-service-worker-v1.js; do
  git show "9714e97cfbdb95066a214bd159d151da80f1c562:$worker" > "$legacy/$worker"
done
VP3_R7_LEGACY_WORKERS="$legacy" node tests/private-alerts-r7.mjs
rm "$legacy/main-feed-worker-v1.js" "$legacy/phone-service-worker-v1.js"
rmdir "$legacy"
```

For SQL dispatch and rollback checks, set `VP3_TEST_MYSQL_DSN`, `VP3_TEST_MYSQL_USER` and `VP3_TEST_MYSQL_PASS` for a disposable local database server. Run `node tests/alert-workers-v4.cjs --with-mysql` with Playwright and Chromium available. Each fixture creates and removes its own schema.

Run `python -B tests/private_incidents_r7.py` from the HomeServer repository. These checks use synthetic records and mock notification delivery. They cannot certify a live provider, a physical lock screen or drive-failure recovery.
