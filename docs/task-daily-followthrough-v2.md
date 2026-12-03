# Tasks & Lists daily controls

This adds daily views, delivery history, optional bounded follow-ups, and reviewed bulk operations to the existing specialist sidebar popup. Canonical tasks, memberships, schedules and occurrence response semantics remain in their existing stores. The earlier manual creation, text/voice, archive, priority 1–10, recurring schedule, quick Chat replies and Remind in 1–30 controls continue to work.

| Software section | Release target | Acceptance evidence |
|---|---|---|
| Daily views | 10/10 | Local-midnight/date-only/timestamp/DST validation, urgent undated discovery, archive/closed exclusion, desktop/mobile tabs |
| Delivery history and safe retry | 10/10 | Actual Chat/notification rows; opaque owner/Agent source; unchanged schedules under test; bounded retry; actual encrypted outbox acceptance/display/open receipts retained through pruning; legacy pagination |
| Optional follow-ups | 10/10 | Explicit opt-in, validated delay/max, overnight/DST quiet hours, fair bounded worker, no catch-up bursts, acknowledgement/completion/source revocation fences, new snooze wake cycle |
| Bulk controls | 10/10 | Owner-locked atomic transactions, frozen source/destination revisions, rollback after late SQL failure, same-request replay after lost acknowledgement, native MySQL concurrent workers, membership preservation and mobile review |

These are software acceptance targets. Final release scores require the current PR head's hosted checks, including native MySQL, to pass. A physical microphone, actual installed cron and real mobile operating-system notification presentation remain deployment acceptance.

## Authority and persistence

Every endpoint action retains authentication, CSRF, account binding, current owner/Agent/conversation authorization and participant exclusion. Bulk writes validate all selected records before changing any, then join one owner-locked transaction with the existing single-item mutation kernel. A durable parent receipt and its child receipts commit together. An uncertain browser response retains its selection and request key for a verified retry.

Four additive owner-scoped tables store follow-up rules, delivery events, bounded per-occurrence wake state and actual CLI health. No delivery is invented by reading history. Earlier canonical occurrences paginate after new receipts. A test creates explicit test records in the existing destinations without creating or advancing a canonical reminder occurrence.

Push is optional and uses the existing encrypted phone outbox and worker. A current owner Agent enrollment with matching selected Agent, receiving opt-in, credential binding, account fingerprint and grant is required. The source is rechecked at dispatch and opening. Pairing or a display role alone grants no access. Push payloads contain only the existing opaque event/display capability. Provider acceptance, reported display and opening are separate durable facts. Terminal housekeeping preserves those facts without retaining endpoints or credentials. Accepted, observed, pending or uncertain outcomes cannot be blindly resent.

Follow-ups default off and run in the existing reminder worker. The rule permits 15–10080 minutes, 1–5 attempts, and local quiet hours including overnight/DST transitions. Only the latest pending occurrence is eligible; each tick sends at most one follow-up per occurrence and schedules its next attempt from now. Quiet items defer their indexed due time so they cannot monopolize the bounded queue. Acknowledgement, Done, Dismiss, source revocation, pause or archive fences later dispatch. Snooze gets a new wake cycle while the repeat schedule remains canonical.

## Deployment

See [TASK-DAILY-DEPLOY.txt](TASK-DAILY-DEPLOY.txt). Run upgrade.php once. Keep existing `cron/agent-reminders-v1.php` and, where configured, `phone-push-worker-v1.php`. There is no new worker. Only the actual CLI entry records reminder heartbeat health; UI polling does not imply a running background worker.
