# HomeServer Revision 7 qualification

Use disposable profiles and fresh database instances. Only a source rehearsal is possible with these commands. The generated JSON never authorizes deployment, sales, historical migration or a hardware claim. Draft #398 is excluded. An installed Windows build, actual firmware, the off-site protection path and producer-approved readers need their own evidence.

## Source comparison

Use clean sibling checkouts of Cloud and HomeServer with the two frozen Phase 4 commits available locally. Run in the Cloud root with PHP, Chromium, Playwright, Node, Git and the native Python dependencies installed. Use a separate empty folder outside both checkouts for results. Set VP3_CONNECTION_MYSQL_DSN to a disposable MySQL-compatible listener on 127.0.0.1 and supply its temporary VP3_CONNECTION_MYSQL_USER and VP3_CONNECTION_MYSQL_PASSWORD. The test creates and removes a random database. Use no customer records or live credentials.

1. Run `python -B tests/homeserver-matrix-r7.py ../otro > ../evidence/mariadb.json` against the MariaDB fixture. Run it again with the MySQL fixture and write `../evidence/mysql.json`. The output pins the effective phone assets. Equal hashes mean the same bundle was replayed in both slots.
2. Run `node tests/homeserver-performance-r7.mjs > ../evidence/baseline.jsonl` on the quiet fixture. Repeat with the monitored concurrent workload active using `node tests/homeserver-performance-r7.mjs 7c09c42d960037cae63c82f5861d859a5a2af789 combined > ../evidence/combined.jsonl`. Record the actual load and timing window independently. The scenario argument labels the run. It cannot generate or prove external load. The test uses the real Send button and a local receiver. The page timing includes the browser load event and the last history action in a reduced Chat page. PHP wall time includes process startup. Real hosting performance, locks, backlog and hardware temperature remain unqualified.
3. Run `python -B tools/homeserver-qualification-r7.py ../otro --mariadb ../evidence/mariadb.json --mysql ../evidence/mysql.json --baseline ../evidence/baseline.jsonl --combined ../evidence/combined.jsonl > ../evidence/manifest.json`. Require a zero exit, then independently reconcile the record with the exact CI jobs, installed binaries and signed test evidence. Input hashes allow later comparison. They do not authenticate the evidence producer.
4. In the HomeServer checkout run `python scripts/check_r7_recovery.py` and `python scripts/check_r7_qualification.py`. Set VP3_CLOUD_SOURCE to the exact Cloud checkout for the separate PHP workspace test. Preserve each outcome, including skipped or failed checks. The independent observer accepts only redacted records. Retain its expected digest outside the machine under test.

## Rollback limits

A simultaneous return of Cloud and HomeServer to Phase 4 with an outstanding explicit model choice can run the wrong model. Keep at least one candidate service in place. Prefer keeping Cloud current because it can withhold the unsupported selection when HomeServer is older. Hold affected requests, reconcile their receipts and refresh the model inventory before resuming. An older Cloud lacks the new executor receipt. Never use an old default model as evidence of a private selection. A full reversal with retained choices stays blocked.

Do not change pairing. Keep existing sessions closed on a replacement PC. Verify a complete protected backup and a tested rollback on disposable copies before making a separate migration decision.
