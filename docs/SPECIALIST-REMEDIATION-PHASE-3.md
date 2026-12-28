# VP3 Cloud specialist remediation, Phase 3

[Phase 2](SPECIALIST-REMEDIATION-PHASE-2.md) ended at `153cfa8321d6`. This report covers A04, A07, N02 and N08 from revision 2 of the plan. The changes are isolated on `vp3-specialist-remediation`. The [delivery and reminder changes](https://github.com/davemt74-lang/software/commit/85f50a753a1a4e7adcb6861ed1b7af8e0f1ebc2c) and [upgrade check](https://github.com/davemt74-lang/software/commit/a100cc3dd3e4279b244a5dea9f6d350784a3a4b8) are the two code commits.

## What changed for the owner

A requested calendar report can now reach the assigned Chat even if the agent already prepared the work privately. The worker checks the current calendar entry and sends a short summary of the event. The private draft stays private. Repeating the request against the same verified preparation returns the original message ID.

For a recurring reminder, **Done today** identifies the date the owner saw, including its time zone. A saved reminder and a Top of Mind card for that date close together. Another date or another reminder with the same title can remain open. Completing a task closes its linked reminders. Stopping an entire series remains a separate choice.

## Evidence by finding

| Finding | Verified outcome | Remaining boundary |
| --- | --- | --- |
| A04 · Memory | OB1 and Top of Mind each received revisions 1, 3 and then 2 exactly once. A partial scan preserved the omitted fact. An authoritative withdrawal invalidated that fact and retained independent evidence. A corrected promise kept its original action and next step through an eight-day snooze. | The long absence used dated test records. Other specialist-specific sources still require their own withdrawal tests. |
| A07 · Work reuse | A new report request reused a verified preparation with no second model request. A terminal failure or expired result allowed replacement. Changed purpose and revised evidence admitted distinct work. A request received during preparation remained open. | Automatic recovery of an earlier private result covers a single ordinary calendar event. Task reports, private specialist workflows, Office entries and external actions retain their existing permission rules. |
| N02 · Channel records | The owner, agent, Chat, policy, source revision, workflow attempt, decision and original message were linked on the tested report. An owner response or snooze blocked the pending alert. Native bell and reminder attempts retained their source reference after the pending row was consumed. | A saved message, provider acceptance, device receipt, display and user response are separate outcomes. These tests used simulated providers. Gmail scan grouping has its own Phase 4 acceptance tests. |
| N08 · Exact completion | Two equal titles, overdue dates with the same wake time, local midnight, reordering, restart and a nine-day return were tested. A stale click was rejected. Other dates survived. Neither worker replayed the completed date. | The original screenshot has no occurrence ID. It cannot establish whether the historical example was a duplicate or another overdue installment. |

### How the answer survives a retry

The existing role journal stores the reporting obligation separately from expiring inspection evidence. Matching uses the account, agent, conversation, policy, grant, source revisions, tool and normalized purpose. A different purpose can use the same event. Text normalization covers case and whitespace. It does not infer that arbitrary paraphrases have the same meaning.

For an eligible reused calendar result, the worker checks the matching completed action and receipt, the current source, access, quiet time and the delivery policy. It uses the current title and event detail. It saves the decision, message, link, summary proof and workflow event in one transaction. The private receipt remains unchanged. Source revision changes invalidate the old summary for future dispatch. An unverifiable result cannot authorize a post.

The test interrupted each of those five saves independently. Each interruption left the request open, with no orphan decision or partial message. Two PHP workers then competed for the same request on separate connections. Exactly one saved the answer. A separate local replay repeated that race five times with owner presence and five times without it, restoring presence before reading the result. All ten returned the same message ID within their respective run.

Main Feed and phone delivery use their existing queues. For a native Main Feed alert, the worker records the attempt before contacting the provider. A confirmed temporary rejection can retry after revalidation. Restoring a pending row after acceptance or an uncertain response caused zero resends in the fixture. An alert already in transit can still arrive.

### How the reminder closes

The card keeps the original scheduled instant independently of the snooze time. The server rechecks the selected occurrence before the write. The confirmation names the original local date, time and offset. Completion retires the applicable voice claim, bell, follow-up and unsent Main Feed and phone work. It keeps the history and the receipt for any send already in progress. A delayed browser response cannot recreate the retired controls.

A forced failure at the final receipt rolled back both queues and the completion together. A retry then succeeded. After reopening the test database nine days later, the earlier requests returned their saved receipts and the old button could not change a later installment.

## Verification

Both jobs in the [GitHub workflow](https://github.com/davemt74-lang/software/actions/runs/51495933287) passed on `a100cc3dd3e4`. They used [PHP 8.2 for recovery and upgrade checks](https://github.com/davemt74-lang/software/actions/runs/51495933287/job/159142724659) and [PHP 8.3 for the team review and worker checks](https://github.com/davemt74-lang/software/actions/runs/51495933287/job/159142724133). The local regression run covered 27 PHP suites and the JavaScript control test. The focused suites included 49 obligation checks, 14 reminder checks and 11 upgrade checks.

| Measured account under competing work | Chat open | Chat closed |
| --- | ---: | ---: |
| Specialist inspections completed on sweep 1 | 26 | 26 |
| Specialist inspections completed by sweep 11 | 28 | 28 |
| Inspections still pending | 0 | 0 |
| Partial and complete inspection receipts acknowledged by OB1 | 67 | 67 |
| Posts expected from this inspection-only case | 0 | 0 |

The rotation used two isolated accounts, four agent policies and one planner slot. The second account received service. Server-side presence represented open and closed Chat. The rotation verifies source coverage and coordination. The separate calendar race verifies a saved Chat answer. Neither test demonstrates a useful post from every specialist.

The SQLite checks included worker recovery and simulated provider responses. A disposable MariaDB 11.8.9 server passed 96 phone delivery checks and the cancellation run with 100 revocations before submission, 100 acceptances in flight and 100 unknown outcomes. Re-enabling alerts produced zero repeat sends in that test. A separate MariaDB check covered a fresh installation, an existing receipt, duplicate obligation admission, dropping and restoring each new index and preserving the historical receipt.

## Deployment and next work

This branch requires the existing database upgrade when eventually deployed. It adds the nullable `vp3_main_receipts_v2.source_ref` column and three indexes, `main_receipt_source`, `role_objective_v8` and `role_delivery_v8`. The upgrade page detects partial installation. Existing receipts without a recorded origin keep a null value. No live database, host schedule, account or device was changed.

Phase 4 covers OB1 decisions for each accepted finding, escalation of useful private work, requested task summaries, independent questions, priority across all authorized specialists and a named alert per eligible Gmail scan and destination. Before release, verify these paths on the target host, including the scheduled interval and physical device receipt, display and tap-through.
