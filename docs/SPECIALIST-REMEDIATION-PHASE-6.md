# Phase 6 · Owner feedback, Recent tasks and notification delivery

The branch now records which result reached Chat, what each recipient reported and which feedback the owner actually gave. The controlled tests cover the six Phase 6 findings. **Physical device delivery and production performance remain unverified.** This is a branch build. It has not been merged or deployed.

[Application revision 474c85a](https://github.com/davemt74-lang/software/commit/474c85a92073548e4553a2aa7dfff98b244f6839) · [Specialist checks](https://github.com/davemt74-lang/software/actions/runs/51597231603) · [Browser and concurrency checks](https://github.com/davemt74-lang/software/actions/runs/51597231601)

## What changed

| Finding | What the owner can see or do | Controlled result |
| --- | --- | --- |
| A12 · Feedback | Mark a suggestion seen, accept it, record having done it, give feedback or flag an incorrect source. Use Reset choices on the original item to reverse a correction. | A correction held a second role’s alert tied to that source revision after reopening the database. The same text under a different source, a newer revision and another owner stayed independent. Stale edits were rejected. Silence did not count as approval. |
| A13 · Recent tasks | See up to five verified assignments per permitted role. Empty, partial and unavailable histories have different explanations. A failed read can include a short reference for diagnostics. | A damaged row left its siblings readable. A shared outage exposed no old details. After recovery the five expected IDs returned. Denied access exposed no tasks or timestamps. |
| N03 · Channel evidence | Compare Main Feed push, the connected phone, the bell and voice in Top of Mind and DDD. Check the oldest pending alert in the recent phone history and any available display failure. | With one saved Gmail post, the browser succeeded while the phone failed and vice versa. A provider acceptance and a reported display failure remained visible together. Opening a task on the phone left its bell unread until the separate read action. |
| N04 · Names and destinations | A notification uses the selected agent’s current name. Gmail lock-screen text can show the count while sender and subject remain in the authorized item. | Renames before claim and after acceptance preserved the exact item. A late preview used the new name. Removing the phone grant blocked a late tap. A changed item revision could not borrow an earlier receipt. |
| N06 · Voice | A claim, a completed announcement, an interruption, missing output and an expired claim are distinguishable. | Two competing MariaDB claimants produced one grant. Quiet hours, stale tabs, typing, microphone activity and Voice off were exercised. A lost acknowledgement recovered the original claim. Missing completion never became a spoken result. |
| N09 · Scheduled delivery | A temporary source failure leaves the alert available for a later worker pass. Unrelated alerts can go through. | Two failed source reads were followed by one send without a browser wake. A crash before dispatch allowed safe recovery. A crash after possible dispatch stayed uncertain. Re-enabling delivery produced no replay in the cancellation tests. |

Corrections use links to an identified source and revision. Flagging an item holds dependent suggestions and future alerts. It does not rewrite the original source, delete historical Chat posts or recall a notification that has already left the server. The last verified history time is kept in memory for the current page and access scope. Details from an unavailable read are never restored from that timestamp.

## Team and return to Chat

| Check | Chat open | Chat closed |
| --- | ---: | ---: |
| Controlled review cases across 28 specialists and OB1 | 116 | 116 |
| Directional comparisons | 812 | 812 |
| Prepared results saved through the Chat writer and verified against a workflow receipt | 29/29 | 29/29 |
| Retry returned the original message | 29/29 | 29/29 |
| Duplicate Chat posts on retry | 0 | 0 |
| Production deadline decisions in the immediate worker replay | 10/10 | 10/10 |
| Slowest source change to save in that immediate replay | 352 ms | 431 ms |
| Quiet team inspection | 28/28 | 28/28 |
| Reports acknowledged by OB1 | 67/67 | 67/67 |

The 29-role test starts with saved assessment receipts. The assessments alone create no Chat posts. The test supplies controlled proposals and uses the application’s queue, worker claim, report writer and result storage. The closed run removes Chat presence, saves the messages and restores presence before reading the results. Replaying all 58 writes preserved the message IDs. A damaged receipt withdrew verification for its role while the other 28 stayed verified. Looking up those messages under a different owner or agent returned no channel evidence.

Those two runs intentionally have no enrolled push destination. The expected channel evidence was a saved Chat post, no linked bell, no configured browser or phone, and no verified voice claim. The separate channel tests below exercise enrolled test destinations. The team runs do not prove 58 notifications, native actions for every external integration or physical display.

## Independent checks

- **Gmail and phone.** Two mixed scans each covered three emails in two cards. Each scan had one alert identity with one encrypted request per independently enrolled endpoint. Repeating the scan and sweep did not duplicate the request. The test transport accepted the requests without contacting a provider. A shared subscription was rejected. Separate endpoints on the same physical device remain an open duplicate-risk check.
- **Reminder.** The same task moved through queued, accepted, device-reported display and opened. Marking the bell read left the phone state unchanged. Changing the dispatch revision, disabling notifications, switching agent or replacing the grant removed stale delivery evidence. The expanded reminder suite ran locally with 32 checks.
- **Browser.** The Recent tasks and specialist work-cycle browser suite passed 88 checks. The live-context browser suite passed 16 groups, including interruptions and account changes. MariaDB voice concurrency passed 15 checks. Playback used controlled browser inputs. No audible output on a physical device was verified.
- **Contention.** During a 125-second simulated voice stall, a saved specialist question appeared in 790 ms and retained its ID on reload. A submission produced one saved response. In 20 desktop and mobile-width starts the maximum time to a Chat action was 706 ms and the maximum page load was 566 ms. The immediate worker timings exclude waiting for a host schedule.
- **Recovery.** The phone cancellation replay covered 100 revocations before dispatch, 100 accepted in flight and 100 unknown outcomes, with zero resends after re-enabling. Pre-send source retries wait 30 seconds, then 120 seconds, then at most 300 seconds per pass, bounded by the event lifetime. They do not count as provider attempts. Missing proof of a possible send never authorizes a second send.

The phone diagnostics query is bounded to the latest 120 matching attempts, with up to 12 recent attempts shown. A partial-history indicator qualifies the oldest pending age. An observed display is a client report. It does not establish that the owner read the alert. Voice start is bounded to 30 seconds after the claim attempt. A claim without completion ages out after 120 seconds.

## Reproduction and release boundary

Local verification used 103 successful PHP invocations across 91 test files and four JavaScript suites. All seven GitHub jobs passed on the linked application revision. The follow-up contains this report and the additional local reminder assertions only. The following commands cover the principal Phase 6 paths. The linked workflows also set up the disposable MariaDB and browser environments.

```bash
php -d allow_url_fopen=0 tests/specialist-owner-v8.php
php -d allow_url_fopen=0 tests/agent-specialist-work-cycle-v1.php
php -d allow_url_fopen=0 tests/specialist-decisions-v8.php --open --channels
php -d allow_url_fopen=0 tests/specialist-decisions-v8.php --closed --channels
php -d allow_url_fopen=0 tests/agent-initiative-voice-v1.php
php -d allow_url_fopen=0 tests/phone-notification-audit-v1.php
php -d allow_url_fopen=0 tests/task-reminder-push-v2.php
php -d allow_url_fopen=0 tests/phone-push-delivery-v1.php
php -d allow_url_fopen=0 tests/phone-push-cancellation-v8.php
node tests/main-feed-push-v1.mjs
node tests/phone-push-service-worker-v1.mjs
node tests/specialist-occurrences-v8.cjs
node tests/specialist-diagnostics-v8.cjs
```

**A future deployment requires the database upgrade.** The normal installer adds `vp3_owner_evidence_v8` and its lookup index for scoped decision and source revision links. The readiness check includes this table. Running the installer twice on a populated SQLite fixture preserved its decisions and revision links. Existing decisions without a verifiable link cannot propagate a correction retroactively. No production database or schedule was changed.

Before release, verify a live enrolled phone and browser with Chat focused, hidden, closed and reopened. Confirm the physical title, count, single visible alert, tap target, permission withdrawal and the owner’s reply. Capture a live Recent tasks fault reference if the original hosting problem recurs. Phase 7 calls for separate quiet and delivery-enabled trials on the same frozen revision. The 24-hour trial remains on hold.
