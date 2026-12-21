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
