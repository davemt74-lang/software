# GitHub Specialist development status

Repository: `davemt74-lang/software`.

## Section 4: failure investigation — merged

PR: https://github.com/davemt74-lang/software/pull/1038

Final source: `6d9d4cb8fd5b03a80f160194e4a244290d614c38`.
Merge: `dc4c790a944bf6c8ce273cfd7070b1d2e9eeae74`.
All 17 workflows passed before merge. Optional investigation read failures retain
verified core observations; rate limits preserve credential-wide backoff.
Production cron and real log delivery still require deployment acceptance.

## Section 5: specialist repair handoff

PR: https://github.com/davemt74-lang/software/pull/1042
Branch: `feature/github-repair-handoff-v1`.

Merged at `e1aeb2d4f09472afcf6346e84772df1bab015ec7` after all 22 applicable
workflows passed on the final published head. The combined Cloud package through
PR #1042 was delivered and the owner reports initial installed testing is good.

Implemented behavior:

- Exact bounded head/base, workflow, attempt and job evidence, missing-evidence
  statements, acceptance criteria and original private Chat/watch identity.
- Explicit, idempotent repair-receipt migration shared by setup and upgrade;
  encrypted evidence, owner/watch/evidence deduplication, and no read-side install.
- Reviewed assignment into the existing native Development queue through OB1 and
  Coding, preserving native specialist snapshots and source-pinned worker leases.
- Original Chat review/assign, progress, candidate publication review, cancellation,
  and read-only unconfirmed-publication recovery controls. Candidate text uses
  text nodes; full commit identifiers wrap on 320-pixel screens.
- Fresh source/grant revalidation at claim, completion and approval. Browser
  authority is checked before the assignment commits. Expired coding workers
  and changed Development settings cannot remain labeled as actively testing.
- Private retained exact Git bundles with bounded size and managed cleanup after
  seven days. Coding receives neither read/write GitHub credentials nor Cloud
  worker/preview tokens. Worker code remains outside the editable checkout.
- Separately approved publication of the exact tested commit to a fixed new branch
  and draft repair PR. The trusted runner rechecks its Cloud lease immediately
  before each external write without giving that token to the publisher.
- New-branch leases reject concurrent ref creation, including ancestor commits.
  Lost acknowledgements never automatically redispatch a writer. Read-only
  recovery verifies the actual PR account, repository, branch and tested commit.
- Canonical repair PR watches share the existing worker and credential budget.
  Progress remains in the original card and original-Chat OB1/Top of Mind feed.
  Resolution requires the exact repair merge followed by a later passing source
  observation at a different commit. No merge/deployment authority is granted.

Validation includes isolated evidence contracts, SQLite/MySQL native assignments
and tracking, concurrent HTTP assignment requests, grant/browser revocation,
expired leases, stale heads, original-card/model-context preservation, actual Git
bundle pushes to disposable local bare repositories, publication write gates,
credential isolation, retention cleanup, and desktop/mobile browser journeys.
Required checks are integrated into the existing consolidated workflows; no
standalone workflow or non-blocking acceptance gate is introduced.

Deployment: [GITHUB-REPAIR-HANDOFF-DEPLOY.txt](GITHUB-REPAIR-HANDOFF-DEPLOY.txt).
The established runner supports platform administrators and the VP3 software
repository. Publication defaults off and requires separate Cloud/worker setup
and a same-user write credential. Configuration and live deployment acceptance
are distinct from automated software verification. No production deployment or
live test repair has been performed during this recovery.

## Later sequence

Section 7 is an isolated draft on `feature/github-pr-dependencies-v1`, stacked
on Section 6 while its CI is blocked by GitHub's Actions/Webhooks incident. It
adds reviewed dependency plans, current conflict/check observations, exact-head
review, cycle rejection, transitive blockers, encrypted persistence and original
Chat review/progress. Its native and actual HTTP checks pass locally; hosted
browser/current-head qualification and Section 6 merge remain release gates.
See [github-dependencies-v1.md](github-dependencies-v1.md).

Section 6 reviewed workflow retries is implemented on
`feature/github-workflow-retries-v1`, PR
https://github.com/davemt74-lang/software/pull/1045. It adds separate source-pinned consent,
durable single-dispatch receipts, read-only uncertain recovery, existing-worker
follow-through and original Chat controls. SQLite/MariaDB service and concurrent
HTTP acceptance pass locally. Browser and final current-head hosted qualification
remain release gates; the local browser is blocked by the environment's socket
restrictions. See [github-workflow-retries-v1.md](github-workflow-retries-v1.md)
and [GITHUB-WORKFLOW-RETRIES-DEPLOY.txt](GITHUB-WORKFLOW-RETRIES-DEPLOY.txt).

After verified Section 5 merge: Section 6 reviewed workflow retries; Section 7 PR
dependencies/conflicts; Section 8 project dashboard; Section 9 CI optimization;
Section 10 reviewed release/deployment management. These sections are separate
work and are not included in PR #1042.
