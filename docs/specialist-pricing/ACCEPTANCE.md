# SM2B acceptance and evidence

Each section has ten checks worth one point. A section reaches 10/10 when every check has evidence within the monthly USD package-planning scope. This rubric covers the implementation, authorization, interface and qualified release; it does not claim live deployment, provider invoice validation or realized profitability.

## 1. Cost and commercial arithmetic

1. Blank amounts remain unknown and explicit zero remains valid.
2. Decimal money is parsed exactly to micro-dollars without float arithmetic.
3. Percentages use bounded integer basis points.
4. Included compute and shared overhead remain separate inputs.
5. Fixed fee adds the entered monthly fee once.
6. Markup applies to modeled cost.
7. Target margin applies to modeled price and rejects 100% or higher.
8. Final prices round upward to cents and contributions use matching scenarios.
9. Excessive inputs or calculated outputs cannot overflow, wrap or saturate silently.
10. Canonical assumptions round-trip through editing, storage and calculation.

## 2. Package capacity and comparison meaning

1. Slot limits come from the existing specialist package policy.
2. Missing or enabled-null slot policies remain unconfigured.
3. Explicit zero-slot packages require no extra-group estimates.
4. Coding and App Suggestions share one cost group.
5. Administrator-only Development is identified and excluded from customer scenarios.
6. Full modeled capacity is bounded by both slots and eligible customer groups.
7. Low/high selections use the appropriate eligible group estimates with deterministic ties.
8. Missing eligible estimates prevent a complete price rather than being treated as free.
9. Saved/entered monthly prices and annual informational availability remain distinct.
10. Unsupported currency and trial states cannot become monthly USD recommendations.

## 3. Independent planning storage and concurrent saves

1. A missing plan differs from a saved zero-valued or partial plan.
2. Only the package-derived planning settings key can be written.
3. Both planning and source-package revisions are required.
4. Stale planning revisions cannot overwrite another manager's save.
5. Stale package context cannot save against changed price/slot/eligibility inputs.
6. Same-package first saves and later saves serialize without lost updates.
7. Different packages and different authorized actors can save concurrently.
8. A no-op save preserves the existing revision and timestamp.
9. Corrupt or unavailable storage produces an explicit error without resetting saved assumptions.
10. New-package previews and deleted-package denials never create or modify live packages.

## 4. Authorization, privacy and request effects

1. Current active account.access and users.manage are enforced for every request.
2. Delegated package managers remain authorized; ordinary owners and AI-only staff are denied.
3. Session/password binding and POST CSRF are enforced, including conflicting credentials.
4. Participant scope cannot expose commercial plans.
5. Methods, fields, nested structures, numeric bounds and request size are validated.
6. GET/preview run through the actual bootstrap with read-only database authority.
7. A preview leaves package prices, entitlements, subscriptions and accounting unchanged.
8. Save rechecks permission/password changes after waiting for package locks.
9. Private planning records never enter general Chat context; public artist settings remain available.
10. Responses contain bounded planning data and safe errors without credentials or unrelated private metadata.

## 5. Administrator interface

1. Preview is integrated with the existing package editor and extra-specialist controls.
2. Separate preview/save-assumptions actions never submit the package form.
3. Enter in planning inputs cannot accidentally save live package changes.
4. Changing eligibility preserves estimates for temporarily hidden groups.
5. Preview/filter/save operations preserve all unsaved package fields and planning drafts.
6. Saved/unsaved assumptions, changed inputs and unsaved package scenarios are clearly labeled.
7. Errors and revision conflicts retain drafts and offer a deliberate recovery path.
8. Delayed responses and account changes cannot restore stale private results.
9. Keyboard, 320px, 390px and desktop layouts use the existing modal scroller.
10. Actual PHP/MySQL browser journeys verify the real editor and independent persistence.

## 6. Release qualification

1. Affected PHP and JavaScript syntax checks pass.
2. Meaningful arithmetic and existing package-policy checks pass.
3. Full SQLite HTTP/bootstrap tests pass.
4. Full native MySQL HTTP and concurrency tests pass.
5. Focused and actual-PHP browser tests pass with reviewable screenshots.
6. Retained specialist management, usage, subscription and Chat behavior remains green.
7. The existing workflow enforces PHP 8.1/8.4, MySQL 8 and required browser evidence.
8. All applicable workflows and expanded jobs for the exact PR candidate pass before merge.
9. The merged commit/tree and applicable merged-commit workflows are verified.
10. The full Cloud archive matches merged source and contains its marker and deployment note.

## Evidence locations

| Suite | Evidence |
|---|---|
| `tests/agent-specialist-pricing-v1.php` | Pure production arithmetic, normalized input, group scenarios, unsupported/unknown states and bounds |
| `tests/specialist-pricing-context-v1.php` | Real Chat database-context collection and retained public settings, with a baseline exposure reproduced before the fix |
| `tests/specialist-pricing-http-v1.mjs` | Actual PHP/bootstrap/authority/storage requests on SQLite and MySQL, snapshots and native races |
| `tests/specialist-pricing-browser-v1.mjs` | Production renderer, drafts, conflicts, races, keyboard and responsive behavior |
| `tests/specialist-pricing-http-browser-v1.mjs` | Real package editor, API, sessions, permissions and native persistence |
| Existing SM1/SM2A and package suites | Retained selection, Soul, rail, entitlement, accounting and report behavior |
| `tests/ci-workflow-consolidation.mjs` | Required qualification remains part of the existing specialist workflow |

## Executed local qualification

The completed local qualification used PHP 8.4, SQLite and a disposable MariaDB 11.8 instance. Hosted qualification separately runs PHP 8.1/8.4 and MySQL 8; the local native-database result is not a substitute for that gate.

| Verification | Executed result |
|---|---:|
| Calculator behavior | 107 checks passed |
| Private planning exclusion from real Chat context | 18 checks passed; baseline exposure reproduced before the fix |
| SQLite HTTP/bootstrap requests | 107 passed |
| Native HTTP/bootstrap requests | 134 passed |
| Native concurrent-save and authority-revocation scenarios | 12 passed |
| Focused browser scenarios | 15 passed |
| Actual package-page/PHP/native-database browser scenarios | 9 passed |
| Retained specialist package-policy suite | 26 checks passed |
| Subscription access contract | Passed |
| Workflow consolidation contract | Passed; 26 active and 140 archived workflows |
| Affected PHP/JavaScript syntax and whitespace | Passed |

The independent first-save regression was reproduced with the old default repeatable-read transaction: one unrelated package save incorrectly conflicted. The current transaction-scoped read-committed implementation allowed both saves while retaining the same-package revision conflict. Native reader accounts had SELECT-only access; the save account could write only to settings, and a direct package-table update was denied. Snapshots confirmed that live package, entitlement, subscription and accounting records did not change.

Screenshots from the actual package editor were reviewed at 320px and 1280px, with automated overflow checks also covering 390px. Both input and result states used the existing modal scroller without horizontal overflow.

The final PR receipt records exact candidate/merge identities, hosted workflow/job outcomes and the full archive checksum. Scores must not be inferred solely from this checklist or from local tests.
