# Specialist usage and cost visibility — SM2A

SM2A adds a read-only view of recorded specialist work to the existing Specialists settings tab and Admin > AI Data Usage. SM1 continues to govern specialist selection, package slots, administrator restrictions, personal names, private Souls and the active-only rail.

## Product behavior

The Specialists tab keeps its current package/selection summary. Each specialist gains a compact usage line, including specialists that are currently disabled. Opening a specialist reveals an expandable usage section before the existing editable preferences and Soul controls. Report refresh, period selection and pagination do not save preferences, discard drafts, enable a specialist or alter the rail.

The account report includes all recorded account activity, with separate specialist and funding breakdowns. Admin > Specialists links a selected account to its usage view. Admin > AI Data Usage requires an explicit account selection; its specialist report uses the same renderer and calculation as the owner view.

The default window is the persisted current subscription period. Today, calendar month and all recorded time are separate choices. Report boundaries and timestamps are labelled UTC. A missing, closed or overdue subscription period is displayed as unavailable; the interface does not silently substitute a calendar month.

The shared current balance shows the existing package allowance, remaining package tokens, usable credits, active reservations and balance after reservations. It remains a current balance when a historical reporting window is selected. Unlimited accounts display Unlimited while retaining their actual recorded provider usage and estimates.

## Meaning of each metric

| Metric | Meaning and source |
|---|---|
| Recorded executions | Saved execution receipts from `ai_execution_ledger`. A provider attempt is an execution; it is not necessarily a unique user task. |
| Reported model tokens | Known token subtotal on those execution receipts. Calls with unreported usage remain explicitly unknown. Missing input/output splits are identified separately. |
| VP3 tokens charged | Actual `package_tokens_used + credit_tokens_used` from `ai_usage_ledger`, counted once. Receipt charge snapshots are not the charge authority. |
| Estimated provider cost | Stored USD execution estimates when available. An unknown, pending or unsupported-currency estimate is not displayed as free. This is not a provider invoice or a new debit. |
| Historical subscription debits | Debit records without an exact provider receipt link. Their known model tokens and current-configured-rate cost estimates are listed separately from execution counts and estimates. |
| Current shared balance | Read-only projection of the existing subscription, package, credit and reservation records. It is not a historical balance reconstruction or work-admission decision. |

Funding groups distinguish VP3-funded providers, personal provider keys, HomeServer local inference, local tools, retrieval and unknown funding. A personal-key execution may have a provider estimate without a VP3 token debit. Local execution's recorded zero VP3 provider cost does not estimate the owner's hardware or electricity costs.

Main Agent activity and older records may lack a persisted specialist key. The **Unattributed** bucket preserves those totals without guessing that all such work belongs to Main or any named specialist. A custom name is a display preference; immutable catalog IDs drive usage grouping. Renaming, switching, disabling or re-enabling a specialist does not reset accounting.

## Receipt and debit reconciliation

The report starts with the existing canonical execution/debit projection in `includes/ai-usage-report-v1.php`. Its additional columns are additive; existing report callers keep their established behavior.

VP3 charges are calculated independently from the canonical debit ledger, so the total remains correct during settlement and linking. An exact owner-scoped `cloud_ledger_id` identifies a receipt. A service attempt key is a fallback only while that ledger ID is absent. Case-sensitive comparisons prevent a different attempt from acquiring a debit through database collation.

Only a unique exact match can attribute a charge to a specialist. Missing or ambiguous links stay Unattributed. Trace IDs, display names, scopes, timestamps, model names and coincidentally equal token counts are not matching authority. The report exposes counts for matched, unmatched, ambiguous and unattributed debits.

Direct provider observations can be recorded before their debit is linked. Their hashed per-attempt key cannot reconstruct the random settlement key. During that interval the receipt is one execution and the debit remains a separate historical debit record. Its cost estimate is not added to the execution estimate. Once the exact link is present the historical entry disappears and the canonical charge remains unchanged.

