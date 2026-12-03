# Section 10 — Private release and deployment management

Release controls live in the user's GitHub Overview watch groups and their original
private Agent Chat cards. Main Admin retains only per-VP3-user connection status.
An administrator cannot impersonate an owner or inspect their release history.
Sharing, public Profile Agent delivery and participant access remain absent.

## Exact-source release contract

The existing Production Deploy Package workflow remains the complete Cloud ZIP
producer. `tools/github-release-manifest-v1.py` binds its existing rsync payload to
an exact Git tree and generates `VP3_RELEASE_MANIFEST.json`. No alternative build,
merge, workflow-dispatch, model, deployment engine or cron is introduced.

A committed `VP3_RELEASE_POLICY.json` selects the default branch, official producer,
required workflows/check names, package kind, required files and upgrade notes.
Review verifies the current merged revision, exact watched PR heads/merge ancestry,
complete paginated check/run discovery and the exact unexpired producer artifact.
Empty Actions collections fall back to current check details and direct run reads.
Missing, pending, skipped, cancelled, foreign, changed, duplicate or ambiguous
acceptance cannot become a pass. All discovered latest applicable workflows/checks
must succeed; required workflow/check names must be present. The resulting snapshot
is not a branch-rule certificate and grants no merge or deployment authority.

Prepare/recover downloads only the official artifact. A bounded HTTPS GitHub request
may follow one allowlisted signed-storage redirect without the account credential.
The verifier streams ZIP entries without extraction/execution, binds actual archive
SHA-256/length to provider metadata, verifies all manifest hashes/CRC/Git blobs and
the complete eligible Cloud source set, and rejects unsafe paths, links, missing
files, undeclared extras, forged self-consistent manifests and patch ZIPs.

Full Cloud source and native HomeServer portable/installer packages have distinct
contracts. A Cloud ZIP cannot certify a HomeServer installer. Native PE presence is
only a structural observation, never a signature or source-equivalence certificate.
This Cloud change does not modify Otro's producer or updater; without its committed
matching contract its packages stay unqualified here. Native signed installation
acceptance remains with HomeServer settings/updater.

## Durable private workflow

Explicit source review creates one request receipt. Replaying its request ID reads
that receipt. Preparation/recovery and package approval share the existing owner
credential/watch lease, rate pause and current owner/grant/source fences. A closed
client may recover the bounded completed operation through saved history without
a second download. Interrupted retained files are reverified; stale pending files
are removed under the new lease. An old worker cannot release a replacement lease
or overwrite cancellation. Evidence is encrypted; retained ZIPs have fixed digest
paths, restrictive permissions and web deny rules. Download requires the same current
owner/grant/private Chat and checks the retained bytes again. Long responses recheck
authority; withdrawal stops further delivery.

Package download approval is separate from deployment/rollback handoff approval.
Proposals retain exact commit, artifact digest, product, migration uncertainty and
prior handoff history. Approval opens native Hosting/HomeServer controls for target
selection and its existing authority/backup/migration/rollback gates. No live action
is executed here. Older packages remain historical evidence, never a claim that
they are the newest main. The default policy explicitly leaves database rollback
unverified.

An owner upload/extraction report is labelled `owner_reported`. Only an installation
administrator acting in their own private release scope may explicitly compare this
host's manifest and actual file hashes. The normal upgrade/setup path records a
manifest-bound receipt only after canonical migration success. Source match,
database-upgrade evidence, version mismatch and runtime health remain separate.
Legacy installs without a manifest remain unverified without breaking upgrade.

At most twenty nonexpired reviews per owner are retained for seven days. Existing
GitHub worker maintenance removes at most ten expired fixed-path payloads/receipts
per tick after a one-day grace period. Optional retention failures defer maintenance without
interrupting ordinary PR monitoring. Normal history reads perform no provider,
DDL, build, model or deployment work. Archive <=128MiB, expanded payload <=256MiB,
20,000 manifest files, <=64MiB/file; metadata discovery has hard page/read budgets.
These bounds fail closed instead of presenting partial discovery as complete.


