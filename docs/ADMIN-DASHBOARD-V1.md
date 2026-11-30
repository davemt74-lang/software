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

Today, seven days and thirty days start at local midnight in the selected IANA timezone. UTC query bounds are inclusive at the start and exclusive at the snapshot instant. Comparisons shift the same local calendar period, including a partial last day. All-time has no invented prior period. Inventory, statuses and balances are current; the dashboard does not claim point-in-time historical inventory.

Among the displayed top ten AI accounts, a usage-rise observation requires at least 10,000 reported model tokens and at least twice a nonzero comparable prior period. It links to account records for the same dates. This is a review signal, not an abuse determination, budget enforcement or an all-account anomaly detector. Zero prior usage is displayed without an infinite growth percentage.

## Access and source records

Reports require fresh active `admin.access` and reject participant context. Platform-wide business/operations records additionally require the internal Admin role and `users.manage`. AI records require the internal Admin role and `ai.manage`. Music uses `listening.view`. Authority is checked again before returning results. A revoked section is removed; record views fail closed.

`/admin/platform-records.php` provides allowlisted, read-only projections, matching periods, status filters, stable 25-record pages and exact record links. Usage records require both origin and ID because execution/debit IDs can overlap. The views omit prompts, private workflow goals, payer/recipient details, raw metadata, credentials and provider request IDs. They contain no retry or account-change actions. The existing section workspaces remain the place to perform authorized management actions.

Reports use one consistent read-only MySQL snapshot, reject caller-owned transactions and use the same PDO connection as authority helpers. Source exceptions and incomplete schema yield explicit unavailable states; no false zero is substituted. Exact counters reject values beyond JavaScript's safe-integer range. Music retains its own documented coverage semantics.

## Scoring and release evidence

Each section uses ten acceptance criteria: current authority, source definitions, date boundaries, honest comparisons, missing-data behavior, useful drilldowns, private-field exclusion, responsive layout, non-mutating reads and automated verification. Current local score: **9/10 for each section**. Source, authority and browser checks pass; the last point is reserved for final native CI and hosted acceptance with real records, model response and the paired PWA. Scoring does not replace those observations.

| Section | Local evidence | Hosted acceptance remaining |
| --- | --- | --- |
| Dashboard data and source records | `tests/admin-dashboard-v1.php`: 80 assertions on SQLite with query-only reads; the same suite is registered for native MySQL | Verify coverage and query latency with the production dataset |
| Dashboard pages | `tests/admin-dashboard-browser-v1.mjs`: actual controllers/templates, desktop/390/320 px layouts, pagination, origins, filter navigation, private-field canaries, delegated access and retained Agent draft | Check deployed default timezone and real account balances |
| Separate Admin Agent | `tests/admin-agent-v1.php` and `tests/admin-agent-browser-v1.mjs`: per-owner identity/history, personal-default isolation, first use, ready handshake, recent/new chat and role revocation | Confirm a real hosted model response under the Admin identity |
| Phone notification activation | `tests/phone-push-delivery-v1.php`: contact normalization, permissions, schema/keys and failed-form behavior; existing push/browser regressions | Save production configuration and confirm an actual paired iPhone/PWA receives and opens a notification |

CI runs are required on the final PR revision. A passing synthetic device receipt is not a claim of actual background delivery to a phone. No deployment or real provider call is performed by these tests.
