# VP3 CI workflow policy

## Goal

Keep regression coverage while avoiding one GitHub Actions workflow per historical development phase.

Before this consolidation the repository had 150 active workflow definitions and a broad pull request could schedule roughly 144 workflow runs. Keep the active set explicitly reviewed, with Production Deploy excluded from pull requests. The `activeExpected` allowlist in `tests/ci-workflow-consolidation.mjs` is the authoritative current workflow inventory; the original count of 12 is no longer current.

## Gate coverage

The original cumulative gates retain the responsibilities below. The test allowlist also includes focused gates added after consolidation; this list is not a separate filename inventory.

1. Recovery Baseline — broad PHP lint + durable baseline contract suite.
2. Browser Companion v22.80 cumulative regression — retained Browser/transaction contracts through the frozen transaction family.
3. Client Release Intelligence — current Browser Companion/HomeServer release integration.
4. Cognitive Loop Release v23.60 — cumulative cognitive runtime and Agent Now contracts.
5. Video Meetings v18.23 — cumulative meeting-intelligence contracts.
6. Webhook + Event Infrastructure v19.2 — durable Agent jobs/workers/events.
7. Profile Commerce Secure File v11.30 — cumulative Profile Commerce/Commerce contracts.
8. Public Funnel + Onboarding Continuity — public/auth/funnel contracts.
9. HomeServer Runtime Journey — canonical Cloud/HomeServer runtime journey.
10. Package Entitlements v3.40 — subscription/package permission composition.
11. Team Workspaces v3.50 — canonical Team lifecycle.
12. Production Deploy Package — merged-main/manual artifact authority only.

## Gmail composer and styled email gate

`gmail-composer-v1.yml` is an intentional, path-filtered feature gate for the shared Gmail composer, image attachments, and private styled email reader. It validates the persisted draft and send lifecycle against native MySQL, retains Gmail provider and inference-boundary regressions, and runs browser coverage for the composer and styled reader. Its automatic triggers are limited to the relevant Gmail, email, shared Chat/runtime, and test paths; it can also be run manually.

Future Gmail regressions should extend this gate rather than introduce another permanent workflow. Keep its reviewed filename in the consolidation allowlist. This gate supplements existing cumulative coverage and does not publish production deployment packages.

Reviewed Chat source commands and multi-photo image references extend this same
gate with focused PHP 8.1/8.4 MySQL jobs and production browser journeys. They
cover exact email/capture groups, private provider and HomeServer boundaries,
saved attachment reviews, ordered photo inputs, uncertain-request recovery,
Automatic/Chrome routing coexistence, and phone layouts. The source jobs retain
their screenshots and remain blocking. No additional workflow is introduced.

## Music catalog and listening gate

`music-song-metadata-v1.yml` is an intentional, path-filtered feature gate for the shared Music catalog, song metadata and listening integration. Its initial ML1 coverage runs real MySQL migration and transaction acceptance in an empty disposable database, actual HTTP audio/art uploads and repair, and the shared editor in desktop and phone-sized browser viewports. The MySQL DSN is configured explicitly so an absent-DSN `SKIP` cannot stand in for database verification.

Keep the gate separate from Recovery Baseline's broad service/HTTP coverage so the MySQL service and browser setup run automatically only for relevant music, shared Chat, schema, permission and media dependencies. It runs on matching pull requests and main pushes, and also supports manual runs. Browser screenshots are review evidence; this workflow does not publish production deployment packages.

ML2A extends the same gate with real native listening HTTP authority checks, SQLite and native-prepare MySQL session/receipt transactions, client recovery and browser playback tests. The gate is now named **Music Catalog and Listening** while retaining its existing workflow filename. A missing MySQL DSN or unavailable browser is not a completed verification.

Future Music listening, metadata and provider regressions should extend this same feature gate. ML1 is its initial coverage, not a reason to add a permanent workflow for each later phase or reactivate the archived social/music workflow. Keep the reviewed filename in the consolidation allowlist. The governance check also protects the path filter, configured native MySQL check and desktop/phone browser acceptance from accidental removal or advisory-only execution.

## Music Chat and personal history gate

