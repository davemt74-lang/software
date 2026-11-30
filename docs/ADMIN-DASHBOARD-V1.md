# Admin operating dashboard

The main Admin dashboard combines business inventory, dated activity, estimated AI costs, music audience measurement and operational exceptions. It retains the separate private VP3 Admin Agent and its page-independent composer. It does not run agents, send notifications, renew subscriptions, settle usage or migrate schemas to calculate a report.

## Measurements

| Section | Recorded measures | Measurement boundary |
| --- | --- | --- |
| Growth | Accounts, enabled accounts, recorded logins, new accounts, merchants, locations, commerce products and new records | Inventory reflects current retained state. A login is not evidence of daily product engagement. Sandbox merchants and their locations are excluded. Active products are not necessarily publicly published. |
| Commerce | Orders placed, completed collected payments, completed refunds, net movement, distinct paid orders, average collected per paid order | Separate currencies; no exchange-rate conversion. Payments and refunds have independent event dates. Installments do not multiply the paid-order denominator. The commerce source has no trustworthy retained test/live classification; the page discloses that limitation. |
| Campaigns | Current draft/active/completed counts, new campaigns, messages sent, distinct recipient contact records, delivery/view reports and failure events | Production campaigns and non-sandbox merchants only. Delivery/view reports follow each sent cohort as currently observed. They are not unique-person opens or attributed purchase conversions. Failure events can include a message that never reached sent state. |
| Rewards | Definitions, issuance records, issued units, sent rewards, successful redemption records/units, expired rewards and valid outstanding units | These are different measures. Reversed claims, mismatched merchant associations and sandbox activity are excluded. Expiration at the snapshot instant is expired. Outstanding quantities are not a monetary liability estimate. |
| AI | Reported model tokens, canonical VP3 token debits, known USD execution estimates, coverage gaps, top ten accounts, models, specialists and funding sources | Canonical execution/debit projection deduplicates service settlement links. Actual debits are summed independently. Provider estimates are not invoices. Unknown cost/usage and historical debit-only records stay explicit. BYOK and local funding are identified separately. Current shared balances are independent of the historical activity filter. |
| Subscriptions | Current subscribed accounts, production paid accounts, current recurring run-rate by currency, scheduled cancellations, past-due/unpaid accounts and missing price mappings | MRR uses immutable price mappings, annual normalization and saved boolean `livemode: true`. Test, unclassified and string-valued modes are excluded. Current MRR is not collected cash. The local source has no complete invoice-revenue or historical cancellation-event ledger. |
| Operations | Current failed/queued jobs, expired executing leases, worker observation and phone notification receipts | Reading does not execute/retry a job or send a push. Phone provider acceptance, authenticated device display reports and opens are separate observations for events queued in the selected period. Missing worker observation is unknown. |
| Music | Retained audience starts, qualified listens, accepted listening time, completed plays, source channels and five leading artist workspaces | Canonical ML3A retained all-time audience totals, independent of the activity period. Missing source channels remain unavailable. Known previews, private/test traffic and removed/untracked history are not manufactured into audience totals. |

Today, this calendar week, seven days and thirty days start at local midnight in the selected IANA timezone. This week starts on Monday and compares the same elapsed portion of the previous week. UTC query bounds are inclusive at the start and exclusive at the snapshot instant. Comparisons shift the same local calendar period, including a partial last day. All-time has no invented prior period. Inventory, statuses and balances are current; the dashboard does not claim point-in-time historical inventory. Source record links carry a validated `as_of` cutoff so reopening them later does not shift the activity period.

Among the displayed top ten AI accounts, a usage-rise observation requires at least 10,000 reported model tokens and at least twice a nonzero comparable prior period. It links to account records for the same dates. This is a review signal, not an abuse determination, budget enforcement or an all-account anomaly detector. Zero prior usage is displayed without an infinite growth percentage.

## Access and source records

Reports require fresh active `admin.access` and reject participant context. Platform-wide business/operations records additionally require the internal Admin role and `users.manage`. AI records require the internal Admin role and `ai.manage`. Music uses `listening.view`. Authority is checked again before returning results. A revoked section is removed; record views fail closed.

`/admin/platform-records.php` provides allowlisted, read-only projections, matching periods, status filters, stable 25-record pages and exact record links. Usage records require both origin and ID because execution/debit IDs can overlap. The views omit prompts, private workflow goals, payer/recipient details, raw metadata, credentials and provider request IDs. They contain no retry or account-change actions. The existing section workspaces remain the place to perform authorized management actions.

Reports use one consistent read-only MySQL snapshot, reject caller-owned transactions and use the same PDO connection as authority helpers. Source exceptions and incomplete schema yield explicit unavailable states; no false zero is substituted. Exact counters reject values beyond JavaScript's safe-integer range. Music retains its own documented coverage semantics.

## Scoring and release evidence

Each section uses ten acceptance criteria: current authority, source definitions, date boundaries, honest comparisons, missing-data behavior, useful drilldowns, private-field exclusion, responsive layout, non-mutating reads and automated verification. Current local score: **9/10 for each section**. Source, authority and browser checks pass; the last point is reserved for final native CI and hosted acceptance with real records, model response and the paired PWA. Scoring does not replace those observations.

