# SM2A acceptance and evidence

Each section has ten checks worth one point each. A section reaches 10/10 when every check in this defined scope has evidence. Release qualification requires the actual candidate checks, merged main checks and matching full Cloud archive; it cannot be inferred from a local test pass. This rubric does not claim live deployment or live-provider billing validation.

## 1. Recorded usage and attribution

1. Real execution receipts determine execution counts.
2. Known model tokens remain separate from VP3 token debits.
3. Canonical package and credit debits are counted exactly once.
4. Exact receipt links are scoped to the same owner.
5. Service attempt matching is case sensitive.
6. Ambiguous or missing identities remain Unattributed.
7. A direct observation, unlinked settlement and completed link conserve charges.
8. Historical debit estimates never inflate execution estimates.
9. Stable catalog IDs survive display-name and activation changes.
10. Bounded recent records and pagination preserve totals and owner isolation.

## 2. Periods, balances and cost meaning

1. Current subscription reporting uses persisted period boundaries.
2. Today, calendar month and all-time are distinct explicit filters.
3. UTC boundaries exclude future records and handle non-UTC input clocks.
4. Trials and explicit zero allowance overrides match native quota rules.
5. Active credits and reservations reconcile to the existing balance.
6. Overdue renewal and closed paid periods are explicit without renewal writes.
7. Unlimited is explicit and never an unsafe JavaScript integer.
8. Missing schema never becomes a zero or unlimited success state.
9. Provider funding, personal keys, HomeServer, tools and retrieval stay separate.
10. Pending, unreported, unpriced and unsupported-currency costs never masquerade as free usage.

## 3. Read-only access and privacy

1. Only GET is accepted by the report endpoint.
2. Current account access and password/session binding are required.
3. Owner requests cannot select another account.
4. Admin requests require fresh `ai.manage` and an explicit target.
5. Participant contexts cannot expose the private owner's report.
6. Strict options reject malformed arrays, unknown keys and invalid pagination.
7. The public response excludes Souls, prompts, keys and private transport/subscription metadata.
8. The full production bootstrap works with a SELECT-only database account.
9. Reading leaves accounting, subscription, policy, reservation and settings records unchanged.
10. Authority is rechecked after the report snapshot before private data is returned.

## 4. Owner interface and existing specialist behavior

1. Usage appears inside the existing Specialists tab.
2. Compact row summaries include disabled specialists' history.
3. Usage detail precedes preferences and Soul editing.
4. Refresh, filter and pagination preserve unsaved names and Souls.
5. Shared balance and period labels are distinct from historical usage totals.
6. Partial estimates, pending work and historical debit coverage are readable.
7. Errors have a retry path without false zero totals or saved-state claims.
8. Stale requests and account/participant changes cannot restore private data.
9. Keyboard controls and 320px, 390px and desktop layouts fit the existing scroller.
10. Existing active-only rail, package slot and General settings behavior passes retained checks.

## 5. Administrator interface

1. AI Data Usage retains its existing report functionality.
2. Specialist usage requires an explicit account choice.
3. The selected account is visibly identified.
4. Owner and admin views use the same report computation and renderer.
5. Exact specialist and Unattributed filters agree with the API.
6. Current balance and funding breakdowns are visible.
7. Missing report storage is an explicit recoverable state.
8. A report page read does not install schema or run lifecycle maintenance.
9. Selected-account navigation from Admin > Specialists is permission checked.
10. Actual PHP/browser integration and mobile admin layout pass.

## 6. Release qualification

1. Affected PHP and JavaScript syntax checks pass.
2. SQLite service and native-balance fixtures exercise production functions.
3. MySQL service, balance and retained projection tests pass.
4. Actual owner/admin HTTP requests exercise production bootstrap and authority.
5. Browser journeys exercise production assets and PHP entry points.
6. Retained accounting, subscription, SM1 settings/rail and workflow contracts pass.
7. CI runs supported PHP versions, MySQL 8 and Chromium with retained screenshots.
8. All applicable checks for the exact PR candidate are green before merge.
9. The merge commit/tree and applicable main workflows are verified.
10. The full Cloud ZIP matches merged source and includes the SM2A manifest marker and deployment note.

## Executable evidence

| Suite | Behavior exercised |
|---|---|
| `tests/agent-specialist-usage-v1.php` (SQLite and `mysql`) | Production report, direct settlement/link transition, debit conservation, owner-scoped attribution, exact/ambiguous links, currency and unknown states, periods, pagination, read-only snapshot and response privacy |
| `tests/specialist-usage-balance-v1.php` (SQLite and `mysql`) | Native quota reconciliation for trials, overrides, current/closed/renewal periods, grants, credits, reservations, unlimited and absent schema; query-only/read-only enforcement and ledger fingerprints |
| `tests/specialist-usage-http-v1.mjs` (SQLite and `mysql`) | Actual endpoint and sessions; complete production bootstrap in native mode under SELECT-only authority; strict owner/admin input, current permissions, private response shape and unchanged database snapshots |
| `tests/specialist-usage-browser-v1.mjs` | Production usage/settings assets, drafts, partial/unknown costs, current balance, filters/pages, response races, participant and owner changes, admin selection and responsive layout |
| `tests/specialist-usage-http-browser-v1.mjs` | Real report API, production chat runtime, admin page and saved notifications with seeded accounting and a read-only database |
| Existing AI usage report/accounting suites | Compatibility of the additive canonical projection and retained usage page |
| Existing SM1 policy, runtime, HTTP and browser suites | Activation, package controls, Soul/history and rail behavior remain intact |
| `tests/ci-workflow-consolidation.mjs` | Required service, native HTTP and browser evidence remain enforced by the existing specialist workflow |

### Executed local qualification

| Evidence | Result |
|---|---|
| Specialist report | 98 checks on SQLite and 98 on the disposable native database |
| Current shared balance | 56 checks on SQLite and 56 on the disposable native database, including 22 exact comparisons with existing quota behavior |
| Complete HTTP bootstrap | 65 SQLite API requests; 72 native requests comprising 70 API cases and two populated admin-page reads |
| New browser behavior | 11 production-asset scenarios and eight real-PHP owner/admin integration scenarios |
| Retained SM1 interface | 14 browser scenarios and eight real-PHP settings/rail scenarios |
| Retained accounting | Existing report tests on SQLite/native, accounting unit/integration contracts and the existing usage-page browser journey |
| Shared admin notification behavior | 35 PHP and 39 JavaScript assertions, including unchanged normal polling and no maintenance-capable polling on the usage page |

The native HTTP suite uses a SELECT-only application database account. It verifies five in-flight authority changes after the report has entered its snapshot: suspension, account-access removal, password change, administrator permission removal and target deletion. It also renders populated legacy compute/retrieval panels and saved notifications without changing any table or starting notification reconciliation or phone initialization. Replacing only its temporary notification helper with the baseline version reproduces the maintenance-write failure; the guarded production version passes.

Local native qualification uses a disposable MariaDB 11.8 server with MySQL-compatible current-read behavior. The Specialist Management and Usage workflow independently executes the native acceptance tests against MySQL 8.0 and the service suites on PHP 8.1/8.4. Browser evidence is retained with the workflow.

## Release receipts

The PR and workflow records identify the tested candidate and merged source. The final archive's `VP3_RELEASE.json` records the exact merge commit and `SM2A-readonly-ledger-visibility-v1` marker. Production Deploy Package verifies required source files and excludes secrets, user data and development-only files. The release report must confirm the archive's file hashes against that merged tree before assigning release qualification 10/10.