The existing music-chat-v1.yml feature gate covers MC1 music requests/private
playlists and MC2 retained personal history and Agent recall. MC2 extends this
reviewed gate instead of adding another permanent workflow. Both suites retain
PHP 8.1/8.3 compatibility, native prepared MySQL, real PHP HTTP and typed/voice
checks. The same Chromium/WebKit matrix runs both browser suites and publishes
separate Chat and history screenshot artifacts.

History's source paths are included in both PR and main triggers. The governance
check requires the history SQLite/MySQL, HTTP/runtime and browser commands while
preserving every MC1 guard. Production Deploy remains the sole full Cloud artifact
authority.

## Media research and follow-through gate

`media-research-v1.yml` is the path-filtered feature gate for canonical public
research results, their archive/bookmarks and exact source-bound reminders.
This family combines current owner/Agent/Chat authority, native database
transactions, typed/voice replay and a shared Research browser interface. It
retains PHP 8.1/8.3, explicit native MySQL configuration, actual HTTP and
Chromium/WebKit acceptance with required screenshot evidence. Existing Initiative
and reminder regressions remain in their cumulative gates.

Future research/archive/follow-through coverage should extend this gate. The
subsequent artist performance, catalog, intake and discovery sections should
extend their existing analytics, catalog, stem and Music Chat gates. This gate
does not publish deployment packages; Production Deploy remains the artifact
authority. Its reviewed filename and required database/browser coverage are
registered in the consolidation check.

## Specialist management gate

`specialist-management-v1.yml` is the shared gate for specialist activation,
package slots, private Souls and execution revocation. It runs on pull requests,
main pushes and manual dispatch because these controls span shared Chat, package,
permission and native worker paths. PHP 8.1/8.4 checks cover policy, Soul history,
admission, provider dispatch and accounting. An explicitly configured MySQL 8
service verifies concurrent slot allocation, current permissions and revocation;
real PHP HTTP and Chromium journeys cover user/admin controls and desktop/mobile
rails. Browser screenshots are retained for review.

SM2B extends this same gate with integer pricing arithmetic, private planning
storage, actual read-only and save HTTP requests, current authorization and
native revision races. The browser job also has an explicit MySQL 8 service so
the existing package editor is exercised through its real PHP page. Both the
focused preview renderer and native package-editor journeys retain screenshots.
No extra permanent workflow is introduced for the pricing phase.

Future specialist-management phases should extend this gate. Its reviewed
filename and required policy, runtime, database, HTTP and browser commands are
registered in the consolidation check. Failures remain blocking; the gate does
not publish production deployment packages.

## Hardware Builds and device automation gate

`section15-hardware-automation.yml` retains PHP 8.1/8.3 device approval
receipts and also verifies Hardware Builds private storage, populated upgrades,
SDK reports and the real Chat canvas. Hardware Builds uses SQLite and an
explicit MySQL 8 service, plus browser acceptance with required screenshots.
The same gate verifies VP3 Store ordering/payments, canonical component-backed
kits, supplier-metadata privacy, frozen component snapshots and the additive
catalog upgrade. Changes to the catalog PHP files or
`tools/research/hardware-store/**` trigger this gate. The production package
requires the guarded PHP seed and its helper, excludes development research,
and rejects the old public JSON location.
Relevant hardware, catalog, Chat, schema and navigation paths trigger this
existing gate on PRs and main. No extra permanent workflow is introduced.

VP3 Store extends the same gate with the main product catalog, direct kit shopping,
shared cart/order behavior, immutable
build and commercial snapshots, Stripe transport fixtures, signed webhook and
refund reconciliation, exact-once stock updates, native concurrent inventory
checks, upgrade readiness, and desktop/tablet/phone shopping and administration.
The payment tests use offline provider fixtures and do not charge any account.

## Historical phases

Historical YAML definitions are stored in `.github/workflow-archive/`. The test files they reference remain in `tests/`; they have not been deleted.

When a current cumulative gate absorbs an older phase, the older workflow should stay archived. If a regression gap is found, add the missing contract to the appropriate cumulative gate rather than reactivating another permanent PR workflow.

## Release artifacts

`production-deploy-package.yml` is the sole general production deploy artifact workflow. Historical Browser Companion phase workflows must validate contracts only; they must not publish old phase ZIPs on normal pull requests.

Managed Browser Companion and HomeServer packages remain controlled by the Client Releases system.
