# GitHub Specialist development checkpoint

Repository: `davemt74-lang/software`.

## Section 4: failure investigation

PR: https://github.com/davemt74-lang/software/pull/1038

Verified source head: `46eedc70bdc2fb9dd88b97a16a646f47b416ad68`.

This revision independently repairs optional investigation failures: an evidence
HTTP 401 or 429 retains an already verified core PR observation. Rate limits
still pause every watch sharing that credential. A changed PR head/base rejects
obsolete evidence. The published source tree matched the locally tested tree.

Local checks passed: 43 isolated investigation checks; 34 native watch-service
checks on SQLite and MariaDB; 78 native watch-card concurrency checks and 37
watch-worker concurrency checks on MariaDB. Existing watch, escalation,
Development and private-source suites passed. Hosted original-Chat browser
coverage passed 107 checks, including the new investigation rendering, job
links, provisional language, candidate paths and raw-data exclusion. Desktop
and 320-pixel mobile screenshots were visually inspected.

At this checkpoint, 16 of 17 final-revision workflows passed. HomeServer Runtime
Journey initially failed in the existing `initiative-activity-browser.mjs`
focus-receipt timing assertion. Run `46818444271`, failed job `143246990395`.
The log is consistent with a focus heartbeat being coalesced with another
in-flight heartbeat; that inference is not a reproduced root cause. A targeted
retry was authorized and started as job `143257885233`. Check its result before
merging. Do not merge until the exact final revision's applicable workflows pass.
Do not modify or weaken the activity ordering assertions simply to obtain green CI.

Live production cron execution and owner-approved GitHub log delivery remain
production acceptance checks, distinct from automated software verification.

## Section 5: isolated implementation draft

Branch: `feature/github-repair-handoff-v1`, based on the Section 4 source head
above. The branch is a development checkpoint, **not a completed section or a
production release**. Preserve its changes and inspect the current branch head.

Implemented draft components:

- Bounded structured evidence with exact head/base, workflows, runs, attempts,
  failed jobs, candidate files, previous successes, confidence, missing evidence,
  required acceptance checks, and original private Chat/watch identity.
- Explicit repair receipt migration; encrypted evidence, owner/watch deduplication,
  original-card binding, and private owner/Agent/Chat authorization.
- Handoff into the existing native Development queue, with a Coding specialist
  permission snapshot. No second coding execution engine is introduced.
- Fresh source verification before claim, completion and approval; source changes
  supersede queued repairs. Native progress is bound to the live coding lease.
- Exact retained Git bundles, independently approved publication leases, fixed
  `vp3-repair/<assignment-id>` branches, draft PR creation, same-account checks,
  uncertain publication receipts and read-only recovery. Merge is never granted.
- The existing isolated worker fetches and verifies the exact PR ref before coding.
  Source-read credentials and publisher credentials are excluded from the coding
  adapter's environment. Publisher credentials are separate from worker/stage tokens.
- Publication defaults off. Core setting `VP3_AGENT_DEVELOPMENT_GITHUB_PUBLICATION=1`
  and worker setting `VP3_AGENT_DEVELOPMENT_PUBLISH_ENABLED=1` are independent of
  investigation access. The reviewed publisher requires an explicit GitHub write
  credential for the same connected GitHub user, configured on the trusted worker.

Draft verification so far: evidence contract 15 checks; native assignment and
publication receipt service 21 checks on SQLite and MariaDB; existing Development
60 checks on both database engines; native runner and Chat HTTP tests passed;
publisher 7 tests passed; isolated runner and retained-source tests passed.
These checks do not establish completion of the unimplemented interfaces below.

Required next work before scoring Section 5 complete:

1. Finish and independently audit the publication path, including credential
   isolation, unknown outcomes, cancellation/permission races, retained-source
   limits, and retention cleanup. Test actual local Git pushes to a disposable
   bare repository as well as transport fixtures. Never run live test writes.
2. Add reviewed Chat card controls for investigation/assignment, review, cancel,
   exact publication approval, read-only recovery, and repair-PR tracking.
3. Project assignment progress into only its original Chat card and into OB1/Top
   of Mind. Preserve generic persisted Chat context and frozen source snapshots.
4. Use canonical background watches for published repair PRs; return their
   verified results to the originating watch. Resolve only from real evidence.
5. Wire the migration into explicit Database Upgrade and setup/install parity.
   Never install the table from a read request or worker.
6. Extend actual HTTP/browser and concurrency tests. Preserve all existing
   consolidated CI governance, and add the new tests to the existing workflows.
7. Add final operator/deployment documentation and full-package file checks.
8. Reconcile the branch with verified merged Section 4/main, run applicable
   hosted workflows on the exact final head, then PR and merge only after green.

The established isolated Development runner supports the VP3 software repository
and platform administrators. Do not silently expand that authority or claim
general repository support. Keep unavailable configuration explicit in the UI.

## Remaining authorized sequence

After Section 5 is verified and merged: Section 6 configurable reviewed workflow
retries; Section 7 PR dependencies/conflicts; Section 8 project dashboard;
Section 9 CI performance/optimization (including the observed activity-fixture
timing failure); Section 10 approval-based release/deployment management.

The user has already approved GitHub publication, PR creation, repairs and verified
merges. Do not ask again. Preserve concurrent agents' work. After completed work,
build a complete VP3 Cloud deployment ZIP from the latest verified main, including
other merged changes; never label a patch or draft branch as the full deployment.
