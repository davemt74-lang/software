# Specialist package pricing preview — SM2B

SM2B helps package managers compare explicit monthly compute assumptions with a proposed VP3 fee, markup or target margin. Open **Admin > Packages**, edit a package and expand **Specialist pricing preview** below its extra-specialist controls.

The existing package editor remains responsible for actual monthly/annual prices, AI allowances and specialist eligibility. **Preview** calculates a scenario; **Save assumptions** saves the separate planning draft for that package. Neither action submits the package form or changes billing. A new package can be previewed before it is saved, then its assumptions can be saved after the package exists.

## Entered assumptions

All amounts are explicit administrator estimates for one account over one month. SM2B installs no provider rates or nonzero defaults and does not import an account's usage history as a forecast.

| Input | Meaning |
|---|---|
| Included specialist compute | Aggregate monthly estimate for the package's included operating specialists |
| Shared overhead | Other monthly costs included in this model, entered separately to avoid silently omitting them |
| Extra-group compute | Monthly estimate for each eligible extra-specialist slot group |
| Commercial method | Fixed monthly VP3 fee, percentage markup on modeled cost, or target margin on modeled price |

A blank value means unknown. An explicit zero means the administrator has chosen zero for that assumption. Partial drafts can be saved. Every eligible customer group needs an estimate when the modeled package includes at least one extra slot. Estimates for currently ineligible groups can be retained for later editing.

Money accepts decimal text with up to six decimal places; percentage rates accept two. Calculation uses exact integer micro-dollars and basis points. The final price is rounded upward to cents. Inputs and outputs are bounded by the existing package price representation; overflow is reported as unavailable rather than clamped or wrapped.

## Slot and selection scenarios

Extra slots are enabled specialist capacity. They are not a monthly count of executions, tokens or newly purchased agents. SM1 continues to enforce slot selection and eligibility; SM2A continues to report recorded usage and actual VP3 token debits.

The preview models the full usable capacity: the smaller of the configured slot limit and the number of eligible customer slot groups. Coding and App Suggestions share one Coding estimate and one slot. Agent Development is an administrator-only specialist and is explicitly excluded from regular customer pricing scenarios.

The lower-cost scenario selects the least costly eligible groups; the higher-cost scenario selects the most costly eligible groups. Both use the same full modeled capacity. These are alternative selections using entered assumptions, not guaranteed bounds on real provider spending. Frequency, provider choice, model choice and actual work can change real costs.

A missing finite slot policy is unconfigured, not zero. An explicit zero-slot package can be modeled from included compute and overhead without extra-group estimates. Renaming a specialist does not create a new cost group.

## Commercial calculations

Let C be the scenario's modeled monthly cost, F a fixed monthly fee, m a markup percentage and g a target margin percentage:

| Method | Modeled monthly price |
|---|---|
| Fixed fee | C + F |
| Markup on cost | C × (1 + m / 100) |
| Target margin | C / (1 − g / 100) |

Only the selected method applies. A margin must remain below 100 percent. Zero percentages and a zero fixed fee are valid explicit choices. Displayed VP3 contribution is the rounded scenario price less that scenario's modeled cost. It is a modeled amount before any costs omitted from the administrator's assumptions, not a booked commission or realized profit.

For example, suppose an administrator enters $4 of included compute, $1 overhead, and eligible extra-group costs of $2, $3, $6 and $10, with two included slots. The modeled monthly costs are $10 and $21. A 25% markup produces $12.50–$26.25; a 25% target margin produces $13.34–$28.00 after cent rounding; a fixed $3 fee produces $13.00–$24.00. These numbers illustrate the formulas and are not installed prices or provider-rate estimates.

## Existing prices, currency and trials

The preview compares its monthly scenarios with the package's saved price or the explicitly labeled unsaved price in the editor. It can show a negative contribution at the current price; it never replaces that price automatically. The annual price is shown as information, using existing subscription rules for availability. No annual usage forecast, automatic annual discount, weekly billing or one-time billing is introduced.

The initial calculation scope is monthly USD planning. Currency comes from the existing server billing configuration. Other currencies and trial packages have explicit unsupported states; USD estimates are never relabeled as another currency. Trial-day costs and subscription resets are outside this monthly planning model.

## Independent saves and current authority

The saved plan is a versioned record in the existing settings table under a package-derived private key. No new migration is needed. Package duplication starts with an empty planning draft; it does not implicitly copy or publish commercial assumptions.

Every API request verifies the current active account, account access, package-management permission, session binding and password fingerprint. Delegated package managers use the same `users.manage` authority as the existing package editor. POST requests also require CSRF protection. Participant contexts are excluded.

Saving checks both the planning revision and the source-package revision. If another manager changes the assumptions or relevant package settings, the stale save is rejected and the local draft remains available for review. Package-row locking serializes competing first saves. MySQL writes use a per-transaction READ COMMITTED isolation level so different packages do not compete for a shared missing-settings-key gap. No global database isolation setting changes.

GET and preview use a read-only snapshot and work with SELECT-only database credentials. After leaving that snapshot, authority and package identity are checked again. The API's server-owned bootstrap mode skips automatic lifecycle and housekeeping. An explicit save changes only its planning setting. The normal package editor retains its existing behavior.

Planning records are excluded from the general Chat database-context reader, including administrator Chat. The dedicated authorized API exposes only the model and package fields needed by the interface. It does not expose private Soul text, prompts, API keys, raw subscription records or internal planning-author metadata.

## Qualification and release

See [ACCEPTANCE.md](ACCEPTANCE.md) for the six-section rubric and [CONTRACT.md](CONTRACT.md) for exact fields and HTTP behavior. The existing specialist workflow runs the calculator on PHP 8.1/8.4, actual SQLite/MySQL HTTP requests, native concurrency checks, focused browser scenarios and the real package editor against MySQL. Browser screenshots are retained with CI.

The full Cloud archive includes `docs/SPECIALIST-PRICING-DEPLOY.txt` and the `SM2B-private-package-planning-v1` release marker. Release qualification requires successful checks for the exact candidate and merged commit, plus an archive whose shipped source hashes match that merged tree. Packaging does not update a live installation.
