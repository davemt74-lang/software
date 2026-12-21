# Phase 7 specialist handoffs

The autonomous test on `29c85b846c41` has its own frozen source and data. Keep that run intact. The repairs are a separate descendant of the same specialist build, including Groups A through G and the Phase 6 owner controls.

## What OB1 can confirm

Each accepted inspection gets its own receipt. The dashboard shows the newest sample. OB1 receives an ordered list of pending observations for each currently authorized specialist. A pending observation contains a timestamp, coverage status, item count and a flag indicating a newer sample. Source content, database identifiers, lease tokens and evidence hashes stay out of this history. Earlier results provide context only. A review of an inspection never counts as acceptance of a native finding, permission for an action, a delivery, or a complete read of a partial source.

The queue uses the existing owner, agent, private conversation, policy and role generation. It selects up to 12 observations per role per assessment. This accommodates ten 30-second retries in an ordinary five-minute review plus arrivals around the boundary. A busy specialist cannot take another role’s space. Overflow stays pending subject to the existing 24-hour expiry and live authorization. A 30-second waiting period lets the normal worker combine arrivals. Failed or superseded assessments cannot consume receipts. One verified transaction acknowledges only observations supplied to that assessment. Later arrivals wait for another review.

App Suggestions also uses the planning engine. Verify its own workflow receipt, action and specialist identity separately. Only a real OB1 assessment can advance the OB1 clock. A status request changes neither clock.

Replaying an old lease can retrieve the old receipt. It can only retire an earlier journal entry. The test worker checks the summary sent for each role against its oldest authorized observations before inference. It compares their identifiers with the acknowledgment records after inference. The identifiers stay in the local test recorder.

## What counts as a complete inspection

A single complete native read still qualifies immediately. An offset-based reader must distinguish another page from a missing record or inaccessible catalog. For a multi-page source, two matching, contiguous traversals with complete page evidence earn a check-in. Changing a page, losing access, missing a page or leaving the sequence idle beyond the permitted review gap breaks the proof. This compares observations across time and does not guarantee an atomic database snapshot. The existing item count describes the current inspection. The report reader still revalidates native evidence before use.

The private diagnostics identify missing inputs, a limited or unconfigured catalog, an initial watch still awaiting evidence, and pagination progress. A partial observation can reach OB1 while the full inspection remains outstanding.

## Verification

The original trial stopped recording after 72 worker turns, 35 minutes and 30 seconds into the day. Its opening result of 23 original acknowledgments remains part of the failure record. Keep that recording separate from any replay.

Run `php tests/agent-source-recovery-v7.php` for a second disposable account scenario. A native Profile conversation and an authorized Marketing catalog can each establish coverage. Changing the offer requires a fresh review. One verified watch still provides only partial GitHub repository coverage. Brainstorm can use available briefs while reporting missing inputs. The test checks that the scheduler and OB1 retain these distinctions, including when the analytics fixture temporarily removes admin access.

Run `php tests/agent-handoff-v7.php` against its disposable SQLite fixture. The two-connection test in `tests/agent-specialist-work-cycle-mysql-v1.php` uses the existing disposable MySQL test configuration. Run the Phase 7 preflight on a clean isolated checkout with a fresh output directory. The full trial requires a new directory and 86,400 uninterrupted seconds on a single revision. A short replay cannot count toward that duration.

## Recovering sources on the primary account

The timed worker starts with a saved Profile reply whose matching event has yet to arrive, an empty Marketing catalog and an unobserved watch. The worker checks its standing watch when the lease is due. The Profile event and Marketing catalog arrive during hours 2–6, leaving the opening two hours free of new owner activity. The import preserves the account role, Chat binding and schema. Only the scheduler can advance review clocks. The fixture uses a temporary SQLite database and supplies no live provider credentials.

The recorder distinguishes four positive results on the same account.

| Observation | Evidence required | Remaining limit |
| --- | --- | --- |
| Profile | A fresh nonempty read after the matching authority event arrives | A later change requires a fresh read. |
| Marketing | A fresh nonempty read of the new catalog and eligible offer | No sale or delivery is inferred. |
| GitHub | A current native watch and a separate reread of the precise repository, pull number and head | The repository catalog remains limited. |
| Brainstorm | A complete rotation through the available, permitted brief set | Missing source inputs remain visible. |

Each result retains its inspection receipt and separate OB1 acknowledgment. The broad source requirement remains in force for all 28 roles. A scoped success cannot remove a role from `missing_complete_read`.

A Brainstorm cursor rotates independently for each contributor. Only the counts, time, position hashes and a digest of the ordered source revisions and authority are retained. A changed revision, missing position, change of authority or expired scan restarts coverage. A broad GitHub read remains bounded to a sample of 100 cached records and at most eight findings. An exact lookup checks up to ten ordered batches of 100 and requires the current grant, cache key, repository and observed head. A missing match is still unverified.

Run `php tests/agent-trial-inputs-v7.php` for the same source imports on an independent fixture. It also seeds an overdue Connected Sites report and executes the actual scheduled read against a simulated point-of-sale transport. In the full trial the normal five-minute deadline applies. Verification requires a matching action, receipt and refreshed report for the same owner, site, location and grant. A successful workflow with an unavailable report fails this check.

The immutable copy records both the commit and Git tree, plus a checksum per included file. Run the following from a clean isolated checkout with the PHP and browser test dependencies installed. Supply a distinct unused evidence directory outside the checkout for each start.

```sh
python3 tests/autonomous-trial-v7.py preflight ../phase7-preflight
python3 tests/autonomous-trial-v7.py run ../phase7-day
python3 tests/autonomous-trial-v7.py verify ../phase7-day
```

Run the day on a host that stays awake for the full interval. A separate shell can read progress with `python3 tests/autonomous-trial-v7.py status ../phase7-day`. A stale heartbeat, missing closure or interrupted worker invalidates the attempt. Retain its evidence directory and start any subsequent attempt in a new one.
