# VP3 Cloud specialist remediation, Phase 4

[Phase 3](SPECIALIST-REMEDIATION-PHASE-3.md) ended at `da41b374fa90`. This branch checkpoint covers six findings in revision 2 of the plan, pages 15–20. It tests whether a useful question actually reaches the user's private Chat. A completed job, private result or accepted provider request alone earns no credit for that outcome.

## Why a completed assignment could leave Chat silent

1. The short worker could leave pending questions waiting for full maintenance. It now checks for report decisions, Brainstorm opportunities and OB1 adjustments after releasing its short lock and after completed work. Each check takes up to three events through the existing delivery and permission checks. Other maintenance keeps its own schedule.
2. The one-minute worker could start while the Production reader still had 240 seconds left on its idle timer. A new or newly urgent unassigned draft can now bring its authorized reader forward. The worker checks the owner, state and deadline before reading the private source. A lease or delayed retry stays in force. Unrelated readers keep their schedule.
3. Once the rest of the team joined, two Commerce reports occupied both OB1 slots. Both timed runs missed the seventh question on that revision. OB1 now uses one slot for the nearest new qualifying deadline and keeps the other for the oldest unread report. The same shot and deadline seen by a second specialist do not get priority twice.

## Delivery evidence

In the timed deadline replay, each test account had an older unanswered question. The replay added ten different unassigned shots at 60-second intervals. It started the readers at rest, used the worker's account selection and native source reader, supplied an offline model response with no assignments, then ran the minute delivery path. A pass required a distinct saved question in the correct Chat for that run and deadline. Immediate redelivery had to produce zero extra posts. Other accounts competed for review.

| Chat state | Questions saved | Slowest discovery and scheduling | Slowest save from source change | Elapsed over ten starts |
| --- | --- | --- | --- | --- |
| Open | 10 of 10 | 1.366 s | 1.575 s | 541.038 s |
| Closed | 10 of 10 | 1.395 s | 1.610 s | 541.011 s |

The local test used disposable SQLite accounts and scheduled PHP invocations. The open case supplied focused, idle presence. The closed case had no active Chat session. The first and tenth starts are nine minutes apart. The timed run exercised the existing-account path. The final branch also tests the very first review on a new account.

In a separate test, a new draft arrived at three points between consecutive one-minute checks, alongside an undated draft. Each run saved exactly one eligible choice. These measurements include the wait until the next worker start.

| Arrival after the prior boundary | Wait until the next check | Open Chat, total | Closed Chat, total |
| --- | --- | --- | --- |
| 1 second | About 59 seconds | 59.814 s | 59.898 s |
| 30 seconds | About 30 seconds | 30.828 s | 30.838 s |
| 59 seconds | About 1 second | 1.884 s | 1.859 s |

There was only 102 ms of margin in the slowest case. Host delays, provider work, other source intervals and larger review queues can push delivery beyond a minute. The test did not measure HostGator or change its schedule.

In a separate Chromium check, a test event written through the specialist Chat writer appeared in the focused viewport in **296 ms**. The same saved ID appeared exactly once after reload. The test ran during a 125-second simulated voice stall. Across 20 isolated desktop and mobile-width cold starts, the longest measured time to a Chat action was 779 ms. The longest page load was 612 ms. The browser check measures a saved question reaching the user interface, separately from the native deadline replay.

## Evidence by finding

| Finding | Behavior exercised | Scope |
| --- | --- | --- |
| A05 · OB1 review | Two available places took two of three verified reports. The third remained owed. An empty assessment preserved pending work. | A scheduled review can produce a question even if the model queues no new assignment. |
| A06 · Private escalation | A private unassigned shot crossed the one-hour threshold. Rechecking it produced a single question without another planner run. A changed deadline invalidated the old alert and history. | The question gives the UTC deadline and asks who can take the shot. The title, brief and instructions stay private. |
| A08 · Requested task result | Both new and reused task work answered the original requester once. A read alone stayed private. Reloading follow-through exposed only the permitted summary. | Tests cover a single verified task in the original agent and conversation. |
| A09 · Question spacing | Different subjects could proceed after 60 seconds. Changed evidence on the same subject waited 300 seconds. Identical questions stayed suppressed after an unrelated reply. | The checks cover 0, 59, 60, 61, 299 and 300 seconds, ten simulated idle checks, quiet hours, drafts and voice activity. |
| N01 · Priority | All 28 specialists and OB1 passed shared checks for dated, routine, changed, unverified and denied evidence. Disabling each specialist blocked its priority path. | Shared eligibility is separate from each specialist discovering a useful case in its own data. |
| N05 · Gmail | Two distinct mixed scans each accepted three messages. Each retained separate priority and routine cards, with one alert identity per scan and one encrypted request per entitled destination across the first attempt and replay. | The simulated Main Feed and paired-phone transports ran with Chat closed. Preview used the configured agent name, a count and no private subject. Empty scans and history imports could not create a new arrival alert. |

