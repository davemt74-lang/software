# VP3 Cloud • Phase 7 testing and certification

The branches `phase7/testing-certification`, `phase7/combined-certification-1345` and `phase7/combined-room-motion-1345` accept short rehearsals and block the day command. Keep all prior recordings intact. The Room Motion candidate adds camera and depth processing to the combined Cloud application, DDD, reliability updates and test kit.

## Rehearsal

Use a disposable Linux account and checkout on a machine dedicated to testing. The private directories below are examples. Keep all site configuration, credentials, production data and web roots off the machine. The worker starts with a short environment allowlist, fresh temporary directories, controlled accounts and SQLite. PHP exercises the application's real readers, scheduler, workflow journal and OB1 handoffs. Model and delivery boundaries are fixtures.

The runner uses Python 3.11+, Git, PHP CLI with PDO SQLite, mbstring, DOM, curl, openssl, sodium, fileinfo and pcntl, Node.js and Playwright with Chromium. Check PHP child processes too. The session recovery fixture spawns PHP through its actual binary, which needs the same extensions as the parent. Install Playwright in an ancestor of the checkout and of the evidence, for example in the private lab parent. Keep all dependencies outside the Git checkout. Set `PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH` if using a separate Chromium installation.

Run on a clean, fully committed checkout with no missing files. Each evidence name must be new. The program refuses to reuse a directory, share an active evidence parent or write under a recognized web root.

```sh
umask 077
python3 -B tests/phase7/test_guards.py
python3 -B tests/autonomous-trial-v7.py rehearse ../evidence/short-01
python3 -B tests/autonomous-trial-v7.py status ../evidence/short-01
python3 -B tests/phase7/verify-kit.py ../evidence/short-01 ../audit-01.json
python3 -B tests/phase7/dashboard.py ../evidence/short-01 --audit ../audit-01.json --export ../short-01.html
```

The rehearsal takes four worker samples with one real retry interval. It then closes the sample and runs all scheduled native cases in separate fixtures. A slow-reader test and a 125-second stall take real time. Wall time spent on fixtures earns zero day credit. The `rehearsal_end` pulse marks the end of sampling. Only a chained `suite_end` establishes that all scheduled cases finished. The day verifier refuses this format.

The six feature scores each use ten named checks. The audit records separate booleans for the kit and the scenario results. A failed application check still returns a nonzero suite and audit exit code even when all 60 tooling checks pass. Preserve failures and inspect the report. Do not relax a threshold or silently substitute another run. A failed suite with a complete log can still be audited and exported. A partial suite cannot receive a full audit.

Run `php tests/agent-team-rotation-v7.php` separately to check all 28 readers on one fully configured test account. Allow about six minutes for real retry intervals. The fixture refreshes the same simulated watch while Commerce and Brainstorm finish reading their pages. It compares the ordered histories sent to OB1 and the exact receipt keys acknowledged by that run. This supplemental exercise earns no time or participant credit in the day trial.

## Isolated services and monitoring

The service templates are optional Linux deployment definitions. They are deliberately separate from the Cloud package. Neither is installed or started by the test scripts.

* The rehearsal unit runs as `vp3-lab`, with a read-only checkout at `/srv/vp3-lab/source`, a private temporary directory, private network namespace with loopback, and persistent evidence under `/var/lib/vp3-lab`. Place readable Playwright modules in both parent paths and the browser in `/srv/vp3-lab/browsers`. Confirm that these tools work in the service sandbox. A unique unit instance names the run. No automatic restart is configured.
* The independent observer needs only Python and `tests/phase7/watch.py`. Use another machine for survival of a test host failure. Expose only the atomic `pulse.json` through a private read-only mount or an independently maintained mirror. Pin the 64-character run ID printed at startup through a trusted channel. It is the SHA-256 of the first configuration. The template reads `/mnt/vp3-mirror/<run ID>/pulse.json`. The observer account saves its own history separately. No mount, remote computer, transport or notification destination is provisioned by the repository.
* The observer emits JSON to stdout on state changes, so an existing supervisor can collect alerts. It writes its own append-only incident and observation journal. A once-only check returns 2 for incidents. Missing workspace, missing file, unreadable evidence, stale mirror, observed heartbeat gap, clock drift, changed identity, regression, abort and closure have separate meanings. A stale mirror alone cannot prove the worker stopped. An observed gap over 60 seconds stays in the pulse even after fresh turns. The observer cannot repair or restart a test.

