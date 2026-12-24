# VP3 Cloud specialist remediation, Phase 2

The [Phase 1 baseline](SPECIALIST-REMEDIATION-PHASE-1.md) is `7a155c3b8e18`. Phase 2 covers A02, A15 and N07 on `vp3-specialist-remediation`. It changes Cloud code and tests. It adds no database migration, scheduled job or deployment step.

## What users can expect

A busy OB1 planner can coexist with specialist checks. DDD distinguishes a check that is still due from one that has returned usable evidence. The application can also release the PHP session while Chat chooses how to handle a request. Turning notifications off cancels outstanding phone alerts. A sender that has only claimed the alert rechecks the subscription before submission.

A review is an inspection of a source. It can find nothing new, return only part of a long list, or produce something useful for a decision. Only a saved message in the intended conversation counts as a post. This phase makes no promise of one new message every minute.

## A02 — Specialist review scheduling

The worker can select overdue checks for each owner and agent even when the OB1 planning limit is reached. A single planning slot still allows the worker to select up to four owner and agent pairs for review. When that selection is confined to one account, a further eligible account can be included. The scheduler rotates among targets, reserving up to six roles at a time. It checks current access again, omits roles already attempted in the same sweep and leaves incomplete reviews available for later work. A worker that encounters the busy planner lock can inspect sources without starting another plan or sending a message.

DDD exposes the due time for an attempt, the wait since eligibility and the interval between attempts. A completed assignment and a completed inspection have separate evidence. This matters for a role with a queued job and additional source pages still waiting.

[Specialist and OB1 checks](https://github.com/davemt74-lang/software/actions/runs/51483253166) used disposable databases, four competing agent policies across two accounts and a one-slot planner. Each run exercised the real source readers for the measured account. One run refreshed the owner's presence and the other removed it. The open and closed states were simulated on the server. Both ran without browser assistance.

| Observation for the measured account | Chat present | Chat absent |
| --- | ---: | ---: |
| Recorded assignment admissions | 3 | 3 |
| Reviews due after three verified reads | 25 | 25 |
| Roles with completed inspections after the first sweep | 26 | 26 |
| Roles with completed inspections after sweep 11 | 28 | 28 |
| Reviews still due at the end | 0 | 0 |
| Distinct inspection records acknowledged by one OB1 run | 67 | 67 |

The fixture waited 30 seconds between review turns. Brainstorm and Commerce needed additional pages. The test compared every partial and complete observation in order with what the planner received and confirmed that each record was acknowledged by the same run. The model substitute returned an empty jobs list and Chat delivery was disabled for this test. A separate test kept OB1 busy and introduced an invalid Research record. All 23 eligible roles received a turn and no duplicate planner started. Four produced verified source evidence and 19 queued a handoff.

## A15 — Chat and session delays

Chat releases its session during capability routing, reopens it and checks the current identity and session binding before using the result. A stale routing result is rejected. A temporary heartbeat conflict or service delay can trigger up to three retries with increasing delays. A changed owner or page stops that tab's heartbeat. Process diagnostics time the routing, session recheck and voice provider separately.

[Chromium and notification checks](https://github.com/davemt74-lang/software/actions/runs/51487106095) ran on `28d911dfac97`. The test paused one voice verification for 125 seconds. Additional browser voice checks used the normal test response. The temporary site used local PHP workers, real sessions, SQLite tables and offline substitutes for inference, external voice verification and job execution. It translated the MySQL time, index and archive queries for SQLite, used the saved owner and agent policy and kept a separate Initiative worker busy.

The full Chat state read and the authorized voice candidate check both succeeded. The presentation API returned no unexpected 4xx or 5xx responses during the browser replay. An independent negative test rejected a changed session during routing. The test matched the Send request by endpoint, action, conversation and message. It verified exactly one saved user message and one saved reply in both the database and the reloaded conversation.

| Chromium viewport | Cold starts | Median Send ready | Slowest Send ready | Median full load | Slowest full load |
| --- | ---: | ---: | ---: | ---: | ---: |
| Desktop, 1280 px | 10 | 552.5 ms | 656 ms | 434 ms | 492 ms |
| Mobile, 390 px | 10 | 502.5 ms | 622 ms | 393 ms | 503 ms |

Send readiness includes restored conversation history, a visible saved reply, typing in the composer and the browser confirming that Send can be clicked. Full load uses the browser load event. The limits were 2 seconds for Send and 5 seconds for full load. These are test runner measurements.

Three DDD keyboard openings, each with a fresh diagnostics response, a visible OB1 tile and a working Close button, took 332, 306 and 322 ms. Returning to the same Chat tab after viewing Upgrade and reopening DDD took 544 ms without reloading. The Upgrade button was actionable in 972, 127 and 189 ms. Upgrade was never submitted.

The first browser runs exposed test issues. The delay initially applied to every voice check on a single browser worker. The earlier state tables lacked the required columns and the temporary policy lacked the selected agent. The corrected test holds one designated verification, reads a persisted owner policy and fails on unexpected presentation API errors. No production authorization check was relaxed.

## N07 — Cancelling phone notifications

Cancellation reads current outbox rows in a consistent order after the relevant account, device or configuration lock. Each update checks that the event is still active. A sender already waiting for the provider can finish recording the outcome under its original lease. It cannot reactivate a cancelled alert. Retries for a database conflict repeat only the local bookkeeping and recheck the sending lease.

| Ordering | SQLite | MariaDB | Required final state |
| --- | ---: | ---: | --- |
| Opt out after claim, before dispatch | 100 | 100 | Cancelled with zero transport calls |
| Opt out during submission, provider accepts | 100 | 100 | Cancelled with acceptance preserved |
| Opt out during submission, reply lost | 100 | 100 | Cancelled with outcome uncertain |
| Resends after turning notifications back on | 0 | 0 | No old event sent again |

On both SQLite and MariaDB 11.8.10, a second database connection changed the subscription at a known point. The MariaDB fixture also injects error 1020 twice during cancellation and twice during result recording. A provider may already have accepted an in-flight notification when the owner opts out. A provider acknowledgment alone cannot confirm display on a phone.

A separate routing check rejects captions that rely on an unverified workflow goal. A verified open receipt produces the appropriate specialist label without including private preparation text.

## Admin interval checks

Four competing PHP processes used the existing interval code for 30 simulated one-minute slots in each configuration. The tests covered cron alone and cron competing with the timer.

| Admin setting | Cron only | Cron and timer | Duplicate dispatches |
| --- | ---: | ---: | ---: |
| 1 minute | 30 | 30 | 0 |
| 5 minutes | 6 | 6 | 0 |
| 15 minutes | 2 | 2 | 0 |

Each count is a decision to start work when a launcher reaches VP3. They do not measure actual HostGator launches, run time or successful completion on vp3.me. No host setting changed.

## Remaining validation

Phase 3 needs to follow each eligible result from preparation through the decision to share, defer or keep it private. Preserve delivery obligations independently of job completion and correlate related messages and notifications. A private result should not count as delivered. Permission changes and completed tasks must remain effective across retries.

Before release, verify the combined flow with Chat open and closed on the target hosting setup, including actual worker timestamps, duplicate prevention, device receipt, display and tap-through. No production account, mailbox, paid inference provider, phone or hosted scheduler was used here. This was a targeted test run. A long-duration deployment test remains separate.
