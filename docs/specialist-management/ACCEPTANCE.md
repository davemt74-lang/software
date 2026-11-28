# SM1 acceptance and evidence

Each section has ten checks worth one point each. A 10/10 score means every check in this defined SM1 scope has evidence. The release report must identify the tested PR, green workflow runs, merged commit and matching archive; local checks alone do not certify release qualification. This rubric does not claim live deployment or live provider/carrier validation.

## 1. Catalog, state, and migration

1. All supported specialist IDs and legacy aliases resolve consistently.
2. Seven base specialists are included; five activate for new users.
3. App Suggestions consumes Coding's selection group only once.
4. Reads create no schema, preferences, Soul files, or provider work.
5. Explicit installation records a stable preexisting-account boundary.
6. Legacy migration is idempotent and preserves saved off settings.
7. Native product/security ceilings remain required during migration.
8. Malformed or missing managed records fail clearly without erasing a saved denial.
9. Account deletion, suspension, and participant contexts cannot cross ownership.
10. Concurrent preference edits serialize and stale revisions cannot overwrite.

## 2. Package and administrator controls

1. Each package stores its own finite optional selection count.
2. Zero and an empty limit have explicit, non-unlimited meanings.
3. Eligible specialist capabilities compose through existing grants.
4. Concurrent final-slot activations cannot exceed the limit.
5. Global and account administrator denials take precedence.
6. An administrator grant never supplies personal data/action consent.
7. Reduction preserves preferences and identifies surplus selections.
8. Enabling/replacing/renaming does not reset usage or extend a billing period.
9. Administrative changes require current authority, CSRF, and revision checks.
10. Package changes and customer grants never change security roles.

## 3. Names and Souls

1. Names are scoped to the owner and stable specialist identity.
2. Editing an inactive specialist does not enable it or consume a slot.
3. Existing Main and Email content and history remain unchanged.
4. Every specialist has a packaged role-appropriate default Soul.
5. Saving creates an immutable version with account/role-bound revision.
6. Concurrent stale saves are rejected without lost edits.
7. Reset and restore append history rather than deleting it.
8. Owner, role, session, and preview-version boundaries reject cross-scope access.
9. Public Profile turns do not receive private owner Souls.
10. Actual specialist execution loads and records the selected Soul revision.

## 4. Runtime enforcement

1. Initiative discovery and admission respect the effective activation policy.
2. Enqueue, dispatch, lease/retry, and result handling apply current scope checks.
3. Disabled Gmail direct/background work cannot start.
4. Disabled image/Coding/Mission specialist work cannot start through alternate paths.
5. Transcription and Operator automation retain their native approvals plus activation checks.
6. Queued-generation fences prevent old work replay after re-enable.
7. Approved HomeServer execution receives the correct scope and Soul without funding fallback.
8. Provider accounting/reservations remain canonical and retries do not double-charge a recorded attempt.
9. Manual product use and stored reminder delivery remain available under their original rules.
10. Every claimed supported specialist has an entry-point coverage record and an executed behavioral check.

## 5. Settings and rail

1. General settings retain their existing save and access behavior.
2. Specialists has the authoritative roster and actual package selection count.
3. Only activated specialists appear on desktop and mobile.
4. Activated idle/waiting/reconnect states remain visible and accurately labelled.
5. Stale producers cannot reintroduce disabled entries or open their actions.
6. Names and specialist roles remain clear in settings and rail labels.
7. Soul editor save/reset/restore preserve unsaved input after recoverable errors.
8. Session/account changes clear private state and reject stale responses.
9. Keyboard controls and 320px/390px/desktop layouts have no clipping or nested scroll.
10. HTTP errors, slot conflicts, and missing upgrade are shown without false success.

## 6. Release qualification

1. PHP and JavaScript syntax checks pass.
2. Core service/Soul tests execute production code with meaningful ownership and race cases.
3. Native database concurrency checks verify actual serialization.
4. Actual HTTP controllers verify authentication, CSRF, revision, and error behavior.
5. Browser journeys exercise the production interface.
6. Affected retained regressions pass.
7. Installation and Database Upgrade include all new schema and migration requirements.
8. Exact candidate/current-base GitHub workflows pass before merge.
9. Merge SHA and applicable main workflows are verified.
10. Full Cloud archive matches the merged source and contains deployment instructions.

## Evidence log

### Executed candidate checks

