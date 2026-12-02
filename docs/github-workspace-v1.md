# GitHub Connections, PR tracking and Canvas repository links

## Delivered behavior

GitHub is an account connection under Connections. A platform administrator registers a public, read-only GitHub App once; each member installs it on selected repositories and completes their own PKCE sign-in. The native `agent_connections_v1` store encrypts the rotating user credentials. A per-owner policy restricts repository IDs, metadata updates, specialist reading and explicit source previews independently. There is no shared personal access token form or repository write endpoint.

Admin → Agent Development → Pull requests tracks current PR heads, latest workflow attempts, check runs, commit statuses and review changes. The main Admin dashboard summarizes watched/recent PRs. Refreshes are serial, visible-page only, bounded and rate-aware. The percentages count finished discovered checks, not elapsed time or release authority. Unknown, incomplete, changing or unavailable evidence cannot establish passing status. Platform investigations stage an exact-head request in the existing Development revision form; its Off/Outline/Code & stage modes, worker base, epochs and approval controls still apply. The platform worker currently targets `davemt74-lang/software`; another repository can be tracked but cannot mint a VP3 development candidate.

The member GitHub workspace now supports explicit persistent PR watches. A separately configured CLI worker checks them with every browser closed. Signed App webhooks only wake current permitted watches; bounded scheduled reconciliation recovers missed deliveries. Watch and credential leases, revision checks and current grant checks prevent paused/replaced work from publishing. Encrypted observations, last successful checks, next due times and worker health are visible in the workspace. See [the background deployment note](GITHUB-WATCHES-DEPLOY.txt) and [approved feature sequence](github-watch-roadmap-v1.md).

Members have a GitHub workspace for their own permitted repositories. The optional GitHub specialist uses the existing specialist catalog, package allowance, user activation, activity mode and private Soul. Recent saved observations can be supplied to Top of Mind; their source revision excludes observation timestamps so an unchanged refresh cannot continually supersede an assessment. General discovery reports partial coverage rather than claiming a complete repository scan. GitHub status facts do not create a second coding executor.

With update permission, the first observation establishes a quiet baseline. New failed/passed checks, conflicts, requested review changes and merges generate a deduplicated owner feed. Generic notifications reveal no private repository content. Proactive Chat notices additionally require specialist and Agent-reading permission. Administrators use an existing separate Admin Agent conversation and never fall back to personal Chat. Other members use their existing private default Agent/system Chat. Public Profile Agents are excluded. Polling does not create an Agent, conversation, model job, deployment or call. Frontend administrators can see a milestone card above the footer; the existing coding investigation and private workspace provide the details.

A saved Coding Canvas version can attach one enabled repository, branch and verified commit. Links are bound to the owner, Agent, Canvas version/source hash, current connection and policy. They can be detached without changing app code or data. A separate permission enables explicit UTF-8 file previews up to 40 KB from the pinned commit. Previews are inert text. Staging a coding request preserves an existing typed request and makes no automatic import, execution, push or merge.

## Authority and recovery

- OAuth state is account/session-bound, expiring and consumed once; App changes and moved grants fence late responses.
- Access and rotating refresh credentials use native encryption. Refresh is owner-leased and compared again before save. An uncertain rotation requires reconnect rather than replaying a consumed refresh token.
- Every outbound repository read verifies its numeric repository identity and rechecks current owner/connection/policy authority afterward. Observed access loss withdraws derived evidence and older Canvas links.
- Reconnect starts with no selected repositories and no Agent/source permission. Policy saves require the current revision. An expired or replaced App connection can still be disconnected using its current owner-bound revision.
- Browser generation/abort guards discard old account, repository, page or Canvas responses. Permission failures remove stale private content; transient failures retain only explicitly stale observations.
- No request handler installs tables. Database Upgrade supplies the existing native connection store and the other merged features' tables.

## Installed setup

See [the deploy note](GITHUB-CONNECTION-DEPLOY.txt). A real GitHub App has not been registered by this change. Live GitHub consent, installation grants and provider rotation must be accepted after deployment with that App. No live deployment or phone call is part of qualification.

The GitHub Admin page uses the shared Admin shell and native Admin Agent footer. It separates platform App registration from the administrator's own GitHub account. Connect GitHub opens a same-owner settings modal; user authorization runs in a separate GitHub popup. A session-bound attempt and exact-origin/source checks signal completion without exposing provider credentials. The browser rereads owner-bound server state before displaying success; saving repository access or disconnecting refreshes the Admin summary. The existing connection page remains a direct-link and no-JavaScript fallback. A GitHub-specific public-origin setting lets administrators repair missing site.base_url without changing other providers or writing config.php. Callback paths include the configured application subfolder. Invalid setup cannot publish a registration manifest or interrupt rendering of the rest of Admin.

## Evidence

- `tests/github-admin-setup-v2.php`: 19 cases covering callback setup, canonical HTTPS origins, current administrator authority, stale changes and subfolder installs.
- `tests/github-admin-connect-browser-v2.mjs`: 48 journeys through the actual Admin shell, registration/callback controllers, authorization popup, repository save/disconnect, retries, session changes, secondary workspace links and desktop/mobile sizing. Provider responses use an isolated fixture; this does not claim a live GitHub App was registered.
- `tests/agent-development-github-v1.php`: 72 cases, SQLite and native MariaDB.
- `tests/agent-connection-github-v1.php`: 55 cases, SQLite and native MariaDB.
- `tests/coding-canvas-github-v1.php`: 25 cases, SQLite and native MariaDB.
- `tests/agent-github-specialist-v1.php`: 16 cases with real specialist entitlement/activation, source revision stability and private Chat delivery.
- `tests/agent-github-http-v1.mjs`: 37 controller/browser cases, including real callback/session consumption, a fixture OAuth transport, account switching, desktop/mobile tracking and native investigation drafts.
- `tests/coding-canvas-github-http-v1.mjs`: 21 real-controller/browser cases, including inert previews, typed-request preservation, version isolation, revocation and mobile fit.
- Retained Development (60), Admin Agent (24), Admin reports (93), Admin dashboard (81), specialist management (82), coordination rules (29), source triggers (12), unified brief, member header, capability inventory, Dashboard browser and Canvas recovery suites passed locally.

The existing Package Entitlements workflow runs the GitHub service/controller/browser coverage; its native MySQL job runs the tracker, connection and Canvas suites. No additional workflow or permission bypass is introduced. Hosted current-head CI and final merged-main qualification remain required before the combined release.

Hosted qualification exposed two integration issues: the minimal owner-control DOM does not implement inline style objects, so the new source preview styles live in the stylesheet; and a synthetic gesture held for three extra accepted frames could exceed the existing 400 ms tap limit on loaded runners. The gesture browser fixture now advances on the actual debounced pointer observation, retaining the unchanged recognizer, timing limits and all dispatch assertions. All 16 Profile owner-control and 15 gesture browser journeys pass locally, including the existing 70 ms inference case.