| Section | Local evidence | Hosted acceptance remaining |
| --- | --- | --- |
| Dashboard data and source records | `tests/admin-dashboard-v1.php`: 81 assertions on SQLite with query-only reads; the same suite is registered for native MySQL | Verify coverage and query latency with the production dataset |
| Dashboard pages | `tests/admin-dashboard-browser-v1.mjs`: actual controllers/templates, desktop/390/320 px layouts, pagination, origins, filter navigation, private-field canaries, delegated access and retained Agent draft | Check deployed default timezone and real account balances |
| Separate Admin Agent | `tests/admin-agent-v1.php` and `tests/admin-agent-browser-v1.mjs`: per-owner identity/history, personal-default isolation, first use, ready handshake, recent/new chat and role revocation | Confirm a real hosted model response under the Admin identity |
| Phone notification activation | `tests/phone-push-delivery-v1.php`: contact normalization, permissions, schema/keys and failed-form behavior; existing push/browser regressions | Save production configuration and confirm an actual paired iPhone/PWA receives and opens a notification |

CI runs are required on the final PR revision. A passing synthetic device receipt is not a claim of actual background delivery to a phone. No deployment or real provider call is performed by these tests.

## Admin Agent report connection

The separate Admin Agent now has a governed `admin.dashboard.read` executor. Explicit reporting questions and the dashboard's **Explain this dashboard** button use the same reporting functions as the page. They return server-formatted facts, comparisons, coverage notes and source links without sending platform metrics to a model for arithmetic or consuming provider tokens.

Supported summaries cover the overview, growth, sales, campaigns, rewards, AI usage, subscriptions, operations, retained music performance and attention items. Questions can select today, this Monday-to-date calendar week, the last 7 or 30 calendar days, all retained time and an IANA timezone. AI accounts can rank by model tokens or known estimated cost; estimates, actual VP3 debits, missing prices, unknown usage, shared current balances and funding are labelled separately. Exact record selectors, unsupported periods and unavailable metrics ask for clarification. The report does not infer a cause from a change in totals.

The button sends a normal reporting question into canonical Admin Chat with the displayed period, timezone, ranking and activity cutoff. It preserves an existing unsent footer draft, waits for Chat's ready acknowledgement and retains the draft if opening or composing fails. It appears only when the Admin Agent controls load. Dashboard views alone do not create an Agent, conversation or report.

Typed, fallback and streaming Chat share the same executor. Each read verifies the active account, current Chat/account/Admin permissions, the exact reserved Agent identity and the conversation. Internal platform, AI and music permissions are rechecked before release and whenever a historical report is reopened. Another administrator, personal Agent, Profile Agent, participant or ambient protocol cannot inherit the report scope. Capability discovery also checks current authority and does not load the platform readers for ordinary member Chat.

An explicit report persists only its canonical private Chat turn. The source tables are read-only. Saved assistant prose is a neutral receipt; its bounded evidence is stored in that exact assistant row, bound to owner, Agent, conversation and original question. Browser history gets a permission-checked projection with the raw snapshot removed. Fine-grained revocation withholds the affected sections; complete access revocation hides the report. General model history gets only a neutral receipt, and report turns skip personal Brain/Knowledge archival. Saved snapshots state their original reporting time. A new report explicitly refreshes; retry keys reuse the original reply, including a first turn whose start frame already assigned a new conversation ID. Current source-record views can show later status/deletion changes and do not reconstruct past inventory.

### Report feature acceptance score

The following ten implementation criteria are independently exercised. They describe build acceptance, not a claim that a hosted model or real phone has been tested. Final-head CI and the combined release's hosted checks remain separate release gates.

| Criterion | Acceptance evidence | Points |
| --- | --- | --- |
| Verified figures | Reconciles with canonical currency, reward, AI debit, music and notification sources; no model arithmetic | 1/1 |
| Current authority | Active account and section grants checked before read, response and saved-history projection | 1/1 |
| Exact Admin scope | Personal/Profile/participant/foreign-owner and mismatched conversation requests cannot acquire platform scope | 1/1 |
| Matching periods | Local midnight, Monday-to-date, comparable partial periods, frozen activity cutoff and unsupported-date clarification | 1/1 |
| Source evidence | Server-derived links preserve period, timezone, account and cutoff; fabricated snapshots must match the persisted row | 1/1 |
| Honest limits | Missing costs/usage/sources, current balances, recorded payment modes and MRR coverage remain explicit; no invented cause | 1/1 |
| Private history | Raw evidence removed from browser payloads, revoked sections withheld, neutral model history and no personal archival | 1/1 |
| Responsive controls | Explain at 1280/390/320 px; draft retention, one frame, readiness and blocked-draft handling | 1/1 |
| Safe failures and retries | No source-table writes, no provider calls/debits, bound idempotency and sanitized typed/streaming errors | 1/1 |
| Automated integration | `tests/admin-agent-report-v1.php` exercises actual canonical execution; `tests/admin-agent-report-http-v1.mjs` exercises actual HTTP endpoints and controls; existing regression gates retained | 1/1 |

**Implementation acceptance: 10/10 on the listed build checks**, supported by 90 service checks and 40 checks through actual HTTP endpoints and responsive controls. The PHP report suite runs in the existing PHP 8.1/8.3 and native MySQL jobs; the HTTP/browser suite runs in the existing browser job. No additional workflow or server migration is required.
