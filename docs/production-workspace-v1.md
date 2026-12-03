# Productions, stories and capture assignments v1

Manual foundation for a future Production Specialist. A production owns optional
stories and capture tasks. Existing saved video editor projects are linked, not
copied. Every assignment pins its own project, phone credential, Editor grant,
private Chat and assignment version. Explicit Send assignment can establish a legacy
phone’s private Chat; list/detail/notification reads never create one. Story routing overrides the production
project; a story without a project inherits the production default.

## Acceptance sections

A section qualifies as 10/10 only after its native/HTTP/actual-browser evidence
and all applicable final-head hosted gates pass. Physical-device acceptance is
separate. Release evidence is completed after guarded merge and packaging.

| Section | Software-verifiable completion criteria |
| --- | --- |
| Production/story records | Owner-only create/edit, optional stories, linked owned saved projects, text limits, no cross-production story moves, explicit upgrade, no automatic AI work. |
| Manual assignments | Draft instructions/media/deadline, explicit phone choice, current Editor and canonical private Chat, accept/decline/question and owner reply, immutable assignment version and pinned destination. |
| Progress and history | Submitted is distinct from approved; canonical native take decisions drive task/story/production progress. Retakes advance the same task. Cancelled work is excluded from required count, empty work is 0%; durable activity remains. |
| Media and recovery | Existing native chunks and real private files; IndexedDB bytes plus opaque task/version only; explicit submission/restore; at most one asset/receipt/event on retry. Wrong media, stale assignment, cancellation and permission changes cannot finalize. |
| Authority and races | Real owner session/CSRF/page binding, participant denial, account-first transactions, expected revisions and operation signatures, paired-cookie scope, exact phone/credential/Editor/thread checks. Native MySQL concurrent writers preserve one result. |
| Notifications and Chat | Existing opaque PWA queue validates exact task/revision on enqueue/dispatch/open; no instructions or media URLs in envelope. Holder responses reach existing private Chat with high-priority Top of Mind announcements claimed once; media reuses its existing Video receipt. |
| Existing screens | Canonical sidebar/header and one workspace scroll, narrow phone controls in Editor/Requests, safe literal text, polling preserves typed owner/holder drafts. Pagination and exact notification resolution do not confer catalog/library access. |
| Lifecycle and release | Task cancellation/archive fences delayed chunks, keeps accepted media and history; restore cannot revive grants. Retained Phone/media/editor/review gates, current-head hosted MySQL/browser checks, guarded merge and canonical full deployment archive. |

## Native model and limits

- Productions (200/account), stories (50/production), tasks (100/production).
- Productions use active/archived. Archive cancels unfinished tasks and retains
  completed approvals. Restore permits new work without reviving cancelled tasks.
- Draft → Assigned → Accepted → Submitted. Approved latest take projects as
  Completed; native retake/expiry/unavailable states remain distinct. Questions
  retain the task phase and are recorded in activity/private Chat.
- Draft or declined tasks can be edited/reassigned; sent instructions are not
  silently changed. Cancel and create a new task to revise active instructions.
- Owner project choices show the latest 100 owned editor projects, production and
  phone assignment lists paginate, production details contain at most 100 tasks,
  and the visible activity section states its latest-50 bound. Full event records
  are retained in storage. Existing take history limits remain unchanged.
- Assignment uploads use the existing 25 MiB photo/32 MiB video limits, draft vault
  of five unfinished files/128 MiB/seven days, and 20 attempts per task. Discarded
  upload identities are tombstones. Submission routing never edits a timeline.
- Deadlines are UTC epoch values and render in the browser's local timezone;
  overdue means unfinished required work past its deadline. No reminder cron or
  inferred deadline is introduced.

## Verification commands

```
php tests/production-workspace-v1.php
VP3_TEST_MYSQL_DSN=... php tests/production-workspace-v1.php --mysql
node tests/production-workspace-browser-v1.mjs
```

The actual Chrome test uses the shipped owner page/controllers and real PHP
HTTP/native database endpoints with independent owner and holder cookies. It
exercises real IndexedDB/Blob reopen and actual multipart publication. Keep the
existing Phone review/draft/browser, project routing, media/editor, native Chat,
notification and specialist regressions. No live carrier calls, live deployment,
production notifications, email scans or external messages are part of testing.

Deployment instructions: [PRODUCTIONS-DEPLOY.txt](PRODUCTIONS-DEPLOY.txt).

## Local release evidence

46 native SQLite checks and 49 SQL compatibility checks (including three
independent-process races) pass. The SQL compatibility executor uses isolated
MariaDB 10.11; final hosted MySQL 8 remains required. The actual Chrome journey
passes 23 checks using the real production page, paired phone controllers,
HTTP endpoints, IndexedDB reopen, multipart files and native take approval.
Desktop and 390px owner / 320px companion screenshots are inspected.
The retained 18-command media/editor gate, 38 draft browser checks, 30 review
browser checks, native review/Chat and notification/navigation regressions pass.
Syntax, workflow YAML and diff checks pass. Final-head hosted qualification and
canonical merged-source deployment packaging remain mandatory release steps.
