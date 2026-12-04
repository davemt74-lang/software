# Section 11: private Cloud/HomeServer release coordination

Section 11 pairs one approved Section 10 Cloud package with one official published
native HomeServer release. Plans belong to the same current owner, original private
Agent/Chat and watch group as the Cloud package. Main Admin retains per-user
connection status only. An Admin role cannot impersonate an owner; public/shared
Chats, participants and the public Profile Agent cannot read these plans.

The Cloud branch starts at Section 10 PR #1061 (`ce66ed86d197ef02df2c356d437ecef666551a85`).
Merge Cloud only after that prerequisite merges, retarget to main, preserve concurrent
merged work and qualify the exact resulting head. The companion Otro PR targets main.
No feature branch receives a merge. No live deployment is authorized here.

## Evidence and upgrade order

Both repositories commit a bounded `VP3_LINKED_RELEASE.json` contract. Compatibility
checks both products' inclusive protocol ranges; version strings cannot replace exact
source or binary identity. The baseline declares HTTPS relay, workspace sync and
release-coordination protocol 1. Protocol changes require reviewed native acceptance.
Canonical JSON policy hashing is identical in PHP and Python, independent of object
order or Windows line endings.

Cloud reuses Section 10's approved, complete, source-verified retained ZIP. Reviewing
and approving a plan rechecks its actual bytes. Current Cloud package markers are
labelled separately from an explicit comparison of actual installed files and the
canonical Database Upgrade receipt. Only a current installation administrator, in
their own private release scope, can request that filesystem comparison.

HomeServer reuses the existing Windows build, executable/installer acceptance,
restart journey and exact-tree merged-main certification. It embeds exact compiled
commit/tree/policy metadata before PyInstaller builds the existing executable.
The certified distribution's RELEASE.json binds those declarations to the actual
portable EXE SHA-256. Exact-tree certification reuse preserves the distinct compiled
commit and merged-main release commit. The native publisher can optionally attach
that bounded RELEASE.json alongside its existing portable/installer upload. Only
whitelisted public product fields are stored; legacy releases remain usable but
unverified for coordination. Native binaries are not copied into private Cloud
package storage; Cloud archive bounds remain unchanged.

The existing authenticated pairing/HTTPS heartbeat reports frozen compiled identity,
running binary digest and read-only native migration version. Reports must match an
existing published native binary/identity/contract. Missing, source/development,
unknown, stale or malformed reports remain unverified. A paired device report is
never remote attestation, a signature certificate or runtime-health proof.

The reviewer checks the final pair and every intermediate pair. It offers Cloud-first
or HomeServer-first only when declared compatibility is preserved; otherwise it
requires a bridge release. An unknown native schema blocks a native change; an ahead
schema blocks a direct downgrade. Completion requires the exact target schema,
never a guess based on a newer schema number.

Exact approval binds original scope, current grants, both release receipts, immutable
source/digests, reviewed observations, revision and pairing/device session. It grants
ordered handoffs to existing Hosting and HomeServer settings only. It never runs an
installer, updater, deployment, rollback, merge, Actions dispatch, provider writer or
model. A different source, step order or pairing requires renewed review. Database
migration, backup and rollback approval remain with the native controls.

## Durable observation and privacy

Review nonces recover one saved plan; concurrent approval is serialized by the
existing owner transaction and performs no update dispatch. At most ten nonexpired
plans per owner remain for up to seven days and never beyond their Cloud receipt.
Plan evidence is encrypted with the existing installation key. Reads make no provider
or model requests and no schema changes. Current user/grant/Chat/source and pairing
checks run before disclosure and again across the disclosure boundary. Changed
permissions, publication, original Chat or approved pairing withdraw private details.

The existing GitHub worker observes at most ten due plans per tick, without a logged-in
browser or a new cron. A stale heartbeat retains the last trusted baseline and waits
for a fresh observation. An unexpected exact release or verified protocol mismatch
holds the plan and posts one generic high-priority finding to its original private
Chat; the ordinary private notification route receives a generic Chat link. Optional
Chat/notification failures cannot discard the finding. Delivery receipts distinguish
Chat insertion, notification submission and failed delivery; they do not claim PWA
receipt. The worker removes at most twenty expired plans after a one-day grace period.
Optional coordination failures cannot interrupt ordinary PR monitoring.

Controls live inside the existing Cloud release card in GitHub Overview and the same
original private Chat. Scope/visibility changes abort requests and clear details;
delayed responses cannot restore withdrawn source. Desktop, keyboard and 320px
qualification uses the actual PHP shell and production JavaScript.

A contention regression reproduces the prior SQLite approval failure with two
independent HTTP sessions: one approval succeeded while the other could not upgrade
its read snapshot. Coordination writes now use the existing GitHub watch transaction
and its native SQLite write reservation before canonical reads; MySQL keeps its
owner row lock. Both approvals recover the same single durable approval under the
same forced contention. All 30 actual HTTP checks and 37 SQLite coordination checks
pass locally; fresh final-head hosted and screenshot qualification remains blocking.

## Qualification and scores

| Software-verifiable item | Current score | Evidence / remaining gate |
| --- | --- | --- |
| Strict two-sided contracts and safe intermediate order | 10/10 service | Native PHP order cases, canonical Python parity, bridge and unknown handling |
| Exact approved Cloud source and published native binary | 10/10 service | Real retained ZIP rehash, source/tree/binary evidence and public projection rejection cases |
| Private owner/Chat/Admin/source and pairing authority | 10/10 service | Native and actual HTTP denial, revoked access and mid-projection pairing race |
| Separate approval, idempotence and recovery | 10/10 service | Actual concurrent HTTP sessions and closed-client recovery; no update dispatch |
| Ordered observations, migration uncertainty and drift | 10/10 service | Exact sequential targets, wrong step order, ahead/unknown schema, stale recovery and alert-failure persistence |
| SQLite/MariaDB and canonical upgrade | 10/10 service | 37 coordination and 21 evidence checks on SQLite/MariaDB; 225 canonical upgrade cases |
| Native metadata production and HTTPS transport | 10/10 isolated service | 24 identity/schema, 14 real Git producer and 6 actual exchange checks; existing pairing/reconnect regressions |
| Compiled Windows binary and restart | 7/10 pending | Existing Windows build now requires actual embedded identity/binary/schema report before and after restart; hosted evidence is blocking |
| Desktop/keyboard/original Chat/320px | 7/10 pending | Production browser journey and mandatory retained screenshots; local Chromium is blocked by Unix-socket restrictions |
| Exact current-head release qualification | 7/10 pending | All applicable final-head Cloud and native workflows, prerequisites and official merged-main artifact remain blocking |

Service scores are scoped to verified local behavior. Section 11 is not yet fully
10/10 or ready to merge. Missing, pending, skipped, cancelled, stale or undiscovered
CI is never a pass. Final Windows/browser evidence must run and be reviewed.

Cloud qualification is added to the existing Gmail/Reviewed Sources/Images gate,
including PHP 8.1/8.4 with MySQL and SQLite, real HTTP, browser and upgrade tests.
Required retained screenshots are linked-plan-1365.png, linked-plan-320.png and
linked-original-chat-320.png under artifacts/chat-source-commands/github-coordination.
No new Cloud workflow, browser skip or acceptance weakening is introduced.

See `docs/GITHUB-RELEASE-COORDINATION-DEPLOY.txt` for installation and operation.