## What the other checks covered

- **Group A** tests preserved the selected recurring reminder date, later occurrences and separate tasks. Travel and setup left a ten-minute conflict on one appointment. A correction withdrew the stale conclusion. Private sources stayed private. Operator's 82 paired-worker and 47 authority checks passed. A separate offline transport test simulated a timeout after submission, a concurrent attempt and a database reconnect. One simulated submission remained uncertain. No real call was placed.
- **All 28 specialists and OB1** exercised shared permissions, independent review progress, two-account competition and worker isolation. In each Chat state all 28 completed their inspections. OB1 acknowledged all 67 partial and complete receipts in one assessment with zero unsolicited posts in that quiet test. Inspection counts measure what the readers checked. They do not imply 28 public posts.
- **Failure handling** covered an interrupted MariaDB transaction and a successful retry that created one pending question. A decision that expired during quiet hours stayed superseded through ten further delivery checks in each Chat state. Normal operation, busy dispatch, busy planning and yielding to another worker each reached the minute delivery check.
- **Regression coverage** includes 27 local PHP suites plus the JavaScript reminder checks. The [review, mail and worker workflow](https://github.com/davemt74-lang/software/actions/runs/51511155397) exercises the earliest deadline against competing older reports and checks a fresh account. The [browser and cancellation workflow](https://github.com/davemt74-lang/software/actions/runs/51511305822) also exercised four competing launchers at the 1, 5 and 15 minute settings and cancellation on SQLite and MariaDB.

### Reproduce with disposable data

Run these from the repository root with PHP CLI and SQLite. The timed commands each take roughly nine minutes. The browser and native database environments are defined in the linked workflows.

```bash
php -d allow_url_fopen=0 tests/specialist-pace-v8.php --sweep --timed --open
php -d allow_url_fopen=0 tests/specialist-pace-v8.php --sweep --timed --closed
php -d allow_url_fopen=0 tests/specialist-pace-v8.php --burst --closed
php -d allow_url_fopen=0 tests/specialist-attention-v8.php --threshold
php -d allow_url_fopen=0 tests/specialist-minute-v8.php
```

### Assumptions and remaining work

The initial policy for an unassigned shot treats a deadline within an hour as high and the final ten minutes as critical. A private decision can be reconsidered at the threshold or within six hours, bounded by receipt expiry. The coordination duplicate check examines up to 80 recent matching records from seven days. These are implementation choices for validation. They do not grant permission to contact anyone or change an assignment.

Phase 5 still needs the domain-specific checks for Groups B through G and their links back to Group A. Carry forward the full venue email, callback, equipment and rescheduling sequence. Test contradictory evidence in both orders, copied origins, a missing specialist, delayed peer replies, corrections and isolation between owners. Phase 6 still needs physical device receipt, display, tap-through and return to the original Chat. Subscription settings, live Gmail, carrier behavior, hosting delays and the controlled-day test remain unverified.

This is branch work only. For a future release, the normal upgrade path adds `vp3_report_attention_v8` with `attention_due_v8` and a `capture_review_v8` index on production tasks. No live site, database, mailbox, subscription or host schedule was changed.

[Decision and Gmail changes](https://github.com/davemt74-lang/software/commit/4bed87eee590c8b0640a911a351d7990368d7bbb) · [Minute worker](https://github.com/davemt74-lang/software/commit/8a27fbf39eadf6d19f9b89cec2dce12b79ef09c5) · [Browser test](https://github.com/davemt74-lang/software/commit/f199732d786079c610e03c7ecc3986b0f71707a4) · [Discovery and review order](https://github.com/davemt74-lang/software/commit/855a8be10ede0e6c80a9391b4e1b20decba99ea2) · [Workflow coverage](https://github.com/davemt74-lang/software/commit/42ba5b27894e5329cd6e135fa752d1d307aa7aa2)
