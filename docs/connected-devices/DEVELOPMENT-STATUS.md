## 2026-12-14 · Hardware Phase 5, registered products

Cloud candidate based on software a706e59a15fe including Phase 4, PR #1284.
Native main was e8f6d3d2bb95 at review. The two existing kits and native credentials
stay compatible. No native code or HomeServer release is included. [Registered
product guide](REGISTERED-PRODUCTS-V5.md) covers setup, tests and rollback.

The paid welcome mat test runs through registration, the authenticated simulator,
a Main Feed step, a private phone update, a pressure fault and replacement.
Local qualification includes 448 Store checks on SQLite, 105 device checks,
seven Python HTTPS cases and a Chromium walkthrough. Use Section 15 for hosted
MySQL and browser evidence. This candidate needs green hosted checks, merge
and verification of the resulting Production Deploy Package artifact
(`software-production-deploy`). Physical firmware and live provider delivery
remain unverified.

2026-12-02 guided connection continuation: My hardware now has a Connect & Check
Kit entry on each supported purchase. Five evidence-driven steps reuse the
existing pairing, report and private Chat APIs; both simulators exercise the
actual backend. Exact installation binding, independent freshness, fault/revoke
recovery, retained manual edits and a bounded private diagnostics download are
covered. Review also repaired ambiguous test retries so a lost response cannot
enqueue a second test behind an older acknowledgement. Local evidence: 53 focused
checks, 40 new browser checks plus retained connection25/ownership46, 105 device
and 99 ownership SQLite checks; zero browser errors and three responsive layouts.
The existing 26-workflow inventory is preserved. Per-section software target10/10
still requires the candidate's exact-head hosted qualification and reviewed merge.
Physical checks await the kits. See [scope and qualification](KIT-GUIDED-CONNECT-CHECK-V1.md).

2026-12-02 diagnostics continuation: Cloud #1046 is merged at
8fc9c52df63e87f815e336e4d7694e375b3fdd0d after 69 successful current-head
hosted jobs and nine verified scope skips, including Section 15 MySQL, verified
HTTPS interoperability and browser checks. Native #395 still awaits its hosted
qualification. A separate diagnostics candidate adds read-only HomeServer USB
readers for both bench SDKs, strict report provenance/link status and live overlays
on the existing Builder diagrams, bound to the selected purchased unit and exact
installation. Local evidence: 105 SQLite/MySQL service checks, six canonical
HTTPS scenarios, 15 native serial/recovery tests, three actual native-to-Cloud
HTTPS scenarios and 27 browser checks. Its hosted release gates remain pending;
physical acceptance awaits the kits. See [scope and score criteria](KIT-LIVE-DIAGNOSTICS-V1.md).

