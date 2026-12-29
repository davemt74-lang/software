# Music listening development status

## Current state

[Phase 8 and 8A · Interactive editions](VP3-MUSIC-PHASE-8.md) adds protected
extras, private bundles, optional upgrades, signed issues, recording history
and a private cue trial. No public certification, wallet or production sale.
Clean Windows 11 and physical iPhone checks remain open.

[Phase 7 · Independent recovery](VP3-MUSIC-PHASE-7.md) adds a Windows x64
development installer, a retained decoder, signed trust history, practice
restores and assisted test replacements. Production sales remain disabled.
Windows 11 hardware and phone qualification are still open.

[Phase 6 · Personal Music](VP3-MUSIC-PHASE-6.md) adds separate local libraries,
explicit device unlock, Companion Files routing, recoverable test assignments
and a scoped offline launcher on the development branches. Phone pairing is
unchanged. Physical iPhone, Android and USB qualification remains open.

[Phase 5 · Private playback](VP3-PLAYER-PHASE-5.md) adds shared tabbed
listening, authenticated on-demand playback and a standalone offline player.
Physical iPhone checks remain open. Production sales stay disabled.

[Phase 4 · Private distribution](VP3-DISTRIBUTION-PHASE-4.md) adds test orders,
individual guest delivery and recovery, USB and QR runs, handoffs, counters
and refund handling on both development branches. Both sites use one private
test issuer. Production sales and live signing remain disabled.

[Phase 3 · VP3 Builder](VP3-BUILDER-PHASE-3.md) adds private test editions,
source checks and standalone offline review on both development branches.
Sales, manufacturing and production signing stay disabled.

[Phase 2 · VP3M 1.0](VP3M-PHASE-2.md) adds the paired reader, approved
audio preparation, test-only factory packaging and cross-reader checks.
The practice studio recognizes protected files and preserves them for
the dedicated reader. Production sales and license issuance stay off.

The [Phase 1 ownership agreement](VP3-OWNERSHIP-PHASE-1.md) covers both
VP3 and Stoneward. Practice profiles and authenticated status checks are
available. Sales, manufacturing and paid issuance remain disabled. Run the
paired regression suite there before changing either ownership policy.

The OB1 leadership development candidate uses scoped album metadata and aggregate
sessions. The comparison ends at the previous UTC midnight with one full day
for settlement. Keyset progress can cross that cutoff, while counts and sales
pages stay tied to one period and one authorized grant. Stoneward waits for
Cloud to advertise `album_pages` before sending its archive digest and explicit
omissions. Upgrade Cloud first. A mismatched or incomplete page cannot establish
a sales change. The two applications continue to support earlier album reports.

The paired controller tests in `tests/agent-stoneward-leadership-v1.php` and
`tests/stoneward-leadership-v1.php` exercise current Media proof, ordinary
specialist work, album routing, permission loss, retry and closure. Stoneward's
`tests/vp3-album-pages-v1.php --emit-pages` supplies synthetic rotation pages
for the second test's `--pages` input. Live supplier and host behavior require
separate confirmation.

The catalog sync development build maps Stoneward releases, track order, direct
song art and inherited album covers into the native VP3 catalog. See the
[paired deployment instructions](../VP3-HOSTED-PLAYBACK.txt). Upgrade Cloud
first. The paired fixture uses 43 synthetic recordings and tests the private
activity card, reviewed catalog updates, and playback without local audio.
Live artist acceptance is still pending.

The hosted-streaming development build requires Database Upgrade on VP3 Cloud before
the Stoneward update. Use the paired builds together. See
[hosted playback](../../docs/VP3-HOSTED-PLAYBACK.txt) for activation, tests, recovery
and private Media & Entertainment activity. Local audio files are retained.

VP3 Connect 2.0 updates the artist approval flow on Cloud `789f8521b02f` and
Stoneward `ac2be586328a`. Install Cloud first, run Database Upgrade and confirm
`connection_v2_ready` in discovery. This adds request and binding tables and
keeps existing registrations. Install both halves before starting a new request.
Standard lets a manager approve an installation without an inbound site request.
[Enhanced security](CONNECT-DOMAIN.md) verifies the domain during approval and
at renewal. Existing verified sites require independent proof when reconnecting.
Public artist details, campaign grants, the edition pilot and verified-domain
attribution require that proof. Song publishing always requires an explicit grant.
Personal listening and playback permissions remain independent.

Local checks use separate SQLite and MariaDB databases, real PHP controllers,
browser fixtures and controlled DNS and HTTPS responses. Live acceptance still
requires a new sign-in from the hosted Stoneward admin. Keep the old pairing
endpoint available for older clients.

The latest open YouTube check-in in private Chat reads the owner's eligible VP3 playback history on demand.
An owner can remember, edit or forget a viewing interest independently of playback recording. Continue watching
uses the saved position. Suggestions use unplayed results from the same searches, with a visible reason or
a search the owner can review. No video starts or provider search runs automatically. No new tables are required.

