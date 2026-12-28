# Phase 7 · The 28 specialists and OB1 working together

The 28 specialists and OB1 completed four short runs on the same development revision. Each run used a fresh set of synthetic accounts and a private database. All 11 GitHub jobs passed. The existing `vp3-specialist-remediation` branch contains all of the work. No additional site or account setup is needed for these tests.

**The 24-hour test remains on hold.** No part of this rehearsal counts toward a full day. The uninterrupted trial (A14) and individual live checks (C10) remain open. The live host, real accounts, provider acceptance and physical device delivery still need separate verification.

[Code under test](https://github.com/davemt74-lang/software/commit/6736c7ea279e985d7d88e38abc4bd645cef549cd) · [Phase 7 checks](https://github.com/davemt74-lang/software/actions/runs/51605302916) · [Specialist checks](https://github.com/davemt74-lang/software/actions/runs/51605302994) · [Browser and concurrency](https://github.com/davemt74-lang/software/actions/runs/51605303061)

## What happened when everyone worked together

| Test input | Chat during the work | Specialists finished | Reports acknowledged by OB1 | New messages | Extra messages on retry |
| --- | --- | ---: | ---: | ---: | ---: |
| Routine work | Open | 28/28 | 67/67 | 0 | 0 |
| Routine work | Closed | 28/28 | 67/67 | 0 | 0 |
| Unassigned video shot due in 30 minutes | Open | 28/28 | 67/67 | 1 | 0 |
| Unassigned video shot due in 30 minutes | Closed | 28/28 | 67/67 | 1 | 0 |

1. OB1 was busy while the specialists inspected their sources. The test first confirmed three completed reads and 25 outstanding. A second owner also received service with one planning slot available.
2. Commerce and Brainstorm each needed more than one pass. Each partial read and subsequent completed read has a separate receipt. The total of 67 includes repeat inspections. Only a completed inspection counts toward the 28 specialists.
3. After OB1 became available, one review received the history in order and acknowledged exactly the original receipt IDs. A controlled model response proposed no additional jobs. The application handled the deadline and saved its question through the scheduled worker.
4. The delivery case added a single shared deadline. The verified question included the current deadline, asked who could take the shot and excluded the private brief. The closed test checked the database before restoring Chat presence. The owner saw the same message ID after the worker ran again.
5. A separate reader compared each saved snapshot with the expected account, agent, conversation, role, report, event, decision and message. It rejected a different database identifier, a missing receipt and a reversed message expectation in each run.

The quiet case preserved the original no-post check with delivery disabled. The deadline case allowed delivery to the test conversation only. In these four runs, Chat status came from the planner’s activity record. Separate browser checks exercise the visible UI.

## Who supplied the 67 receipts

The local replay recorded the same inspection sequence in all four runs. A partial page stayed outstanding. The worker could repeat a completed inspection once it became due again.

| Group | Participants | Completed reads | Partial reads | Receipts |
| --- | --- | ---: | ---: | ---: |
| A | Tasks & Lists, Planning & Scheduling, Gmail, Operator | 8 | 0 | 8 |
| B | Research, Transcriptions, Brainstorm, Curiosity | 7 | 10 | 17 |
| C | Education, App Suggestions, Canvas Apps, Coding | 8 | 0 | 8 |
| D | Production, Video, Media & Entertainment, Agent Images | 8 | 0 | 8 |
| E | Profile, Commerce, Marketing, Advertising | 7 | 3 | 10 |
| F | GitHub, Agent Development, Annotation, Missions | 8 | 0 | 8 |
| G | Connected Sites, Hardware, Location, Agent Eyes | 8 | 0 | 8 |
| **Total** | **28 specialists reporting to OB1** | **54** | **13** | **67** |

At the end of pass one, 26 specialists had finished. Commerce finished on pass four and Brainstorm on pass eleven. A second, separate test of the closed worker also recorded 28 initial reports while OB1 was busy and 28 acknowledgements on the next pass.

## Additional checks on the same code

| Check | Chat open | Chat closed |
| --- | ---: | ---: |
| Eligible, unchanged, denied and interrupted reviews across 29 roles | 116/116 | 116/116 |
| Ordered pairs of roles compared | 812 | 812 |
| Cross-group handoffs | 7 | 7 |
| Prepared messages saved through the application writer and verified | 29/29 | 29/29 |
| Repeated writes that kept the original message ID | 29/29 | 29/29 |
| Unexpected additional messages on retry | 0 | 0 |
| Production deadlines supplied one minute apart | 10/10 | 10/10 |
| Slowest time from the deadline change to the saved question | 2.878 s | 2.876 s |

The 232 reviews and 58 prepared messages are separate controlled checks. A prepared message tests each role’s delivery path. The team comparison above tests whether a shared issue results in a single useful question. None of the 58 role checks had an enrolled phone. The one-minute test measured from the local source change through the saved Chat message. Its timings exclude the wait for a hosting scheduler.

## Coverage against the Phase 7 plan

These are observations from short tests. The planned full day and checks on the intended host remain pending.

| Case | What the short tests checked |
| --- | --- |
| E01 · Identity | Switching user or agent could not transfer the original evidence. An authorized preview used the current name and a tap returned to the original item. |
| E02 · Independent work | The 28 readers progressed with OB1 occupied. Partial inspection history survived the handoff, and the second owner received service. |
| E03 · Private result to action | The deadline matched the saved decision, event, message and private conversation. No private instructions appeared. Replaying the worker preserved the original message. |
| E04 · Proactive timing | Ten deadlines arrived one minute apart in each Chat state. The browser also measured how long a saved question took to appear during a stall. The full set of idle periods and boundary cases remains open. |
| E05 · Gmail | Three synthetic messages in two cards produced one alert per entitled destination. The configured name and count appeared without private subject text. Distinct scans had separate identities. |
| E06 · Channel independence | Browser success did not hide phone failure, and the reverse also passed. No physical installation was observed. |
| E07 · Cancellation | SQLite and MariaDB each exercised 100 revocations before dispatch, 100 in-flight acceptances and 100 unknown outcomes. Re-enabling caused zero resends. |
| E08 · Repeated actions | The reminder and task checks covered repeated actions, snoozes, dates, stale actions and failed writes. |
| E09 · Collaboration | The ordered comparisons covered 756 specialist pairs and 56 pairs involving OB1 in each Chat state. The collaboration test exercised all six arrival orders, copied reports, missing inputs, contradictions and a later correction. |
| E10 · Voice | Browser and database tests distinguished an exclusive claim, interruption, expiry and a completed announcement. No physical audio output was verified. |
| E11 · Corrections | Controlled decisions used corrected or withdrawn evidence and kept unrelated revisions and other owners separate. |
| E12 · Permissions | Revocation, identity changes and late delivery were tested with controlled grants. Live camera, visitor and location behavior still require device checks. |
| E13 · Scheduling | With four competing launchers, 30 simulated minutes produced 30, 6 and 2 due starts at 1-, 5- and 15-minute settings. Both timer configurations passed. These counts do not establish the host schedule. |
| E14 · Responsiveness | During a 125-second simulated voice stall, a question appeared in 784 ms. Across 20 desktop and mobile-width cold starts the slowest time to an actionable Send button was 834 ms and the slowest full page load was 753 ms. |
| E15 · Upgrade and recovery | In each of four disposable copies the specialist installer ran twice. After interrupting an uncommitted handoff, all 13 retained tables matched their original row counts and contents. Reversal at every commit boundary and restoration on the intended host remain unverified. |

## Reproducibility and limits

- **Regression inventory.** The [75 tests](../tests/phase7/baseline-v8.txt) match the register in the original order. All 75 passed on the revision above. Ten used disposable MariaDB and the other 65 used the default local test setup. The previously intermittent phone push test passed on this run. Its earlier conflict remains part of the audit history.
- **Short worker test.** All 65 scheduled scenarios passed, including deliberate failures, recovery and browser cases. The six groups of observer, dashboard and test-tool checks passed 60/60. These checks assess the testing tools. They do not certify individual specialists for a full day.
- **Evidence.** GitHub Actions retained the per-test outcomes, expected cases, observations and separate audit. The [window checklist](../tests/phase7/windows-v8.json) covers 29 roles over seven windows. All 406 entries remain pending, with 203 each for quiet and delivery-enabled testing. The day command is blocked on this development branch.
- **Scope.** The rehearsal used synthetic owners, test providers, controlled model responses and temporary databases. No live mail, calls, payments, production posts or installed device notifications were requested. Phase 7 changed only tests, workflows and this report. The earlier application changes still require a database upgrade at deployment.

## Failures found and corrected

| Observation | Resolution |
| --- | --- |
| The open-Chat rotation updated a missing activity row. | Establish presence and ask the planner to confirm the selected Chat state on every pass. |
| Video could not complete its inspection when the new deadline led it to read the project. | Supply the missing project fields in the disposable database. Both cases now start from the same schema. |
| Two older checks disagreed with worker and request behavior. | Check both the unavailable-result reason and the delivery-check marker. Run the media request outside a transaction and remove only its test row afterward. |
| [First run](https://github.com/davemt74-lang/software/actions/runs/51603220424) recorded 74/75 baseline results and 64/65 scheduled scenarios passing. Its summary upload also failed. | Route the invitation test to MariaDB for its table change. Collect summaries outside the checkout and retain individual failure details. |
| The [second run](https://github.com/davemt74-lang/software/actions/runs/51604750155) passed 75/75 but still failed the DDD clipboard check in both browser runs. | Check the exact last-attempt deadline and next inspection time on the same line, both elapsed times and separate channel states. The corrected DDD browser suite passed 260 checks. |

## Repeat only the short tests

On a clean checkout of the development branch, choose an unused private path outside the checkout. The first command checks the test safeguards. The second runs the four team comparisons. Neither starts the day test.

```sh
python3 -B tests/phase7/test_guards.py
python3 -B tests/phase7/paired-v8.py ../phase7-short-results
```

The [short workflow](../.github/workflows/specialist-phase7.yml) supplies disposable MariaDB, PHP and Chromium for the broader checks. The [specialist workflow](../.github/workflows/specialist-remediation.yml) covers role behavior and delivery. The [contention workflow](../.github/workflows/specialist-contention.yml) records interactive timings. For the additional local timing check, run each of the following independently on the same checkout.

```sh
php -d allow_url_fopen=0 tests/specialist-pace-v8.php --sweep --timed --open
php -d allow_url_fopen=0 tests/specialist-pace-v8.php --sweep --timed --closed
```