2026-12-02 kit connection slice: new per-installation Cloud pairing/session/
revocation service, typed component diagnostics, separate freshness, private Chat
acknowledgements, owner controls and two explicitly simulated profiles are
implemented locally. Python HTTPS simulation also reaches the actual PHP service
and database, including lost-response recovery. Local evidence: 90 SQLite and
90 MySQL checks, 25 Chromium checks and four actual HTTPS interoperability
scenarios. Hosted checks and merge status are recorded in
[Cloud #1046](https://github.com/davemt74-lang/software/pull/1046) and
[HomeServer #395](https://github.com/davemt74-lang/otro/pull/395). Existing board firmware is
still local-only; physical acceptance, media integration, signed updates,
protected device storage and per-kit Tracky federation remain open. Read
[the scoped implementation and evidence](KIT-CONNECTION-V1.md).

2026-12-02 final Audio Starter Close review: Otro #394 is merged at
1ae9eee48a2102395ce3c1536eeadcf8062cd369 after all 11 jobs in five workflows
passed. Three pre-fix cases reproduced a port opening or queued/prepared media
dispatch after GUI Close. The repaired worker latches Close immediately and
fences new media while preserving actual cancellation and terminal cleanup.
Final local evidence: 29 host, 20 package and six distribution tests; 125 actual
C assertions and 41 cross-language messages; retained 67 S31 tests. Windows/Linux
host checks, actual pinned ESP32 compilation and frozen Windows executable/GUI
and extracted-package checks pass. The replacement Windows archive was also
independently hash/CRC/inventory/image/source checked: 214 indexed files and 37
tracked source files, accounting explicitly for Windows CRLF conversion. Its
source tree matches merged native main, and all S31 paths remain unchanged.
Cloud PR #1040 records the final audit, 21 findings, section scores, both current
archives and dependency-ordered production gates. The full production software
10/10 target remains open: enrollment, kit credentials, media transport, signed
updates and authenticated per-kit telemetry require implementation. Physical
hardware acceptance and live deployment remain unverified.

2026-12-02 SDK audit continuation: final host cancellation repair Otro #393 is
merged at 6dd0713a96634d691275dc4add68238c9f1c980a after all 10 jobs in five
workflows passed. Cancel stays latched before/during HELLO and GUI port opening;
pending media cannot dispatch, uncertain writes never retry, and stale STATUS
cannot reconcile a later mutation. Independent requalification: 67/67 S31 Python
tests including real pyserial/PTY to compiled firmware, both actual C harnesses
under ASan/UBSan, and the final complete archive's hashes/CRC/inventory/images
and every archived source file. The package tree matches merged main exactly.
Final archive provenance and the reviewed manifest digest are recorded in
[the canonical audit](SDK-INTEGRATION-AUDIT-2026-12-01.md). Cloud audit closure
is tracked in PR #1040. The software production gaps and physical acceptance
below remain open; completion of local bench repairs does not close them.

2026-12-01 SDK audit continuation: recovered Cloud commit 2e063143 was validated
and published with an identical tree, then further verified defects were repaired.
Cloud #1039 is merged at 24d4b9065ed569c9a751ba5bf3307b586fececba after 49 successful
checks and 9 existing scope skips. Otro #390, #391 and #392 are merged; #391 adds
v0.3.1 safe display initialization, cancel-before-worker checks, the committed
component lock and a complete source-bound/verified package. #392 rejects typed
privacy/wire ambiguities and blocks missing declared privacy state. Local final
checks: 102 Cloud Tracky, retained 99/55/155/153 ownership/Builder/Store/payment,
60 S31 Python plus actual C sanitizers, native privacy/authority/audio/migrations,
and Audio Starter 125 native assertions/41 wire envelopes/24+20+6 host/package
checks. Original Audio Starter and new S31 archives were independently extracted,
CRC/hash/inventory/image/source checked. Physical acceptance remains unverified.
The full production software 10/10 target is NOT met: enrollment, credentials,
media gateway, protected signing/rollback and authenticated per-kit telemetry are
missing implementations. Final scores, source/check/archive evidence, transport
assessment and dependency-ordered build gates are in
[the canonical audit](SDK-INTEGRATION-AUDIT-2026-12-01.md).

2026-12-01 independent SDK audit: confirmed both starter SDKs remain local benches,
with production kit enrollment/media/permission/Tracky integration unimplemented.
Otro flash-offset PR #388 reviewed and merged at df795898f6769e75b06c57800d59fbb0f3d11ab2
(10 hosted jobs passed). S31 lifecycle/session repair merged in Otro PR #389 at
790b2eac4480b216c8e38ccebd29288e44c117e5 after 11 successful hosted jobs;
35 Python tests plus sanitizer-tested actual main.c/core paths pass locally,
with hardware doubles and no physical acceptance. Cloud fleet permission flags
used PHP truthiness: string "false" could become an allowed/current observation.
The repair enforces JSON booleans; Hardware Tracky now passes 100 SQLite checks
including 28 new malformed-boolean cases and current fleet-read boundaries.
Main fleet-health GET now avoids DDL, checks owner/plugin/native authorization,
qualifies stale observations and clears denied/failed browser refresh results.
Artifact integrity follow-up is in Otro PR #390 (49 local S31 tests). Existing ownership/Builder/Store/payment tests
pass 99/55/155/153. Hosted final revisions and outstanding gates are tracked in
[the detailed audit](SDK-INTEGRATION-AUDIT-2026-12-01.md). No full-system 10/10,
authenticated kit connectivity, deployed change or physical certification claimed.

# Living development status
2026-12-01: David selected Audio Starter for the first physical pilot and
authorized building/scoring the LyraT-Mini V1.2 bench package. Native work on
`feature/audio-starter-bench-v1` starts from Otro main
`ed3249d111f36ea1d7a7b4a4a57535930b4f0983`. The milestone is local onboard RAM
record/play/tone firmware, explicit Windows USB controls, checked flashing and
diagnostic reports. Its separate `vp3.audio-bench.v1` protocol does not implement
CD1, production pairing, a HomeServer spoken-agent transport or real kit telemetry.
[Native PR #386](https://github.com/davemt74-lang/otro/pull/386), initially
`59881b56e81bdc65c80c0b7612150aad88608d25`, carries actual compiled ESP32 images,
48 local host/package tests, 125 C controller/parser assertions and 41
cross-language wire checks. Its exact-revision workflow results govern the bounded software
score and merge state. Physical listening/installation acceptance remains
unverified and is never inferred from software tests or successful flashing.
See [scope, scoring, evidence gates and the next integration](AUDIO-STARTER-BENCH-V1.md).

2026-12-01: My hardware and Tracky integration implemented on
`feature/vp3-owned-hardware-tracky`, based on main
`c0cc14896556fa341564cdc1256351ebed257431`. David requested the purchase-to-installation
build and integration with the existing Cloud/HomeServer Tracky system.
Verified Store purchases register distinct kit/manufactured units and grouped
loose components. Owner receipt/setup/substitution records, frozen purchased
contents, independent saved builds, configuration history, and explicit existing
Tracky source associations share the current Chat/orb workspace. The new
`/tracky.php` entry opens My hardware. Automatic build creation checks the actual
component profile; changed compositions require reviewed linking.

Local acceptance: My hardware 99 and Tracky bridge 57 on SQLite/native MariaDB;
Store 155 and payment 153 on both engines; retained Builder 55; concurrent
registration/save retries and retained last-unit inventory race pass; 208 Upgrade
cases pass; My hardware browser 46, retained Store 90 and Builder 29 pass with
zero JavaScript errors and desktop/tablet/mobile evidence. The reviewed 26-workflow
inventory remains intact. Review repaired a backfill/cursor interaction and
prevented kit-ID-only configuration inference. Owner/plugin/session revocation
and native diagnostic withdrawal during reads suppress pending observations.

HomeServer Otro main `ed3249d111f36ea1d7a7b4a4a57535930b4f0983` was rechecked;
existing authenticated physical-context sync and local fleet diagnostics are
reused without a native runtime or installer change. These are HomeServer/site
observations, not authenticated embedded-kit telemetry. CD1 pairing, released
embedded SDK artifacts and physical kit acceptance remain unimplemented.
See [scope, authority and release boundaries](HARDWARE-OWNED-TRACKY-V1.md).
Hosted checks, PR/merge state and production deployment are separate from this
local evidence; the published PR is the authority for hosted results.

2026-12-01 merge approval: David approved publishing the completed VP3 Store and
merging after the hosted checks pass. [PR #1027](https://github.com/davemt74-lang/software/pull/1027)
integrates main `3493acaa0b46c82ecf69ef0dbb3e617675994ccf`, including the Canvas
editor and reviewed Chat source commands. Both the Store and source-command
runtimes survive the shared Chat entry-point reconciliation. The initial hosted
browser run exposed unread readiness-response bodies in Node 22; the probes now
drain both responses, with all 90 Store browser assertions retained. The pull
request and its final-revision checks are the authority for current publication
and merge status. This approval supersedes
the earlier publishing rejection; commercial and physical launch conditions
below remain unchanged, with production starter listings kept as drafts.

2026-12-01 catalog expansion: VP3 Store now has 13 researched canonical component
products and two itemized kit drafts, with quantities and manufacturer-included
relationships. The component editor supports structured specifications,
manufacturer/MPN, technical references and private dated supplier offers. Buyer
details expose canonical contents; checkout reviews bind component revisions and
order lines freeze identities, technical facts and quantities. Kits use explicit
prepacked-kit stock, independent of loose component stock. Preferred source
estimates are $53.41 audio and $129.92 screen/camera, excluding delivery/tax/tariff,
packaging and margin. DigiKey supplies eight of nine chargeable standard part
numbers; V25 is sourced directly from Voltaic. See [full product records and the
8.0/10 readiness rubric](HARDWARE-KIT-CATALOG-2026-12-01.md).
Local evidence: core 146 and payments 148 on SQLite/native MariaDB; native
last-unit concurrency passes; VP3 Store browser 90; retained Hardware Builds PHP
55/browser 29; seven missing store tables, two missing catalog columns and
fresh/completed Upgrade checks pass; navigation and 26-workflow consolidation
pass. Runtime research uses a guarded PHP seed; development JSON is excluded
from deployment, and anonymous HTTP probes confirm the seed does not disclose
procurement data. Supplier source prices never set retail prices or VP3 stock. Exact S31
supply, V25 revision/portable-power acceptance, retail prices/received stock,
hosted CI/deployment and the deployed payment acceptance remain open. All new
production seeds remain private drafts. Publication and merge are now approved
subject to passing hosted checks, as recorded above. Deployment remains separate.

2026-12-01: VP3 Store v1 implemented locally on `feature/vp3-hardware-store-v1`,
starting from main `4939477067c7e8ca84b9d9951643d4c90e19aacc` (initial store commit
`3f69018e9e39782d37d6038f421a42dcf7b3eff9`). The main VP3 ecommerce module includes
kits, manufactured products and accessories. Each Hardware Builder kit's **Buy
this kit** entry resolves the same published catalog listings and shared cart;
saved custom builds use quote review. Inventory, immutable commercial/build
snapshots, verified Stripe checkout, order administration and tracking are
implemented. See [scope and local acceptance evidence](HARDWARE-STORE-V1.md).
Scope score: local application acceptance is verified by the listed behavioral,
database and browser checks; hosted CI, deployment, real provider configuration
and physical acceptance remain unverified. The initial publishing request was
blocked; the later approval above authorizes a checked PR and merge. Launch still
requires actual prices/stock, shipping/tax/terms, Stripe configuration and a
deployed test-mode purchase. Starter listings remain drafts; firmware/SDK release,
installation and CD1 pairing remain separate work.
David's same-day big-picture clarification is recorded in the store document:
individual component products compose itemized kits, purchased hardware becomes
an owner hardware register, installation binds a real device, and the builder
then presents that installation's live log. Product-ID-based kit composition is
now implemented by the same-day catalog expansion above. The next lifecycle work
is the owner hardware register and installation/device binding; no owner
installation register or live device log is claimed in this change.

2026-11-30 integration: reconciled HB1 with merged main `56a14eb05da0e5cb5a4b33dd718418d8f7a4bf85` (Chat/Phone, Admin reporting and Agent Eyes recovery/gestures). The shared production Upgrade fixture retains both Hardware Builds and Phone TEST MODE readiness checks. Local combined evidence: 196 Upgrade cases, 55 Hardware Builds SQLite checks, 23 real-Chat browser cases and 27 Phone TEST MODE cases; the reviewed 26-workflow inventory passes. The integrated head still requires fresh hosted checks before merge.

2026-11-30: HB1 Hardware Builds implemented on `codex/vp3-hardware-builds-v1` from software `857fc4eb3d89f001739e0102867b4c58c1801239`, integrated with `849af882a465eb29e15df34cd250b18325221d5c`: private account-backed 3D kit canvas preserving Chat/orb, SDK service and custom/HomeServer requirements, configuration-bound manual install/update reports, additive schema and archive/restore. Local SQLite: 55 checks; real-Chat browser: 23 checks, including desktop/tablet/mobile. The existing Section 15 hardware gate includes MySQL and browser evidence; see the branch/PR checks for current results. HomeServer source reviewed at `ed3249d111f36ea1d7a7b4a4a57535930b4f0983`; no native execution changes needed for HB1. [Scope/evidence](HARDWARE-BUILDS-V1.md). Firmware and physical acceptance remain unverified; CD1 is still planned.

2026-11-25: CD0 architectural discovery complete for planning; not full security/runtime audit. CD1A ready for engineering verification; CD1B–L planned. No SDK implementation, migrations, simulator backend, gateway or physical firmware created by planning. No production tests executed. Historical audit baselines in CD0 report.
Next: recheck current main/open PRs, trace cross-file dependencies, settle shared contract location, define strict schemas and positive/negative fixtures. Then CD1B onward. Blockers: unresolved exact authority/announcement adapters, migration details, VPS config, physical hardware acceptance. No implementation scores assigned.
Every related PR updates this file with phase, exact commit/PR, evidence/test results, score by scope, blockers, decisions, artifacts and next action. Never claim completion from documentation or mockups.
