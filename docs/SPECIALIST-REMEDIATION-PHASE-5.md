# VP3 Cloud specialist remediation, Phase 5

**Branch checkpoint · December 24, 2026**

[Phase 4](SPECIALIST-REMEDIATION-PHASE-4.md) → [Phase 5 implementation](https://github.com/davemt74-lang/software/commit/2e9b331572e2b15a6bdb06a579f37cc72f8dc6c3) → [tested revision](https://github.com/davemt74-lang/software/commit/f528593c158bc3a0a9c0f8a0e3db5cf3e5444ac3)

This checkpoint addresses A03, A10, A11 and A17 in revision 2 of the remediation plan, pages 21–29. It covers Groups B through G alongside Group A and OB1. The tests use disposable accounts, offline model responses and controlled event timing. No owner permissions or production settings changed.

## What the owner should see

- A specialist can keep a routine finding private, identify a specific fact that needs verification, or hold a disputed item while unrelated work continues. DDD records the fact checked, any gap, the number of observations and the suggested recheck interval. An accepted comparison includes the other role, its contribution and the decision before and after review.
- Operator and GitHub keep Watch. Annotation can report a saved finding. These three roles cannot initiate unsupported Ask conversations. Existing conversation references still work.
- Brainstorm preserves a deadline risk after the owner dismisses a cover concept based on the same task. A second wording of the cover does not receive another announcement. The original rejection and deferral checks still apply.
- A first delivery check can proceed behind 25 already checked holds. The opportunity board can still find older completed work behind 26 active jobs.

## Measured results

All four jobs on the final code revision passed. The [worker log](https://github.com/davemt74-lang/software/actions/runs/51590944686/job/159455874927) contains both rotations and the [delivery log](https://github.com/davemt74-lang/software/actions/runs/51590944686/job/159455875409) records the individual deadlines. The [MariaDB job](https://github.com/davemt74-lang/software/actions/runs/51590944686/job/159455875537) exercised Gmail, the phone queue, specialist invitations and refund recovery using test accounts.

| Check | Chat open | Chat closed | What passed |
| --- | ---: | ---: | --- |
| Controlled role cases | 116 | 116 | 28 specialists and OB1, with eligible, unchanged, denied and interrupted cases |
| Distinct ordered comparisons | 812 | 812 | 756 between specialists and 56 involving OB1, with the inputs reversed separately |
| Shared routing choices | 212 | 212 | 53 triggers across 13 roles, each checked against four settings, including rejection of unsupported settings |
| Cross-group examples | 7 | 7 | Independent result, combined result, reverse order and withdrawn authority |
| Production deadline questions | 10/10 | 10/10 | A separate saved question for each eligible decision, with duplicate delivery suppressed |
| Slowest source change to saved question | 455 ms | 444 ms | Immediate local worker runs on GitHub Actions, with no wait for a host cron start |
| Quiet team rotation | 28/28 | 28/28 | Every specialist completed its inspection |
| Receipts acknowledged by OB1 | 67/67 | 67/67 | Includes partial pages. The quiet rotation produced zero unsolicited posts |

The 232 role cases test the review logic, permissions and durable workflow receipts. They use controlled facts for each role. The 1,624 direction traces use the same authorized inputs for the solo and paired comparison. They cover missing, late, denied, copied, unrelated and conflicting evidence and request cycles. They do not establish that each pair has exchanged live data or that every external integration supplied the required linking fields.

A separate browser check on the first implementation measured a saved specialist question appearing in **787 ms** during a 125-second simulated voice stall. It retained its message ID after reload. Send produced one saved response. Across ten desktop and ten mobile-width cold starts, Send was ready within 577 ms and the page loaded within 479 ms. The follow-up changed the comparison rules and tests. It did not trigger the browser workflow again. These measurements do not predict performance on vp3.me.

## Review and routing by role

Each role has its own minimum fact, stopping rule and fallback in the [review criteria](../includes/agent-review-domains-v8.php). The routing column counts shared triggers for Watch, Prepare privately, Ask in Chat and Report in Chat. A dash means the specialist uses its own authorized records, requests, work or review process. The existing on-request and disabled settings continue to apply.

| Group | Specialist | Shared triggers | Example of what limits a decision |
| --- | --- | ---: | --- |
| A | Tasks | 5 | Completion or a replaced recurrence ends the old task |
| A | Planning | 5 | A tentative window cannot replace a confirmed occurrence |
| A | Gmail | 3 | A newer reply can supersede the original request |
| A | Operator | 1 | A completed or revoked callback stays closed |
| B | Research | — | Verify a dated passage against the current edition |
| B | Transcriptions | 2 | Preserve the speaker, segment and any condition on a promise |
| B | Brainstorm | — | Apply rejection to the intended change and target |
| B | Curiosity | 1 | An answered question needs a changed premise |
| C | Education | — | A practice exercise needs permission |
| C | App Suggestions | — | Consider an existing shortcut before proposing a new app |
| C | Canvas | 5 | Check current record access and version |
| C | Coding | — | A reproduction belongs to the revision tested |
| D | Production | — | A verified replacement or closed capture window ends the old request |
| D | Video | — | A different clip version cannot validate an export |
| D | Media | 9 | Confirm the correct recording and access |
| D | Image Generator | — | Approval for one use cannot authorize a different transformation |
| E | Profile | 8 | Owner takeover ends automated handling of the turn |
| E | Commerce | — | A refund request alone cannot prove a completed transaction |
| E | Marketing | 10 | Lifetime totals cannot prove a change between periods |
| E | Advertising | — | Pause or cap prevents further action |
| F | GitHub | 1 | Match the watched request, head, base and job |
| F | Development | — | Check administrative scope and reproducibility |
| F | Annotation | 1 | Match the saved range and current document |
| F | Mission | — | An open dependency keeps the milestone open |
| G | Connected Sites | 2 | Check the specific ticket and its current version |
| G | Hardware | — | Keep simulated and physical evidence distinct |
| G | Location | — | Require consent and fresh observations |
| G | Agent Eyes | — | Check the active camera grant and explicit request |
| Coordinator | OB1 | — | Retain disagreement and keep independent work moving |

## How OB1 handles another specialist's evidence

The [comparison code](../includes/agent-review-peers-v8.php) works inside one authorized assessment. It compares available evidence without starting new specialist jobs. The original role retains responsibility for its decision. The server matches only evidence included in the assessment and checks the corresponding records after inference. The model cannot supply proof of a revision. Shared origins do not earn an extra vote. A comparison can qualify a conclusion or require more verification. It cannot grant a tool, send a message, take an action or lift a hold by itself.

Each assessment can accept up to two comparisons within 55 seconds. Dissent comes first. The cost shown is the number of inspected observations. It does not estimate provider billing. A 60- or 300-second recheck recommendation is bounded by recognized expiry and capture deadlines. It is advisory. The worker keeps its existing schedule.

| Owner and advisor | Decisive input in the controlled case | Result |
| --- | --- | --- |
| Planning and Location | Authorized fresh delay exceeded the setup margin | Recheck the exact occurrence. Unknown freshness leaves the solo result intact. |
| Transcriptions and Gmail | A conditional promise conflicted with the latest room on the same date | Preserve disagreement. A different date cannot settle the promise. |
| Coding and GitHub | The tested revision differed from the watched head | Require verification on the correct revision. |
| Production and Operator | A verified callback offered a replacement for an unassigned shot | Flag the replacement choice. No automatic callback. |
| Commerce and Canvas | A matching app record indicated resolution | Require independent verification before closing the exception. |
| Annotation and Research | The original passage matched document version and range | Qualify the lead. Leave the deadline under its existing controls. |
| Hardware and Video | The physical clip used a different device revision | Preserve the simulation separately and flag the mismatch. |

The comparisons deliberately withhold evidence, reverse inputs and change authority. A real saved Research passage and a transcript segment in the test database also went through the OB1 planner. The deadline and room disagreed. The attempted assignment was blocked even though both proposed reviews said to proceed. The disagreement stayed private. A deadline-only discrepancy now has its own label.

## Delivery, recovery and tests

The [Annotation test](../tests/specialist-annotation-v8.php) scans a saved browser note with Watch, Report and a repeat Report scan. It checks the queue and the short worker, challenges the report with an unauthorized question, then verifies one message in the correct Chat after replay. A separate run restores Watch before execution and verifies zero model requests and zero messages.

The [Brainstorm test](../tests/agent-initiative-brainstorm-specialist-v1.php) recovers a lost lease, separates two changes on a single task, dismisses one and verifies one saved announcement for the other. The comparison of paraphrases uses deterministic wording rules. Unfamiliar wording may still need separate review.

- [Final specialist workflow](https://github.com/davemt74-lang/software/actions/runs/51590944686) covers decisions, delivery obligations, full rotations and MariaDB. [Direction traces and native source tests](https://github.com/davemt74-lang/software/actions/runs/51590944686/job/159455875586) include both Chat states.
- [Initial specialist workflow](https://github.com/davemt74-lang/software/actions/runs/51590294884) and [browser and cancellation checks](https://github.com/davemt74-lang/software/actions/runs/51590294961) ran on the first Phase 5 implementation.
- Local checks included 96 PHP invocations across 86 test files, an additional Coding Canvas revision test and two JavaScript tests. The 75 additional runs below repeat earlier suites as each group joins. Each repeat used a fresh process on the same revision.

| Groups checked | Test runs passed | Suites added on this pass |
| --- | ---: | --- |
| A through B | 7/7 | [`agent-team-decisions-v7`](../tests/agent-team-decisions-v7.php), [`agent-ob1-callback-v4`](../tests/agent-ob1-callback-v4.php), [`agent-ob1-commitments-v4`](../tests/agent-ob1-commitments-v4.php), [`agent-ob1-list-pipeline-v4`](../tests/agent-ob1-list-pipeline-v4.php), [`agent-group-b-evidence-v5`](../tests/agent-group-b-evidence-v5.php), [`agent-initiative-brainstorm-specialist-v1`](../tests/agent-initiative-brainstorm-specialist-v1.php), [`agent-curiosity-analysis-v1`](../tests/agent-curiosity-analysis-v1.php) |
| A through C | 10/10 | [`agent-education-v1`](../tests/agent-education-v1.php), [`agent-existing-app-v5`](../tests/agent-existing-app-v5.php), [`agent-canvas-rotation-v5`](../tests/agent-canvas-rotation-v5.php) |
| A through D | 11/11 | [`agent-group-d-creative-v5`](../tests/agent-group-d-creative-v5.php) |
| A through E | 13/13 | [`agent-group-e-business-v5`](../tests/agent-group-e-business-v5.php), [`agent-group-e-marketing-v5`](../tests/agent-group-e-marketing-v5.php) |
| A through F | 16/16 | [`agent-group-f-delivery-v5`](../tests/agent-group-f-delivery-v5.php), [`agent-group-f-github-v5`](../tests/agent-group-f-github-v5.php), [`agent-group-f-missions-v5`](../tests/agent-group-f-missions-v5.php) |
| A through G | 18/18 | [`agent-group-g-connected-v5`](../tests/agent-group-g-connected-v5.php), [`agent-group-g-native-v5`](../tests/agent-group-g-native-v5.php) |

### Reproduce the focused checks

Use a disposable environment from the repository root. PHP needs SQLite. The workflow supplies the separate MariaDB service. The trace option prints one summary per ordered pair.

```bash
for mode in --open --closed
do
    php -d allow_url_fopen=0 tests/specialist-decisions-v8.php "$mode" --trace
    php -d allow_url_fopen=0 tests/specialist-pace-v8.php "$mode"
    php -d allow_url_fopen=0 tests/agent-team-rotation-v7.php --phase2 "$mode"
done
php -d allow_url_fopen=0 tests/specialist-annotation-v8.php --report
php -d allow_url_fopen=0 tests/specialist-annotation-v8.php --withdraw
php -d allow_url_fopen=0 tests/agent-initiative-brainstorm-specialist-v1.php
php -d allow_url_fopen=0 tests/agent-group-b-evidence-v5.php
node tests/specialist-diagnostics-v8.cjs
node tests/specialist-occurrences-v8.cjs
```

## Remaining work

Phase 6 covers correction and reversal, readable history per role, channel diagnostics, notification and voice outcomes, delivery without reopening a browser, and return to the right Chat. Physical display, tap-through and live host timing remain unverified. The controlled day and pilot remain separate. This phase adds no schema migration. The eventual deployment still requires the earlier database upgrade.
