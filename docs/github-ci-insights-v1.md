# Section 9 — CI performance and testing optimization

Section 9 adds **CI performance** to each permitted watch in the signed-in user's
private GitHub Overview. Opening a panel reads only an existing saved snapshot.
**Analyze current PR** explicitly collects bounded Actions metadata. It does not
rerun a job, modify workflows, call a model, inspect source or download logs.
Main Admin retains the separate VP3-user connection-status-only view. Sharing
has not been introduced.

## Measurements and limits

| Requested insight | Evidence and meaning |
| --- | --- |
| Workflow duration | Earliest measured job start to latest completion in a complete sampled attempt; labelled observed job span, with orchestration overhead outside that measure |
| Job and slow-suite timing | Completed job start/end plus the three slowest measured steps per retained job; unknown/invalid/reversed times remain unmeasured |
| Queue delay | Job creation to job start; may include dependencies and approval waits, so it is not a diagnosis of runner shortage |
| Recurring failures | Named job failures with exact workflow IDs, runs, attempts, heads, jobs and bounded failed-step names |
| Possible intermittent behavior | A unique named job changes failure to success across verified consecutive attempts of one run, workflow, head and runner-label set; never presented as proof of a flaky test |
| Retry effectiveness | Verified failed-then-passed, failed-again and inconclusive consecutive attempt pairs; different heads/workflows and ambiguous jobs do not establish a comparison |
| Repeated execution / redundant coverage | Same-workflow/head repeated-run candidates. Actual test-command coverage is explicitly uninspected; repeated names/runs never prove redundant tests |
| Runner usage | Sum of measured job runtime, measured/unmeasured counts and label-derived runner hints; no runner names or group identities retained |
| Estimated CI costs | Optional user-entered USD rate per measured job minute. Default cost is unknown. Illustrative estimate excludes billing rounding, multipliers, included usage, storage and unmeasured work; no verified charge or invoice claim |
| Historical performance | Chronological source-pinned attempt points per exact workflow ID, within the admitted PR/branch/fork sample; no fabricated whole-repository trend |

The collector admits at most four current watch run IDs, eight runs total, two
verified previous attempts and thirty jobs per attempt. It retains at most three
slow steps and three failed-step names per job. An individual API page is bounded
and all omissions are explicit. The collector uses at most 24 metadata requests;
repository verification adds one request, with a transport cap of 26 and a shared
16-second read budget. Token rotation uses the established credential path.
Snapshots are bounded to 300 KB before encryption, one per owner/watch.

Current run IDs come from the previously verified watch record. Workflow-specific history discovery covers up to two verified workflow IDs (with
repository history as a fallback). Discovery is only a bounded hint: run identity, attempt, workflow,
repository, head repository, branch and explicit PR association are independently
checked before collecting jobs. Push runs additionally require the exact watched
current head/branch, and do not establish old-head push history. An empty run-list
response does not discard verifiable current run IDs; that discovery limit is
shown. No full-check or branch-rule certification is inferred from this sample.

The PR's exact head/base and head-repository identity are checked before and after
collection. The controller also fences current owner session/account/participant,
repository policy, watch/control/evidence generation and the existing credential
lease before reads and durable publication. Same-owner concurrent requests share
that lease and a five-minute durable cooldown. Rate limits preserve the existing
credential-wide sibling-watch pause. Optional Actions 403/404 errors withhold CI
metadata while retaining ordinary repository monitoring access. A genuine token
401 uses the established reauthorization path.

## Recovery and privacy

- Snapshots are encrypted. They retain whitelisted run/job/step metadata only;
  raw logs, annotations, provider error bodies, credentials, runner names and
  runner-group identities are not retained.
- Read requests never install schema, create a snapshot, poll GitHub, invoke a
  model, start a worker or change the original Chat. A changed grant withholds
  saved CI details. A previous source revision remains explicitly historical.
