# Tasks & Lists manual controls

Manual controls live inside the existing Tasks & Lists specialist sidebar popup. The header **+** opens an editor with New task/New list choices. The workspace contains Tasks, Lists and Reminders, Active/Completed/Archived/All filters, search and Load more. No second modal, Chat canvas or alternate task store is introduced.

## Behavior

- Create and edit canonical tasks/lists, add items to a selected list, dictate titles or notes, and preserve entries after a failed save. Duplicate submissions reuse one idempotency receipt.
- Priority is an integer from 1–10; 10 is urgent. New list items start with the list priority. Inventory orders by priority with a compound pagination cursor. Urgent tasks remain discoverable without a due date.
- Tasks keep their existing lifecycle and list memberships. Archiving a task pauses its linked reminder; restoring retains its previous status and leaves the reminder paused. Archiving a list archives its container and pauses its list-level reminder; referenced tasks retain their independent state.
- Due date and reminder time are separate. A task or list can have one linked canonical reminder, edited in place. The sidebar supports an explicit date/time/timezone and once, daily, weekdays or weekly repeats. **Remind in [1–30] days** schedules one reminder at the current local wall-clock time that many calendar days later. It also appears on supported saved task/list Chat posts.
- Completing a task pauses its linked reminder. **Done today** completes only the current reminder occurrence. Snooze preserves the repeat schedule. Resume repeating reminders chooses the next future occurrence rather than replaying missed intervals. One-time reminders use a new date or Remind in.
- Saved reminder posts offer Done/Done today, Snooze 10 min, Dismiss, Stop repeating where applicable, and voice reply. Missing-list proposals offer Create list/Cancel. Quick responses bind to the server-saved source post, log one user reply and one verified result, and reject consumed or changed occurrences/proposals.
- Existing specialist questions retain Reply and gain a microphone. Questions with standard yes/no wording also offer Yes, No thanks and Later through the existing context-bound Chat reply service.
- Form dictation writes into the selected field; it does not submit Chat. Voice replies target their selected post. Capture uses the existing voice lease, does not require enabling spoken Agent output, and stops on close, navigation, permission failure or account/participant changes.

## Storage and authority

Existing Brain tasks, named lists and reminder schedules remain canonical. Upgrade adds three owner/Agent-scoped tables: `agent_task_controls_v1` (priority, archive and revision state), `agent_task_reminder_links_v1` (one reference per target), and `agent_task_control_requests_v1` (idempotent receipts). All structured writes lock the owner, recheck current permissions, validate the current canonical record revision and commit changes together. Linked reminders inherit the originating Agent and source data policy; delivery pauses when the source is archived, closed or no longer available. Existing unrelated account-wide reminders retain their scope.

Manual saves and deterministic quick responses do not require model interpretation. Freeform Chat/voice replies continue through the existing Agent runtime.

## Software acceptance targets

| Section | Target | Evidence |
|---|---|---|
| Manual creation and editing | 10/10 | Canonical SQLite/HTTP persistence, duplicate handling, failed-save recovery, desktop/mobile sidebar browser tests |
| Archives and restoration | 10/10 | Status/membership preservation, linked reminder pause, active/archive views and restore browser tests |
| Manual and recurring reminders | 10/10 | Local calendar days, DST, 1–30 bounds, in-place schedules, occurrence vs task completion, source revocation |
| Priority and specialist integration | 10/10 | Integer validation, priority pagination, undated urgent discovery, archive exclusion |
| Quick Chat responses | 10/10 | Exact saved source binding, durable user/result messages, idempotency, consumed/stale response rejection, browser action tests |
| Voice and sidebar lifecycle | 10/10 | Text preview, permission denial, close/navigation fencing, shared capture lease, mobile layout |
| Authorization and deployment | 10/10 | Auth/CSRF/account/Agent/participant isolation, canonical MySQL concurrent-save acceptance, additive upgrade and full-package validation |

The release gate requires the task-control acceptance tests in the shared Recovery Baseline and HomeServer Runtime Journey workflows, including native MySQL concurrency, and all required repository checks on the PR's current commit. Browser speech recognition is controlled in automated tests. A physical microphone, production server cron and device notification presentation require deployment acceptance; they are not included in software scores.

## Deployment

Upload the full Cloud deployment package and run **upgrade.php once**, then refresh. Continue running the existing `cron/agent-reminders-v1.php` cron entry for due delivery while the browser is closed. No second reminder worker is needed. Delivery uses the existing Chat and in-app notification ledger; a saved notification is not a device-push delivery receipt.
