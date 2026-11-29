# SM2B package pricing preview contract

SM2B is an administrator planning tool. It saves pricing assumptions independently of package prices, specialist entitlements, subscriptions and accounting. It does not apply a price, charge an account, infer provider rates or make a provider request.

## Model

Use an aggregate monthly estimate for included operating specialists, a shared monthly overhead estimate, and a monthly compute estimate for each extra specialist slot group. Coding and App Suggestions share the Coding group. Model regular customer packages; explicitly exclude the administrator-only Development group. For a configured finite allowance, model N = min(included slots, eligible customer groups). The low/high scenarios use the N least/most costly eligible groups. These are selection scenarios using administrator assumptions, not guaranteed spending bounds. When N > 0, every eligible group needs an explicit estimate. Blank is unknown; zero is valid. Included compute and shared overhead also require explicit values.

Commercial methods are mutually exclusive: fixed_fee = cost + fixed monthly fee; markup = cost * (1 + rate); margin = cost / (1 - rate). Margin must remain below 100%. Do fixed-point integer arithmetic and round the final preview price upward to cents. Monthly USD planning is the initial supported scope. Other configured currencies, trial packages and missing finite slot policies have explicit unavailable states. Annual package prices are informational and never extrapolated from monthly usage.

Raw assumption keys:

- included_compute_monthly: decimal string or null
- shared_overhead_monthly: decimal string or null
- extra_group_compute_monthly: map from canonical slot group to decimal string or null
- commercial_mode: fixed_fee, markup, margin, or null
- commercial_rate_percent: decimal string or null
- fixed_fee_monthly: decimal string or null

Empty strings mean null. Money accepts at most six decimal places, percentages at most two. JSON floating point numbers, exponents, negative values, malformed keys and excessive amounts are rejected. Partial drafts may be saved. No nonzero defaults are installed.

Pure functions in includes/agent-specialist-pricing-v1.php:

- vp3_specialist_pricing_normalize_assumptions_v1(array $raw): array
- vp3_specialist_pricing_export_assumptions_v1(array $normalized): array (canonical raw values for editing/storage)
- vp3_specialist_pricing_calculate_v1(array $normalized, array $context): array

Normalized values contain version=1, currency=USD, included_compute_monthly_micros, shared_overhead_monthly_micros, extra_group_compute_monthly_micros, commercial_mode, commercial_rate_bps and fixed_fee_monthly_micros. Null remains null.

Calculator context keys: currency, slots_configured, extra_slot_limit, eligible_groups (canonical group IDs), monthly_price_cents, annual_price_cents, is_trial. The server reads authoritative currency and saved package context. An enabled slot row with null/invalid limit is unconfigured, not zero.

Calculator output: status (ready, incomplete, unconfigured_package, unsupported_currency, unsupported_trial, out_of_range), currency, period=month, missing_fields, scope (configured_slots, modeled_slots, eligible_groups, excluded_groups, selection_basis=full_capacity), cost (included_compute_micros, shared_overhead_micros, extra_low_micros, extra_high_micros, total_low_micros, total_high_micros, low_groups, high_groups), price (low_cents, high_cents, commercial_mode, rate_bps, fixed_fee_micros, contribution_low_micros, contribution_high_micros, rounding=ceil_cent), comparison (monthly_price_cents, annual_price_cents, annual_available, delta_to_low_cents, delta_to_high_cents, current_contribution_low_micros, current_contribution_high_micros). Price contribution uses each scenario's rounded price minus that same scenario's modeled cost. Current-price contribution low uses the highest modeled cost. Outputs that cannot be calculated remain null.

## HTTP contract

Endpoint: /api/specialist-pricing-v1.php. Current active account.access and users.manage authority is required. Delegated package managers are allowed. Private participant contexts are denied. Existing session/password fingerprint, owner binding, and POST CSRF are enforced. Responses are JSON, private/no-store, nosniff. Errors use {ok:false,error,message}; safe HTTP statuses include 401/403/404/405/409/415/419/422/503.

GET query: package_id only, integer or decimal string; 0 means an unsaved new package. Send X-VP3-Owner-Binding.

POST application/json common fields: action, package_id, ownerBinding, csrf_token. Binding and CSRF may instead use X-VP3-Owner-Binding and X-CSRF-Token. Maximum JSON body: 16 KiB. Reject unknown fields, conflicting query data and malformed structures.

- preview: adds assumptions and optional draft. It reads and calculates only.
- save: adds assumptions, revision (saved-plan revision), package_revision (saved source-package revision). It accepts no draft or billing fields and writes only that package's planning setting. package_id must be positive.

Optional preview draft exact keys: extra_slot_limit (whole-number string or null/blank), eligible_groups (array of canonical group IDs), monthly_price_cents and annual_price_cents (whole-number strings/integers), is_trial (boolean). Only supplied fields override the saved context for calculation. Currency is never client-selectable. This object cannot be sent to save. It cannot change live package data.

All successful responses have:

- ok=true, protocol=specialist_pricing_v1, ownerBinding
- package: id, name, revision, plus the saved calculator-context fields
- plan: saved (boolean), revision, currency, saved_at (UTC string/null), assumptions (canonical raw editing values)
- catalog: array of {id,label,admin_only} for canonical extra slot groups
- preview: calculator output
- preview_context: exact context used for the calculation
- uses_package_draft: whether preview context differs from saved package context

Load returns a calculation using saved assumptions and saved context. Preview returns the entered assumptions' result without storing them. Save returns the newly saved assumptions and a calculation against saved package context; the UI may immediately recalculate with its untouched package-form draft.

## Storage and concurrency

Use the existing settings table under specialist_pricing_v1.package.{numeric package ID}. Strictly read/validate the versioned JSON; missing differs from corrupt/unavailable. The document stores canonical raw assumptions, currency, revision nonce, actor ID and UTC saved time. A plan revision hashes the entire exact stored value with its package ID. The package revision includes prices, slot policy, eligible groups, trial state and currency.

Save owns one transaction and locks the package before the actor, matching the package editor. MySQL saves use READ COMMITTED for that transaction, avoiding shared absent-key gap locks between different packages. Recheck current permission/password authority, compare both revisions, and write only the derived planning key. New-plan races serialize on the package row. Stale revisions return409 and never overwrite local drafts. A missing package returns404. Existing package duplication does not implicitly publish/copy commercial assumptions; the new package starts with an empty planning draft.

The API uses the server-owned VP3_SPECIALIST_PRICING_REQUEST bootstrap flag to skip automatic lifecycle/housekeeping while retaining authentication and access gates. GET/preview work with SELECT-only database authority. Save has the narrow explicit planning write. The existing package editor remains its normal editor; this feature does not claim that all unrelated package-page activity is read-only.

## Interface

Add a pricing-preview disclosure after Extra-value specialists inside the existing package modal. Keep one existing modal scroller and responsive 320px/390px/desktop layouts. Separate Preview and Save assumptions buttons use the independent API and never submit the package form. No apply-price control. Preserve every package-form edit and planning draft when reviewing saved assumptions, previewing, handling a save failure or revision conflict, and receiving delayed responses. A page reload does not persist unsaved drafts. Distinguish saved/unsaved assumptions, changed preview inputs, unsaved package context, missing estimates and explicit zero. New packages can preview; save assumptions after the package exists.

Use exact labels for USD/month, included/basic compute, shared overhead, each eligible group, commercial formula, current saved/entered package prices and annual informational price. Explain full-capacity group scenarios and the Development exclusion. Assumption saves never change package prices or specialist limits. On account/authority changes, clear private report data and disable stale controls.