Local checkpoint qualification also exercised the unmodified full production shell
step against feature source `48407e1b6fbb175c4635f5082f7cc91f0dc2257a` (tree
`eebcfec0d541bc907c4038421fb5913a8fdd91a1`). It generated a 19,380,603-byte ZIP;
all 3,652 declared source/generated files plus the manifest passed independent
ZipArchive verification (64,376,128 declared content bytes). This was a local
rehearsal of feature source, not an official merged-main production artifact or a
deployment. Final native counts on both SQLite and MariaDB: proof44, archive26,
transport22, receipts44, installation24. Actual release HTTP31, dashboard HTTP28
and CI-insights HTTP29 pass; upgrade223 and retained native source/watch/repair/
retry/dependency/dashboard/CI regressions pass. No local browser pass is claimed.

The final contention regression reproduces SQLite snapshot-upgrade failures on the
preceding implementation: competing CI analysis and deployment-handoff approval
returned an evidence-unavailable response. These writes now reuse the existing
GitHub watch account transaction, which acquires SQLite's native write reservation
before canonical reads and retains MySQL's owner row lock. Actual independent
HTTP sessions verify one CI collector plus cooldown and one exact handoff revision;
no assertion is relaxed. Release HTTP now covers 32 checks. The location regression
uses the saved server-accepted expiry, checking availability immediately before
expiry and withdrawal at the exact boundary. Fresh hosted qualification is required.

## Qualification and honest scores

| Software-verifiable item | Score | Evidence / outstanding qualification |
| --- | --- | --- |
| Exact merged revisions, included PRs and current acceptance | 10/10 service | 44 native proof checks, including missing/skip/foreign/changed evidence and empty-run-list recovery |
| Complete source manifest producer and archive integrity | 10/10 isolated service | 11 real Git/package producer cases, 26 actual ZipArchive checks and a full 3,653-file established-workflow rehearsal; hosted merged-main producer qualification still required |
| Credential-safe artifact delivery | 10/10 service | 22 transport-boundary checks, actual HTTP download SHA-256, no bearer on signed storage |
| Durable preparation, recovery, cancellation and leases | 10/10 service | 44 native receipt checks plus actual concurrent/closed-client HTTP acceptance |
| Ownership, permissions, private Chat and Admin boundary | 10/10 service | Native/HTTP denial and mid-stream races; existing dashboard/Admin regressions preserved |
| Database upgrade and installed-version mismatch | 10/10 service | 24 installation cases and 223 actual canonical upgrade-page modes; no automatic verification on reads |
| Private history, rollback information and separate handoff approval | 10/10 service | Source/digest-bound native and HTTP receipts; no deployment authority or database rollback claim |
| Cloud/HomeServer distinction | 10/10 boundary | Cloud-to-native relabel is rejected; native producer/signature/install qualification remains native and unclaimed |
| Desktop, keyboard, original Chat and 320px presentation | 7/10 pending | Production browser journey added; local Chromium blocked by Unix socket restriction. Hosted execution/screenshots must pass and be reviewed |
| Exact final-head release qualification | 7/10 pending | Supported PHP8.1/8.4 native MySQL+SQLite, all applicable current-head CI and eventual merged-main official package still required |

These are scoped service scores, not a claim that Section 10 is fully 10/10 or ready
to merge. Browser evidence and exact final-head acceptance remain blocking. Never
merge missing/pending/skipped/cancelled checks or merge into a prerequisite feature
branch. Sections 8 and 9 (PRs #1055/#1057) are confirmed merged. Section 10 targets main
and preserves released main `717bb5b1470fea272b627ee95065c7892b678ac9`, including
the phone-notification audit. Qualify this review’s own exact revision afresh;
no prerequisite feature branch may receive the merge. No deployment to vp3.me.

Validation commands are integrated into the existing consolidated Gmail/Reviewed
Sources/Images gate (native PHP8.1/8.4 with MySQL+SQLite, real ZipArchive, actual HTTP
and production browser journey). Retained release screenshots are mandatory at
1365 and 320 pixels, plus the original Chat at 320 pixels. There is no advisory
skip/continue-on-error path. Workflow inventory remains 26 active / 140 archived.

See `docs/GITHUB-RELEASE-MANAGEMENT-DEPLOY.txt` for installation/operation details.
GitHub protocol references: [Actions artifacts REST](https://docs.github.com/en/rest/actions/artifacts),
[artifact digest](https://github.com/actions/upload-artifact#outputs).