[Music folder uploads](SONG-INTAKE-RECOVERY.md#automatic-music-folder-uploads) use an opt-in Windows task and
the existing Cloud intake and draft catalog. Run Database Upgrade once. Artist Soundbase now shares the
member header and navigation, with a light history view. Listening permissions and Studio audio policy are unchanged.

[Named mix versions](STEM-INSPECTION.md#phase-12--named-mix-versions) turns open notes into a private version of a song.
The artist can audition coordinated automation, request blind feedback on several passages, apply one undo group
and measure the complete mix. Run Database Upgrade to add the version and passage tables. No HomeServer change is required.

[Private mix revisions](STEM-INSPECTION.md#phase-11--private-mix-revisions) connects artist and phone notes to a specific passage. The owner can audition a level or pan adjustment, recover a checkpoint, request a private two-way comparison and explicitly teach a kept move for this song. Run Database Upgrade before opening Revisions. Phase 10 three-way reviews remain available.

[Private mix review and mastering](STEM-INSPECTION.md#phase-10--private-mix-review-and-mastering)
builds on Adaptive Production. The artist can plan a full recording, compare a local reference,
simulate playback environments, share three versions with a specific approved phone, learn from
private preferences and check a separate WAV before approval. Run Database Upgrade for the review
and temporary audio tables. Learning stays inside VP3 and Astra listening remains off by default.

[Adaptive Production](STEM-INSPECTION.md#phase-9--adaptive-production) ranks measured findings and supports
owner-approved EQ, compression, vocal space, pan and level previews. Artists can compare the original,
standard and personalized treatment blind or labeled and review saved revisions. VP3 reuses My Soundbase
controls and suspends a treatment after three consecutive eligible standard wins. Music Brain shows
aggregate paired preferences. The existing inspection tables are sufficient. AI Listening stays off by default.

[My Soundbase](STEM-INSPECTION.md#phase-8--my-soundbase) brings together the artist's passages, WAV references, inspections,
comparisons and active preferences. Studio explains the choices behind suggestions. Admin Music Brain
compares aggregate outcomes. Run Database Upgrade to add the reference pause table.

In the Stem Editor, the artist owner can export a saved [song inspection](STEM-INSPECTION.md#phase-7--export-and-verify)
as a summary or a private production record and check the original JSON against a VP3 receipt.
The existing inspection tables hold Phase 7 receipts. This leaves AI Listening off by default.
The storage and browser acceptance suites cover scope isolation, redaction, mobile downloads,
offline printing, modified bytes and deletion.

The companion media remote lets an owner enable control on one active Chat
player. An approved phone with private Agent access can see the title and
artwork, play or pause, seek and advance an existing queue. The desktop
player continues to own the audio, video and listening receipts. Up next mirrors
the order from the Player, Music Chat or a YouTube playlist. The phone can
search the owner’s VP3 Music catalog and choose Play next or Add to end
during Player or Music Chat playback. Music Chat keeps mixed-source selections
in the current queue through the existing playback and session adapters. The two
companion browser suites cover native music and the YouTube player adapter.

Production Desk v1 adds read-only music and playlist references through the
canonical catalog readers and native Player links. Playlist sharing does not
publish private tracks or create listening receipts. Its focused acceptance and
release qualification are recorded in [the desk contract](../production-desk-v1.md)
and the implementation PR.

Shared footer media navigation is implemented in the active candidate. An
already opened YouTube video retains its native playback identity, actual
playhead and paused state through page loads, with fresh source authorization.
MC4A saved-session cards remain quiet. See [footer media](../footer-media-continuity-v1.md)
for named acceptance criteria, source boundaries and release qualification.
The minimized-playback follow-up keeps an already active YouTube iframe running
and exposes native Play/Pause in its compact header. Expanding does not resume
an explicitly paused video. Its focused browser and current-head release
qualification belong to the follow-up implementation PR.

The Admin dashboard now has an audience music/listening summary using the
existing authorized ML3A platform reader. It shows retained qualified listens,
accepted playback duration, starts/completions, source totals and five leading
workspaces, with a direct link to the complete platform report. Known test and
preview traffic is excluded; unavailable sources/permissions do not become zero
counts. The focused 22-check service suite covers both sources, read-only reads,
revocation, private-field exclusion and partial/unavailable coverage. Release
and live-host verification belong to the implementation PR.

**An explicit YouTube search routing repair is implemented in the recovery
candidate [PR #1002](https://github.com/davemt74-lang/software/pull/1002).** General
YouTube searches bypass MC1's exact song selection and music-category filter;
ordinary song/count/playlist requests retain both sources. The
[MC1 compatibility note](MC1-MUSIC-CHAT.md#explicit-youtube-search-regression)
records the reported Grateful Dead queries, local regression coverage and the
remaining hosted-provider acceptance. This candidate is not a merged release.

**Artist and album discovery is implemented in [PR #1001](https://github.com/davemt74-lang/software/pull/1001), which owns its fresh release qualification.**
Its [contract](ARTIST-ALBUM-DISCOVERY.md) connects exact current Chat songs to
native artists, published albums/recordings and existing sourced research. Public
profile links reach exact targets beyond the earlier initial caps. Explicit
playback uses the existing Player; browsing is read-only, and follow-up text
requires Send. Native and YouTube identities remain distinct. The complete
research-reader actions are included in this source. The durable
[PR #988 checkpoint](https://github.com/davemt74-lang/software/pull/988) records
earlier integrated service/API results of 215/1,439 on each PHP 8.1/8.4 runtime.
The earlier browser journeys recorded 503 checks and 32 images per engine;
their original 64 images, capture manifest bytes and local logs were not recovered
after the execution interruption. Prior integrated local browser attempts stopped
at startup. Fresh ordinary CI must supply exact-source service/API/native/browser
results and new paired images. The Discovery implementation PR owns its final
current-base candidate, actual-main checks and untouched full Cloud ZIP gates;
[Intake PR #988](https://github.com/davemt74-lang/software/pull/988) owns the
predecessor release records.

The separately reviewed native keyboard journey adds 32 assertions to the retained
503-check baseline, for an expected 535 checks and 32 images per engine. It covers
focus, Escape/Back, draft-preserving actions and fresh authority checks. These
expected counts require the final hosted run; they are not a current browser pass.

These status notes are reconstructed from the published source and durable PR
records. They do not claim recovery of the lost unpublished integration commit or
its local artifacts. At reconstructed checkpoint `ecb99218`, the Discovery
capture-source comparison preserved 23 files and explicitly changed the SM1
permission helper and its fixture import. Later current-main integration,
including native Profile replies, is reconciled separately against the final
exact 25-file source manifest.

**Song intake and project recovery is merged in
[PR #988](https://github.com/davemt74-lang/software/pull/988) at `f84a6f65be9daf83fa8c457be52c57e99db36f69`.** The
[intake contract](SONG-INTAKE-RECOVERY.md) covers explicit master/artwork/project
associations, unpublished canonical drafts, read-only reload, content-verified
Resume and durable completion receipts. Actual multipart HTTP and native process
interruption tests exercise real lock waits, current authority and reference-safe
cleanup. The paired browser gate now includes native keyboard traversal, focus
containment and cancellation. The final candidate passed all 22 applicable
workflows, with 68 successful jobs and four declared conditional skips; its exact
merged tree was verified. The PR records retained failures, actual-main CI and
the original full Cloud ZIP qualification before assigning the released score.
Artist and album discovery follows the qualified intake release and completes
the broader Media reader actions.

**Catalog metadata review is released at 10/10** in
[PR #983](https://github.com/davemt74-lang/software/pull/983), merge
`61fcf370b38066e688689377d5147fe526503a1e`. All 22 final candidate workflows
passed (65 successful jobs and four conditional skips), followed by all 21
actual-main workflows (62 successful jobs and four conditional skips). Exact
checkout/tree evidence and all 36 final candidate browser images were reviewed.
The untouched official full Cloud ZIP matches all 3,349 included source files
and all 105 generated manifest fields; SHA-256
`596ba956cf3a76c80402efdf309c8d7baaab6791c08cf4ec79cb7906b796712c`.
Its [contract](CATALOG-METADATA-REVIEW.md) owns bounded findings, exact editor
fields, complete shared contributor previews, atomic reviewed changes and durable
receipt recovery. The broader release also corrects a race between explicit Play
and background history and stale cleanup of pending browser actions. Earlier failed
candidates and their evidence limits remain recorded in the PR.

**Artist performance is released at 10/10** in
[PR #980](https://github.com/davemt74-lang/software/pull/980), merge
`009e3e41cfe99ec3178d86470c30de7e2887b0e8`. All 22 candidate workflows passed
(64 successful jobs and four conditional skips), followed by all 21 actual-main
workflows (61 successful jobs and four conditional skips), with exact software
checkout and merged-tree proof. All 30 final candidate screenshots were reviewed.
The untouched official full Cloud ZIP matches all 3,344 source files and its
102-field manifest; SHA-256
`e5aed1700e243dc09f15be4e3d7f41cc832adad40c2a24a9dfb7251cff2615a4`.
The release also fixes missing saved-session, research and performance upgrade
readiness checks. Catalog and intake extend the same real-schema regression.

**Media research and follow-through is merged in
[PR #978](https://github.com/davemt74-lang/software/pull/978)** as
`d87dc9578badf427ee1433f197b7a5d7f8ad06fa`. The final candidate passed all 21
applicable workflows (60 successful jobs and three justified conditional skips),
exact source-checkout qualification and review of all 16 Chromium/WebKit screenshots.
The actual merge preserves the tested tree. Its original full Cloud ZIP matches
3,324 source files and the generated manifest. The original merge's cancelled
Home workflow remains historical unqualified evidence. The later `009e3e41`
release qualifies the complete current Media core and corrected readiness, with
its actual Media workflow and all other applicable main gates passing. Completion
of the broader Ask a follow-up, Show videos and Explore artist reader actions
remains part of Section 5's exact release qualification. The [contract](MEDIA-RESEARCH-FOLLOWTHROUGH.md)
owns exact ready results, captured research rediscovery, sourced briefs, separate
bookmarks and timed reminders. PR #978 records the final release qualification.
MC4B queue refinement remains on hold.

**MC4A saved listening sessions is released.**
[PR #972](https://github.com/davemt74-lang/software/pull/972) merged as
`841a485557decde13153289142c59f7a87fe1b7e`. Its ten criteria passed with
21 successful final candidate workflows (58 successful jobs and four justified
conditional skips), 20 actual-main workflows (55 successful jobs and four
justified conditional skips), exact checkout/tree proof, final visual review and
the untouched full Cloud ZIP verified. The [MC4A contract](MC4A-MUSIC-SESSIONS.md)
retains the behavior and evidence boundaries. No live host migration or
physical-device certification was claimed.

**MC3 preferences, suggestions and shared Agent context is released.**
[PR #968](https://github.com/davemt74-lang/software/pull/968) merged as
`ffe4ec312d941e669f8dc321b71b10bfbc0c66df`. Its ten criteria passed, with
21 successful PR workflows (56 successful jobs and four justified conditional
skips), 20 successful actual-main workflows (53 successful jobs and four
justified conditional skips), exact tested-tree verification and the untouched
full Cloud ZIP qualified. [The MC3 contract](MC3-MUSIC-PREFERENCES.md) retains
its evidence and privacy boundaries. No live host migration or physical-device
certification was claimed by those automated gates.

**MC2 personal history and Agent recall is implemented in [PR #962](https://github.com/davemt74-lang/software/pull/962).** The user approved it after MC1 completed in [PR #957](https://github.com/davemt74-lang/software/pull/957), merged as ab313e01beae3433fcc9e27dd1f239df33801335 with all 21 applicable PR and 20 main workflows green, exact merged-tree verification, and a fully verified official Cloud ZIP. MC2 starts from main 8f39d8e2c31620567b8fe68c0a0a97157c92eb60, including Phone/Inbox, Canvas editor and fixture follow-ups. [The MC2 implementation contract](MC2-MUSIC-HISTORY.md) defines its shared retained-history reader, exact selection actions, coverage/authority limits and ten acceptance criteria. PR #962 owns the exact candidate, final score, workflow results, merged source and official Cloud ZIP. Code written or local fixtures passing alone do not complete that qualification.

**MC1 music Chat and private playlists builds on the released ML3A totals.** [PR #957](https://github.com/davemt74-lang/software/pull/957) is the authoritative implementation and release record for MC1. VP3 [PR #951](https://github.com/davemt74-lang/software/pull/951) merged all-time listening totals as `98cccd1e8a56a182a19e8007601915757840889a`. All 16 applicable final candidate workflows and all 16 post-merge workflows passed, and its full Cloud archive was verified against the merged source and manifest. Stoneward remains compatible at v1.3.333; this follow-up requires no Stoneward code update.

MC1 starts from refreshed VP3 main `bd8a62229164f03d13966a3fef0496ab7395fa40` (including Canvas recovery/editor PR #954). It makes the Media/Entertainment specialist's two audio sources explicit: VP3 and YouTube. One song means one result across both; explicit multiple-song counts and source restrictions are respected. Playlist creation writes a durable owner-private, source-tagged list, while coordinated playback uses the existing native and visible YouTube players and their existing receipts. [The MC1 contract](MC1-MUSIC-CHAT.md) owns behavior, the ten scored criteria and evidence limits. [Its deployment note](../MUSIC-CHAT-DEPLOY.txt) records the additive schema upgrade. Exact candidate, CI, merge and full archive evidence belong to the implementation PR. Implementation in progress is not a passed release gate.

MC2 delivered searchable two-source personal listening history. MC3 delivered explicit preferences, bounded suggestions and shared Agent context. MC4A adds durable listening-session continuity to the existing coordinated player. MC1 does not extend history retention or activate financial policy. No live host deployment, production migration, physical-device acceptance or actual Google account test is claimed by isolated fixtures.

## Earlier reporting releases

**ML3 released Music Workspace reporting and page attribution.** VP3 [PR #948](https://github.com/davemt74-lang/software/pull/948) merged as `aae15539187a8226463b41f9a02e0da67b99cc59`, paired with Stoneward [PR #391](https://github.com/davemt74-lang/stoneward/pull/391), v1.3.333 at `a15a0505627a18e0ead2310c9ac3915b044711d6`. All applicable final candidate and post-merge checks passed for both. The full archives were checked against every included source file and generated manifest. The Cloud ZIP SHA-256 was `3ff9a59abca019f77d2dc113515111f0542b58788621f0c5515fca04d7ed0fdd`; the Stoneward deployment ZIP SHA-256 was `d9f419aa758c5aec7523fb8fc85e0ba3f7d41a4cef774245250170c73cbf6aa8`. These are ML3 artifacts, not MC1 or the lifetime-totals release.

ML3A starts from VP3 `2c721f7b92a01f3a83c3123b2afd7dfa9908bfa6`. It adds all retained measured totals per canonical song/workspace and a platform report guarded by current `listening.view`, without date-window/session-materialization limits or new mutable counters. [The implementation contract](ML3A-LIFETIME-TOTALS.md) defines its ten scored requirements, exact history/authority semantics and remaining release evidence. The [packaged deployment note](../MUSIC-LISTENING-TOTALS-DEPLOY.txt) explains prerequisites and rollout. Stoneward's existing measured sessions need no client update. No live host, production migration or financial activation is part of this reporting follow-up.

The first ML3A candidate integrated main `cdb2dbaca42c6aa53b7b3a08c60e5232608b7bca` (#950 paired AGENT/private Canvas delivery), preserving both phone package additions and the new totals manifest/files. Local SQLite service acceptance passed 182 checks, production permission helpers passed 18 checks, and the real PHP/SQLite totals HTTP suite passed 77 checks. Existing dated analytics service/HTTP and metadata checks also passed. These early results are historical; [PR #951](https://github.com/davemt74-lang/software/pull/951) owns the final native MySQL, Chromium/WebKit, complete candidate/post-merge CI and archive qualification.

The following paragraphs preserve the earlier phase history and evidence boundaries.

**ML2C is complete; ML3 reporting and public-page attribution are implemented, with release qualification recorded in their implementation PRs.** Stoneward [PR #390](https://github.com/davemt74-lang/stoneward/pull/390) merged v1.3.332 as `d4844b48cb36bcbbbd3f6c6061c80891d3e28930`. All 24 applicable PR workflows and 18 post-merge workflows passed. The exact merged source and full deployment ZIP were verified; the published ZIP SHA-256 is `34b6d6d94633bb62b0e2abaf545d0fca72bf6a7e8a3189ee758884d98063c640`. Its accepted VP3 counterpart is `41603520b24c3ac6146dca5cb7310d04a8a3de9e` following provider #939 and release-validation #945. The [release](https://github.com/davemt74-lang/stoneward/releases/tag/stonefellow-v1.3.332-d4844b48) contains the source update; no actual artist host was deployed.

The ML3 work starts from VP3 `ea69a419f4878b02170769bc440cb2f26b004799` and that Stoneward release. It supplies a workspace-authorized read-only reporting service and responsive dashboard, with explicit native/provider/legacy coverage, session-start cohort/timezone meaning, safe source breakdowns and separate service usage. It extends only recognized public Stoneward page forms while preserving old-client/provider fallback and in-flight receipts. [ML3 implementation](ML3-IMPLEMENTATION.md) owns those definitions and scored acceptance requirements. Its implementation PRs own the current candidate/test/merge/package evidence. ML2D still requires actual hosts and physical phones.

The paragraphs below retain the earlier phase history and its evidence boundaries.

**ML0, ML1, ML2A and the ML2B provider are merged; ML2B release qualification is tracked in its implementation PR.** The user approved the prior builds and requested continued development on 2026-11-26. Planning PR [#925](https://github.com/davemt74-lang/software/pull/925) merged as `3ec69d03031e859f9cf155d1ad64cd9f16d5b631`. Catalog/metadata PR [#930](https://github.com/davemt74-lang/software/pull/930) merged as `b554101b6ad9d66f497416244e18f745c7489510`. Native listening PR [#936](https://github.com/davemt74-lang/software/pull/936) merged as `55045785c4fb9f4e85926275ff54d31f062b116f`. Its final candidate had 19 successful workflows, 49 successful jobs and four expected conditional skips; its merge tree matched the fully tested candidate. Post-merge Music and exact source/package verification passed. No production migration or live deployment was performed.

ML2B starts from refreshed main `180743e41ad40c249af6d27c64e0a7ba9cc932cf`, including the subsequent Brainstorming/call-review changes. It adds Sites & streaming management, verified site registrations, hash-only scoped credentials, explicit selected public catalog/manifest, cookie-independent visitor sessions, immutable audio snapshots/range delivery, renewal and event receipts, anonymous safe page attribution, current revocation, separate byte usage and additive schema/reporting. [ML2B implementation](ML2B-IMPLEMENTATION.md) owns its actual contract, engineering decisions and release limits. [Implementation PR #939](https://github.com/davemt74-lang/software/pull/939) records the exact release candidate, current CI/browser results, actual merge and source-verified Cloud package; earlier snapshots do not substitute for that final gate.

Before ML2B release, main advanced to `98fda3927659560050b3a7e279ffae6b314c2e0c` with Operator question preparation in PR #940. ML2B integrates that release, retaining its phone behavior and required package file alongside all provider code. The earlier ML2B candidate `553b1e682c379e052dc1351c128be7ded317c8c6` passed 18 workflows, 48 jobs and four expected conditional skips against base `180743e4`; that is historical evidence, not the refreshed integration gate. PR #939 records the combined candidate's checks and actual release.

ML2B merged in #939 as `64658b9c78f17467a0238d5304e5a4fb50dfd53b`, including the intervening Gmail preferences work. Its actual Music workflow passed real SQLite/native MySQL, 256 provider HTTP checks, 68 provider browser checks, the publication race and the existing metadata/native-player regressions. The full release remained held after shared browser fixtures exposed an inconsistent simulated assessment outcome and a calendar event expiring at UTC midnight between desktop and mobile cases. Both failed attempts remain part of the release record; a separate passing exact-commit run does not erase them.

The release-validation follow-up starts from `e89317d13d3e4afa1f1b0d173846ce24db3493ea`, which also contains Operator call follow-through (#943). All provider runtime files are preserved. The fixture corrections retain a completed assessment outcome across health reads, exercise a valid all-day event before/after midnight and at expiry, and keep real-time phone test calls inside a valid saved calling window while still checking actual boundary rejection. Application authority, expiry, scheduling and listening rules are unchanged. The implementation PR owns the corrected candidate's complete CI result and the final source-verified archive; an earlier archive is not the final release gate.

Earlier ML1 integration was refreshed against main `5dc2767bcf1edc6be3704182b87da1c39b740fd9` (Operator conversation mode, PR #928). Its new phone participation test exposed a fixture clock crossing a second boundary between call creation and the signed answered receipt. The fixture now uses the persisted receipt clock and includes an explicit earlier-clock case; production freshness checks are unchanged.

ML1 was then refreshed against main `3a30e377ae60ec01c5bd2df772a3d0a6357fdd53` as candidate `7dc3944b67ad25d46be4168c6d3f1132b0a61cd7`. The combined Music gate passed real SQLite/API, MySQL and 47 desktop/phone-sized editor checks. Its full repository gate and merge state remain in PR #930.

The release candidate was refreshed again as `9935d4cc129907c01be5536b644b0a3e3b04868c` against main `ff85f94c4f12c41d6bee89f488d4b081a5e83754`, incorporating paired-phone recovery and Operator session controls. The new Operator fixture already contains the earlier receipt-clock correction; its newer duration argument and clock assertions are preserved together. ML2A is based on this combined foundation. The exact refreshed candidate checks supersede earlier-base evidence for release decisions.

ML1's final candidate passed all 19 applicable workflows: 49 successful jobs and four expected changed-path skips, with no failed, cancelled or nonterminal jobs. Its Music gate passed SQLite, actual HTTP uploads/repair, native MySQL and 47 desktop/phone browser checks. Main then included Gmail owner phone calls (`b1f6d455`); the clean integration preserved all nonoverlapping files and both additions to the sole shared `upgrade.php`. The actual ML1 merge tree `cf07a839efda7499fd2e6e89d81b97a3a8b4d94f` matches that reviewed integration. The earlier-base CI and subsequent integration review are distinct evidence.

ML1 introduces one catalog/metadata save contract for main Add Track and both library editors, structured song credits and identifiers, private notes, stable recording/work/file identities, reusable parties, revision conflicts, request receipts, safe archive/restore and additive migration. `/music-workspace.php` links directly to song creation and metadata editing. The existing audio repair path also records canonical asset versions.

See [ML1 implementation and rollout](ML1-IMPLEMENTATION.md) for exact behavior, tests and operational requirements. No production database migration or live application deployment has been performed by this development task. There is no new listening dashboard, active royalty rate, payout or completed Stoneward streaming integration in ML1.

ML2A replaces the shared native player's unacknowledged deltas with stable play/event identities, frozen retries, strict event sequences, atomic receipts, account/cookie binding and bounded timing. It preserves existing personal history and accepted Agent media offers. Safe native source routes, explicit catalog/asset snapshot quality, unknown completion denominators and owner-preview/mute/loop/partial labels are recorded. [ML2A implementation](ML2A-IMPLEMENTATION.md) owns the exact contract and limits; provider byte pinning and external Stoneward imports remain later phases.

## Source snapshots

| Repository | Inspected snapshot | Meaning |
|---|---|---|
| `davemt74-lang/software` | `2b69d47b04bb2bcdd74402189b820eef22ed1235` | Detailed original VP3 music/permissions/finance/hosting audit |
| `davemt74-lang/stoneward` | `253d1267c95ffefbcf3a79173429abbbba0c33fc` | Standalone catalog/rights/player/telemetry/commerce and recovery inspection |
| `davemt74-lang/software` documentation base | `884e88342dd59d6c630e0c1abe097ff5739f6a56` | Refreshed main before preparing this package; intervening changes concern Gmail/Operator and shared integration files. Relevant source must be rechecked at implementation time. |

Pinned source references appear in [source audit](SOURCE-AUDIT.md). Source inspection does not identify the live deployment version or prove deployed runtime behavior. The missing direct-connector counterpart finding applies to these inspected checkouts; it does not rule out another branch or separately installed endpoint.

## Evidence available

| Check | Result and limit |
|---|---|
| `php tests/music-song-metadata-v1.php` | Passed with real SQLite schema/transactions: migrations, ambiguity review, stable identities, workspace authority, shared works, revision/retry conflicts, public/private separation, rollback and archive/restore. |
| `node tests/music-song-metadata-api-v1.mjs` | Passed against real PHP endpoints with multipart audio/art uploads and JSON edits. Covers Add Track to workspace identity, upload cleanup, replacement versions, authority, CSRF, missing-file publication denial and outer-transaction upload rejection. |
| CLI migration/report | Tested by the HTTP suite. Default report preserves exact database rows and SQLite file bytes; explicit migrate imports valid legacy mappings and is rerunnable. |
| `node tests/music-file-repair-api.mjs` | Passed with real multipart replacement and canonical recording/asset/revision assertions. |
| Existing music and Player checks | Music module PHP/JS, Player history API, ownership, artist media/profile/music and catalog checks passed locally. Source assertions were updated where hard deletion/global Artist permission was intentionally replaced by archive/workspace authority. |
| ML2A native service/client/HTTP | Real SQLite service, real PHP HTTP/media/history/CLI and 49 client behavior checks pass locally. Includes first-cookie lost-response protection, duplicate/conflicting receipt handling, sequence gaps, actual transaction failure, account changes, safe URL handling and pause/backdated-resume timing regressions. |
| ML2A migration/report | Default CLI report preserves exact database rows and SQLite file bytes. Explicit install is additive and rerunnable; no legacy history is converted into new events. |
| ML2A native MySQL and browser | [Music run 45882564023](https://github.com/davemt74-lang/software/actions/runs/45882564023) passed all 17 steps on `a322540b`, including both native MySQL suites, 47 metadata editor browser checks and 25 native player checks. Its synthetic checkout has the exact candidate tree. Local MySQL/Chromium remain unavailable, not local passes. A separate shared offer test captured the expected cookie-initialization response before the real client's successful retry; its observer/assertions now follow the full handshake and prove one saved play/offer event. PR #936 owns the corrected candidate's complete integration result. |
| MySQL runtime | Dedicated native-PDO MySQL acceptance test and CI service added; native MySQL passed in the first implementation CI run. A local absent-DSN `SKIP` is not evidence of a MySQL pass; use [PR #930 checks](https://github.com/davemt74-lang/software/pull/930/checks) for the current candidate result. |
| Desktop/phone browser form | Dedicated browser acceptance covers the shared renderer, real library navigation/styles and Chat controller. Current candidate completion and screenshot review are recorded with [PR #930](https://github.com/davemt74-lang/software/pull/930). A narrow viewport is not a physical-phone playback test. |
| Live deployment/restore/media headers and physical iPhone/Android playback | Not performed. Deployment and later streaming milestones retain these gates. |

The development runtime is PHP 8.4.27 with SQLite, mbstring and fileinfo. CI uses the repository's PHP 8.3 convention and a MySQL 8 service for the new database acceptance test. Authentication/session adapters in isolated fixtures are explicit; tests exercise the real catalog, metadata, authority, uploads and HTTP controllers, not a live signed-in deployment.

The original documentation checks resolved 40 relative links and 49 pinned source targets across 42 files. Those checks validated the planning artifact; they did not certify application behavior.

## Phase status

| Phase | State |
|---|---|
| ML0 — Audit and specification | Merged in #925. Product/financial open decisions remain identified. |
| ML1 — Shared catalog, metadata, identity and authority | Merged in #930 as `b554101b`; all 19 candidate workflows passed and the actual merge tree was verified. Production migration/deployment not performed. |
| ML2A — Native listening measurement and receipts | Merged in #936 as `55045785`; complete candidate checks and post-merge Music/package verification passed. Live host/device acceptance remains separate. |
| ML2B — VP3 catalog/streaming provider | Merged in #939 as `64658b9c`; actual Music acceptance passed. Shared-fixture release corrections and final candidate/merge/package qualification are recorded in the implementation PR. |
| ML2C — Stoneward import/source adapter | Merged in Stoneward #390 as `d4844b48`, v1.3.332. PR/post-merge CI and full deployment ZIP verified. Live installation remains ML2D. |
| ML2D — Combined one-recording pilot | Not started |
| ML3 — Music Workspace analytics | Released in VP3 #948 (`aae15539`) and Stoneward #391 (`a15a0505`, v1.3.333). SQLite/native MySQL (135 each), HTTP (47), Chromium/WebKit (76 each), applicable CI, merged source and complete archives verified. [Reporting/attribution contract](ML3-IMPLEMENTATION.md). |
| ML3A — All-time listening totals | Released in #951 as `98cccd1e`. All 16 candidate and 16 post-merge workflows passed; full archive verified. [Lifetime contract](ML3A-LIFETIME-TOTALS.md). |
| MC1 — Two-source music Chat and private playlists | Implementation and exact release qualification: [PR #957](https://github.com/davemt74-lang/software/pull/957). [Contract and acceptance score](MC1-MUSIC-CHAT.md). The PR records final candidate checks, merged source and full archive verification. |
| MC2 — Personal listening history and Agent retrieval | Implementation and exact release qualification: [PR #962](https://github.com/davemt74-lang/software/pull/962). [Contract and acceptance criteria](MC2-MUSIC-HISTORY.md). The PR records final candidate checks, merged source and full archive verification. |
| MC3 — Preferences, suggestions and Agent learning | Released in [PR #968](https://github.com/davemt74-lang/software/pull/968) at `ffe4ec31`, with all ten criteria and exact release qualification passed. [Contract](MC3-MUSIC-PREFERENCES.md) and [deployment note](../MUSIC-PREFERENCES-DEPLOY.txt). |
| MC4A — Saved listening sessions | Released in [PR #972](https://github.com/davemt74-lang/software/pull/972) at `841a4855`, all ten criteria and exact release qualification passed. [Contract](MC4A-MUSIC-SESSIONS.md). |
| Media research and follow-through | Section 1 core merged in [PR #978](https://github.com/davemt74-lang/software/pull/978); cumulative core/readiness qualified on `009e3e41` in #980. Full reader actions await Section 5 release. [Contract](MEDIA-RESEARCH-FOLLOWTHROUGH.md). |
| Artist performance assistant | **10/10 released** in [PR #980](https://github.com/davemt74-lang/software/pull/980), merge `009e3e41`; all applicable candidate/main workflows and the complete original Cloud ZIP verified. [Contract](ARTIST-PERFORMANCE-ASSISTANT.md). |
| Catalog metadata review | **10/10 released** in [PR #983](https://github.com/davemt74-lang/software/pull/983), merge `61fcf370`; all applicable candidate/main workflows and the complete original Cloud ZIP verified. [Contract](CATALOG-METADATA-REVIEW.md). |
| Song and stem intake/recovery | Merged in [PR #988](https://github.com/davemt74-lang/software/pull/988) at `f84a6f65`; that PR records actual-main and original archive qualification before assigning the released score. [Contract](SONG-INTAKE-RECOVERY.md). |
| Artist and album discovery | Section 5 is implemented in [PR #1001](https://github.com/davemt74-lang/software/pull/1001), including the complete research-reader actions. That PR owns fresh current-source CI/images, the exact merge and original archive gates; final qualification is not inferred from the branch checkpoint. [Contract](ARTIST-ALBUM-DISCOVERY.md). |
| ML4 — Funded earnings and statements | Not started; policy decisions required before real accrual |
| ML5 — Payouts and reconciliation | Not started; settlement/provider decisions required |
| ML6 — Artist Agent, support and release acceptance | Artist performance is released in Section 2; remaining support and joint live release acceptance keep their separate gates. |
| MH1 — VP3-managed Stoneward hosting | Not started; actual operated runtime/provisioning must be established |

A phase score applies only to evidence actually collected. Local database/browser fixtures do not certify deployed media headers, a restored production backup or physical-device playback.

## Release procedure and next build

ML1 through ML3A are merged. MC1 adds precise two-source music requests, private saved playlists and coordinated playback to the existing measurements and reports; [PR #957](https://github.com/davemt74-lang/software/pull/957) records its exact release state. Its complete Cloud ZIP must match its exact tested/merged source. Stoneward remains the verified compatible v1.3.333 release. The [music Chat deployment note](../MUSIC-CHAT-DEPLOY.txt), [analytics guide](../MUSIC-ANALYTICS-DEPLOY.txt) and [lifetime-totals note](../MUSIC-LISTENING-TOTALS-DEPLOY.txt) describe distinct features and prerequisites. ML2D's actual-host/physical-device pilot, production migrations and backup recovery remain separately observed rollout work. Financial and managed-hosting phases retain their own requirements.

Update this file after each implementation PR with its exact PR/commit and new evidence. Keep commercial decisions in [rights and earnings](RIGHTS-AND-EARNINGS.md) and streaming semantics in [streaming contract](STREAMING-CONTRACT.md).

## Shared Gmail and Media invitations

[PR #970](https://github.com/davemt74-lang/software/pull/970) completed [issue #966](https://github.com/davemt74-lang/software/issues/966), merged as `6b3126daa272c399cab769c04771cd7186a53103`. Its shared casual check-in scope includes: named native music and permitted saved YouTube choices, exact offer revisions, and currently verified Curiosity/Brainstorming context. The same build ranks existing Gmail drafts. It reuses the released Player and history readers without adding another history or preference system; MC3 retains ownership of music preference learning. [Deployment and behavior notes](../SPECIALIST-INVITATIONS-DEPLOY.txt) own the implementation contract. Its PR records candidate CI, merge and complete source-verified archive evidence. Live account, host and physical-device acceptance remain separate.