Each selected window applies to the timestamp of the record being measured: execution time for receipt metrics and settlement time for debit metrics. A late settlement can therefore appear in a period's charge total even when its execution occurred earlier. Paginated receipt activity is not a second charge ledger.

## Current balance without maintenance writes

`subscription_ai_balance_readonly_v1()` uses the supplied PDO connection and one UTC clock. It applies the existing allowance, subscription period and boolean unlimited rules, including explicit zero overrides, trial allowances, active grants, credit expiry and reservation expiry. It does not call the write-capable quota selection path.

An overdue locally renewed subscription is marked `renewal_due`; viewing the report does not renew it. Closed paid periods and missing storage are explicit states. Missing schema is never interpreted as unlimited. The response removes subscription/payment metadata and represents unlimited numeric capacity with `null` plus `unlimited: true`, avoiding unsafe integer sentinels in JavaScript.

The report API and admin report page define the server-owned `VP3_SPECIALIST_USAGE_READ_ONLY` constant before bootstrap. That lane preserves the existing authentication, subscription and permission request gates while skipping lifecycle maintenance, contextual-role migration, runtime housekeeping and background boot work. The shared admin header reads saved notifications without reconciling new ones. Notification polling and automatic phone/Agent initialization are paused on this report page. Query parameters cannot select this mode. Normal application requests retain their existing lifecycle and notification behavior.

The composed report opens and closes its own repeatable read-only snapshot when the caller has no transaction. It leaves caller-owned transactions intact. It never creates schema, writes a preference or Soul, cleans a reservation, changes credits, reconciles a ledger, starts provider work or charges an account.

## Access and response contract

`GET /api/specialist-usage-v1.php` accepts these options:

| Option | Accepted values |
|---|---|
| `period` | `subscription` (default), `today`, `month`, `all` |
| `specialist` | `all` (default), `unattributed`, or an exact canonical specialist ID |
| `page` | Positive integer, maximum six digits |
| `per_page` | Positive integer, maximum 50; default 10 |
| `view` | `owner` (default), or `admin` with fresh `ai.manage` authority |
| `user` | Required explicit account ID for the admin view; forbidden in the owner view |

Requests carry the existing session-bound `X-VP3-Owner-Binding` value. The controller fetches current account authority, rejects participant contexts and rechecks authority after reading the report. Production requests also verify the password fingerprint. Owners cannot choose a different account. Authorized administrators may inspect the historical usage of an inactive target without enabling that target or reading its private Soul.

The JSON envelope contains `ok`, `protocol`, `ownerBinding`, a minimal `subject` and `report`. The report contains period, current balance, summary, specialist/funding breakdowns, reconciliation coverage, bounded recent metadata and pagination. Responses are private/no-store. No private Soul content, prompts, API keys, raw subscription metadata, trace IDs or provider request IDs leave this API.

The browser validates the account binding and report shape, cancels superseded reads, discards stale responses, and clears private report data when account/participant context changes. Network or storage failures show a retry state without fabricating a zero total.

## Release boundary

SM2A introduces no new database tables, provider rates, package prices or commission percentages. It does not implement automated package pricing, markup, overage charging or provider invoice reconciliation. Existing package slots, subscription allowances and billing remain authoritative.

The separate [SM2B package pricing preview](../specialist-pricing/README.md) uses explicit administrator-entered commercial assumptions. It keeps its private planning records independent of SM2A's recorded usage, package prices and billing. SM2A's coverage indicators help administrators assess the evidence available when choosing those assumptions; SM2B does not infer missing rates or automatically import a forecast from usage.

See [ACCEPTANCE.md](ACCEPTANCE.md) for the qualification rubric and [SPECIALIST-USAGE-DEPLOY.txt](../SPECIALIST-USAGE-DEPLOY.txt) for deployment instructions included in the full Cloud archive.