- A bounded approved collection can finish after its HTTP client closes. Reopen
  the panel to recover the saved snapshot; do not redispatch another collector
  after an unknown acknowledgement. Expired leases report interruption rather
  than permanent active work. Missing storage requests Database Upgrade.
- JSON POST bodies, owner binding, CSRF, strict field/source allowlists, request
  budgets and private/no-store responses apply independently at the real endpoint.
  Backend reasons distinguish source/access changes, deferred reads, interrupted
  collection and unavailable evidence for diagnostics.
- Titles and names use text nodes, exact run/attempt links are reconstructed,
  and abort/generation guards fence delayed responses after access withdrawal,
  hidden-page navigation or source changes. Existing header/sidebar, Chat links
  and one content scroll region are preserved on phones.

Recommendations are fixed, evidence-triggered review suggestions: profile a slow
suite, investigate recurring/intermittent failures, inspect dependency/approval
waits, review safe dependency caching, or review repeated triggers and superseded
runs. They preserve consolidated workflow governance and meaningful security,
database, integration, browser, final-head and release acceptance. They confer
no retry, code publication, merge or deployment authority.

## Software-verifiable scoring

Target: **10/10 for every row**, with final hosted evidence required. Numeric
scores below are qualification checkpoints rather than production certification.

| Item | Current score | Evidence / remaining gate |
| --- | --- | --- |
| Owner isolation, current permission and Admin privacy | 10/10 | Native and actual HTTP cross-owner/admin/revocation tests |
| Exact source, repository, workflow and attempt admission | 10/10 | Native foreign/fork/head/attempt and source-drift coverage |
| Bounded discovery, omissions and truthful unknowns | 10/10 | Empty-list fallback, missing times, invalid dates, partial jobs and request budgets |
| Timing, runner usage, history and cost assumptions | 10/10 | Exact numeric fixtures, invalid pricing and observed-step/history assertions |
| Recurring failures and defensible retry comparisons | 10/10 | Same-head/environment comparison, changed identities, ambiguous/duplicate jobs |
| Safe suggestions and unchanged acceptance authority | 10/10 | Fixed suggestions, no writes/models/logs/source, explicit coverage/billing uncertainty |
| Durable recovery, concurrency and rate/cooldown handling | 10/10 | Independent HTTP sessions, closed-client completion, lease and credential-wide pause checks |
| Additive migration and optional failure isolation | 10/10 | Idempotent native schema, real Upgrade GET/POST, optional Actions denial preserves monitoring |
| Production desktop/320px and keyboard/privacy browser journey | 7/10 | Blocking hosted browser qualification and retained screenshot review remain |
| Exact-current-head supported PHP/native DB/full regression gate | 7/10 | Fresh hosted PHP 8.1/8.4 MySQL+SQLite, HTTP/browser and every applicable workflow remain |

Local qualification includes 63 native checks on SQLite and MariaDB, 29 actual HTTP checks, the 60-check dashboard
native and 28-check dashboard HTTP regressions, and the full 222-case Database
Upgrade journey. Local Chromium is unavailable because the environment forbids
its required Unix socket. That restriction is not a browser pass. The browser
journey and retained desktop/320px CI-report images are blocking under the existing
**Gmail, Reviewed Sources and Images** gate; no standalone workflow is added.

This branch is stacked on Section 8 PR #1055 while it waits for its own checks.
Never merge Section 9 into a feature branch. After the prerequisite sections are
merged, retarget to main, preserve concurrent work and qualify the exact resulting
head before marking ready or merging. Installed-host acceptance remains separate.

## Primary API references

- [Workflow runs and attempts](https://docs.github.com/en/rest/actions/workflow-runs)
- [Workflow jobs, timing and attempt-specific job lists](https://docs.github.com/en/rest/actions/workflow-jobs)
- [Actions billing and usage](https://docs.github.com/en/actions/concepts/billing-and-usage)

The metadata model was checked against the current public GitHub API shape.
These references do not establish a user's account pricing or billing entitlement.
