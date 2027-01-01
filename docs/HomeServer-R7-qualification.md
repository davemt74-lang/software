# VP3 Cloud R7 compatibility tests

Phase 6 checks what happens when Cloud, the HomeServer software and a phone
update at different times. Each database gets eight combinations, followed
by a ninth run of the original combination after rollback.

| Component | Released baseline (0) | Candidate (1) |
| --- | --- | --- |
| Cloud | 0a95cb0c63d1, including #1364 and Fitness R29 (#1365) | The exact Cloud checkout at HEAD |
| HomeServer | e8f6d3d2bb95, the first parent of #399 | 22beb998882b, the complete R7 merge |
| Phone | Scripts and assets from released Cloud | Scripts and assets from candidate Cloud |

The comparison pins the release separately so later changes to main cannot
move the baseline during the run. The phone version is
chosen independently of the serving Cloud and identified by a digest of
the phone bundle. The R7 native snapshot includes the work from #398.

## Expected behavior

| Cloud | HomeServer | Expected behavior with either phone |
| --- | --- | --- |
| Released | Previous | An explicit model is unavailable. Ordinary Chat still works. |
| Released | R7 | The selected local model handles the request. The synthetic provider records the actual choice. |
| Candidate | Previous | An old model choice expires without running on a different model. |
| Candidate | R7 | The chosen model handles the request and Cloud verifies the execution receipt. |

The same disposable profile travels across version changes. The tests check
its saved device, session, user and memory, display status with and without
inventory, replay receipts and check for side effects. Both phone workers
must deliver an ordinary notification once and respect withdrawn previews.
The new phone refuses an unavailable diagnostic route on released Cloud.
The previous phone has no diagnostic action. Only candidate Cloud has the
isolated draft editor. The test never copies that feature into released Cloud.

## Running the checks

Use disposable loopback databases, synthetic records and a separate output
directory. The test creates and drops a randomly named database on each
engine. The schema checks also create temporary users and need grant access.
Use only a test account on an isolated instance. Keep credentials out of logs.

The compatibility job in `.github/workflows/homeserver-r7-status-phone.yml`
installs the dependencies, fetches both snapshots, runs the checks and keeps
the redacted results for 14 days. To repeat it locally, use clean Git
checkouts with the revisions above, Python 3.12 with the HomeServer test
dependencies, PHP with PDO MySQL, SQLite and mbstring, Node 24, Playwright
and Chromium. The Cloud checkout must contain the released commit. The
HomeServer checkout needs at least two generations of history.

1. Run `python -B tests/homeserver-qualification-r7.py` to check evidence rejection.
2. Set `VP3_CONNECTION_MYSQL_DSN` to a loopback DSN such as
   `mysql:host=127.0.0.1;port=3306;dbname=connection;charset=utf8mb4` and
   set `VP3_CONNECTION_MYSQL_USER` and `VP3_CONNECTION_MYSQL_PASSWORD` for
   the test database. Run `php tests/homeserver-model-rollback-r7.php`
   and `python -B tests/homeserver-matrix-r7.py ../otro --engine mysql > ../evidence/mysql.json`.
   Repeat on the other port with `--engine mariadb` and `mariadb.json`.
   Each run checks the identity reported by the server.
3. For the quiet test run
   `node tests/homeserver-performance-r7.mjs 0a95cb0c63d105748078a2909fda17eea7e49fb7 baseline > ../evidence/baseline.jsonl`.
   Repeat with `combined` and `combined.jsonl` during the database tests.
   The label describes the scenario. Verify concurrent activity separately.
   Each workload covers both builds, two viewport sizes, cold and warm cache
   and three repeats. The targets are under three seconds to send and under
   five seconds to load the page. These are browser and local PHP measurements.
4. Run the evidence checker from the Cloud root.

```sh
python -B tools/homeserver-qualification-r7.py ../otro \
  --mysql ../evidence/mysql.json --mariadb ../evidence/mariadb.json \
  --baseline ../evidence/baseline.jsonl --combined ../evidence/combined.jsonl \
  > ../evidence/qualification.json
```

## Downgrade checks and limits

Both services run ordinary traffic before the test installs any downgrade
guard. The two Cloud versions must reject each other's cached model proofs.
Before reverting both services, the test installs the existing queue guard
on its disposable copy and verifies repeat installation. It checks pending
requests from both writers, then resubmits the older selections. Chat and
temporary inference must refuse them without provider calls. The test checks
that temporary content is cleared and that repeated receipts cannot rerun work.

Keep the current Cloud if the guard is absent, if privileges are insufficient
or if receipts are unresolved. A real downgrade requires a verified backup,
a pause in new work, reconciliation of in-flight requests and a separate
decision. The existing `tools/homeserver-model-rollback-r7.php` installer and
check commands are administrative operations. No login, startup or test
installs the guard on a live database. Refresh model choices after changing
versions. Leave saved pairing and device credentials intact.

The PHP relay and native application run against local fixtures. Model
responses, phone transport and browser events are simulated. The report
cannot authorize a release, migration or hardware recovery. Run the separate
HomeServer recovery and qualification suites on disposable profiles and
verify installed Windows, physical phones, power loss and restored backups
independently. These checks never send a real notification or use a paid model.