```sh
python3 -B tests/phase7/watch.py "$MIRROR/pulse.json" --run-id "$RUN_ID" --state "$OBSERVER_STATE" --once
```

Omit `--once` for continuous 15-second checks on the independent computer. Use synchronized clocks. Keep the observer state outside the mirror and the trial. The primary worker's heartbeat advances only after a completed turn. Scenario logs and dashboard reads cannot refresh it. An end pulse means the recording awaits evidence review.

## Reading the evidence

Run `python3 -B tests/phase7/dashboard.py ../evidence/short-01` for a local read-only view. The random loopback port appears in the terminal. It serves the dashboard and aggregate JSON only. The page polls every ten seconds and retains a warning on lost access. A standalone HTML export performs no polling. Keep exports private. The digest chain detects inconsistent records and altered logs. It does not authenticate someone who controls the entire storage volume. Retain a separately trusted run ID, source tree and observer history.

* Each of the 28 specialists and OB1 has ten checks. They cover participation, native proof, initial handoff, complete observation, matched behavior, sustained window coverage, timeliness, final receipt reconciliation, continuity and shared safeguards. A native case can supply the behavioral check only. App Suggestions cannot supply an executive assessment. A retry cannot erase an earlier observation. Receipt credit stays in its original window even if OB1 reads it after a boundary.
* The 203 cells represent 29 participants over seven windows beginning at hours 0, 2, 6, 10, 14, 18 and 22. Observation in an open window is provisional. A closed window needs a complete read, or a verified OB1 assessment that acknowledges work. The opening window permits documented limited Profile and Marketing inputs, an exact observed GitHub watch and reviewed Brainstorm briefs. Limited reads never supply full coverage. The later arrivals and full-source proofs still have to pass. A missed later window fails even after an earlier success.
* The additional collaboration fixture checks three independent sources in all six orders, a missing or copied source, disputed evidence, missing notification consent, a correction, a retired dispute, a competing appointment and an urgent hold. It cannot contact an owner.
* Resource data covers cumulative worker CPU, sampled CPU as a share of one core, peak PHP heap, SQLite page allocation, probe latency, worker latency and metered fixture calls. These exclude whole-host and production database costs. The planning estimate uses four bytes per token and measured input and output bytes. Optional `--rates INPUT OUTPUT` values are USD per million tokens. The dashboard projects a chosen count of similar calls. Fixture outputs are short and do not predict live pricing or model behavior.
* The cold-load trace separates navigation to first byte, HTML receipt, visible restored conversation and actionable Send. The current Chat target is under three seconds for each of ten desktop and ten mobile starts. The same starts must finish loading the Chat document in under five seconds as measured by Navigation Timing loadEventEnd. Each of the three Upgrade and three DDD responses must stay under two seconds. The browser and verifier share `tests/fixtures/autonomous-load-limits-v7.json`. Earlier recordings retain their original timing requirements. Only the fixture browser and local server are measured.

## Before a future day

Review the combined checks and freeze the exact commit and tree after resolving any faults. Verify durable storage, independent observation and network isolation on the selected machines. Use fresh evidence. A valid day requires 2,880 scheduled turns, a real elapsed 86,400 seconds, continuous evidence and successful closure. Individual acceptance review and any separately authorized live-provider validation remain distinct. No short run, sample extrapolation or partial-day combination can satisfy that requirement.