| Area | Production behavior exercised | Evidence |
|---|---|---|
| Catalog, migration and policy | Default five, all catalog aliases, legacy access/native off flags, saved-record/schema/rollout loss, owner isolation, package grants, finite limits, admin overlays and policy epochs | `tests/agent-specialist-management-v1.php` — 82 checks |
| Package editing | Blank legacy versus explicit zero, eligibility, unchanged/changed epochs, stale policy rejection, freshly checked admin authority, no usage or billing-period reset | `tests/agent-specialist-package-v1.php` — 26 checks |
| HTTP and Souls | Actual user/admin controllers, authentication, CSRF, owner/session binding, strict action input, stale revisions, every specialist's private save and cross-owner isolation, preview/reset/restore and missing saved policy recovery errors | `tests/specialist-management-http-v1.mjs` — 109 requests |
| Existing Main/Email Souls | Preserved legacy Main file, existing Email behavior, immutable versions, filesystem permissions, competing real saves and active revision attribution | `tests/agent-brain-soul-v1.php` — 16 checks |
| Runtime | Sealed execution snapshots, provider pre-dispatch and post-result checks, approved HomeServer transport, ledger attribution, direct and queued paths, unstamped jobs and native manual boundaries | [RUNTIME-COVERAGE.md](RUNTIME-COVERAGE.md) and the dedicated runtime suites |
| Native concurrency | Actual concurrent PHP processes competing for final slot and different owners' first saves; current policy reads and preserved caller-owned snapshots; real Planning/Commerce admission, claim, execution and late-result handling | `tests/agent-specialist-management-mysql-v1.php` — 28 checks |
| Direct provider attempts | Actual retry transport with native consent and specialist revocation; captured Soul revision on the canonical ledger for Transcriptions and private Operator; public/recipient exclusion | `tests/agent-specialist-direct-v1.php` — 36 checks |
| Signed manual email Canvas | Installed on-request Coding, complete owner-request seal including the server assignment, real preparation/Coding, tamper rejection, deduplication and old-request fencing | `tests/agent-specialist-email-canvas-v1.php` — 14 checks |
| Native model recovery | Actual admission, lease, failed receipt and meter proof; exact business-work comparison plus original assignment validation; successful recovery and denied stale/unstamped work without restamping | `tests/agent-specialist-initiative-recovery-v1.php` — 22 checks |
| Native permission revocation | Real permission/role helpers on two connections; primary role, explicit secondary role, seeded Profile capability and suspension changes within an older snapshot | `tests/specialist-permissions-current-mysql-v1.php` — 14 checks |
| UI behavior | Existing General drafts, active-only persistent roster, callbacks and aliases, errors/retries/conflicts, private Soul history, admin refresh, participant/changed-session handling and mobile layouts | `tests/specialist-management-browser-v1.mjs` — 14 scenarios |
| Browser with real PHP | Exact settings runtime extracted from `chat.php`, actual specialist API/admin controller, all 21 rows, shared usage, durable preferences/Souls, five-slot cap with shared Coding group, real conflict/admin changes | `tests/specialist-management-http-browser-v1.mjs` — 8 scenarios |
| Upgrade integration | Existing lazy/shared database connection, CSRF and read-only readiness behavior, durable content, all specialist readiness/schema/migration hooks | `tests/upgrade-database-connection.php` — 121 cases; MySQL 8 static audit covers 164 installers and 422 table definitions |

The local database qualification used a disposable MariaDB 11.8 server with snapshot isolation configured to match the MySQL locking-read behavior being tested. The `Specialist Management SM1` workflow executes the same concurrency and permission suites against **MySQL 8.0**, with PHP 8.1/8.4 service tests and Chromium browser journeys. The final release score requires those hosted results, not a local substitute.

Affected retained checks also passed for AI service accounting/reservations, subscription access/intelligence/team contracts, native Coding and Images, Initiative model routing, Gmail thread analysis, Cloud Missions and schedules, Agent Development, automatic phone recordings, Operator scheduling/outreach and owner email, native permission architecture, existing General settings and Profile controls, and Media playback/history/library behavior. See the runtime coverage record for entry-point boundaries and dedicated regressions.

### Release receipts

The PR and workflow run records identify the exact tested candidate. The merged archive's `VP3_RELEASE.json` identifies its source commit. `Production Deploy Package` verifies required files and excludes runtime secrets/data and development-only files. After merge, verify the main workflow results and archive manifest before reporting release qualification as 10/10.

Deployment requires Database Upgrade; old queued jobs without a verifiable specialist admission require a fresh request. The five specialist defaults apply to newly created accounts. Existing selections/history are preserved. No live customer provider call, email, carrier call or production deployment is represented by these fixture tests.
