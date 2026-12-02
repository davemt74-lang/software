# GitHub priority and owner calls

## Status and scope

Section 2 implements reviewed owner calls for the persistent PR watches introduced by [PR #1031](https://github.com/davemt74-lang/software/pull/1031). Implementation, local qualification and independent review are complete on the Section 2 branch. Current-head hosted checks, a separate PR, guarded merge and the resulting full production package remain release gates. This document does not claim an installed cron, a production GitHub grant or a live carrier acceptance test.

The owner must enable a policy for a particular watch. Watching a PR, saving a phone number, opening the editor or reviewing a route creates no call consent. Calls stay off by default. The feature uses VP3's existing native Operator transport, consent prompt, recording pipeline and Chat outcomes. It does not add GitHub writes or voice-authorized repository actions.

## Owner experience

Each saved watch exposes **Priority & calls**. The editor saves importance, threshold and triggers while calls are off. To enable calls, the owner explicitly chooses a private Agent, an existing private conversation and an assigned outbound line, reviews the masked owner destination and calling limits, then saves the reviewed policy. Main Agent ID 0 is an explicit choice. A selected Admin Agent retains its separate canonical namespace and current permission checks. There is no automatic Agent, line or conversation fallback.

The review binds the actual owner, GitHub grant, watch revision, policy revision, phone/preferences, assigned line and private route. Reassigning the same line to another Agent requires renewed review, including when the selected conversation belongs to Main Agent. Editing a draft invalidates review. A policy, watch, grant or choice change while the editor is open requires renewed review. A hidden-page late review is discarded. A lost save response causes a state reread; the browser does not retry a mutation or report a speculative success.

The workspace distinguishes the current source observation, local call readiness, native attempt state and actual Chat receipt. A local ready/deferred/blocked projection does not prepare or claim a call. Stale monitoring responses disable controls and identify cached observations; a later GitHub browsing failure does not erase independently refreshed monitoring health. Missing upgrade or phone eligibility leaves normal GitHub browsing available.

Open incidents support acknowledge, bounded snooze and resume with expected revisions. Acknowledge clears snooze, snooze clears acknowledgement, and resume clears both. These controls affect eligibility and never rewrite carrier receipts. Turning calls off remains possible after a route or GitHub grant becomes unavailable. **Pause page refresh** affects the visible page; saved-watch pause/stop and per-watch calls off are durable server controls.

## Priority and incident identity

Priority rules version 1 is deterministic and saved with its component reasons:

| Attention condition | Base score |
| --- | ---: |
| Merge conflict | 75 |
| Failed checks | 70 |
| Changes requested | 60 |

Normal importance adds 0, High adds 15 and Critical adds 25, capped at 100. The default attention threshold is 80. An enabled attention trigger must meet the saved threshold. Explicit **Checks passed** and **Merged** completion triggers are independently eligible regardless of the attention threshold, while still requiring all source, consent, route, timing and frequency checks. “Checks passed” describes discovered check evidence, not complete branch-protection or approval certification.

Attention incidents use owner, watch, head, category and episode. Unchanged failure observations update one episode. Verified recovery resolves it; later regression may open a new episode. A new head or grant supersedes obsolete source eligibility. Ordinary polls preserve acknowledgement, snooze and the owner control revision.

Completion identity is owner, watch, head and milestone. Policy revision and timestamps are not part of its deduplication key. Enabling a policy advances the watch wake generation; only a sufficiently new successful read can satisfy enrollment. The first post-enrollment read can create an explicitly requested already-passed or already-merged completion even though the ordinary watch feed establishes a quiet baseline. An older in-flight observation cannot fulfill new enrollment. A never-prepared completion may requalify using the same incident after verified regression/recovery; any existing native request prevents automatic replay.

## Server execution and authority

The source worker and phone worker have separate responsibilities:

| Stage | Entry point | Result |
| --- | --- | --- |
| Observe | `github-watch-worker.php --once` | Fresh PR state and incident publication in one owner transaction |
| Prepare | `phone-operator-schedule-worker.php --dispatch` | One native request for an eligible incident and a bound Calendar occurrence |
| Verify and reserve | Existing Operator dispatcher with the GitHub adapter | Fresh source proof, current authority and one transport reservation |
| Submit and answer | Existing carrier and signed answer pipeline | Durable acceptance/uncertainty and recorded recipient consent |
| Deliver outcome | Existing native outcome pipeline and strict GitHub receipt pass | Actual receipt in the exact saved private Chat, or retained deferred delivery |

The observer is local SQL inside successful watch publication. It does not prepare a phone request, invoke a model or call a carrier. Webhooks are wake hints only. The Operator sweep consumes open, permitted incidents; temporary local blockers remain visible without fabricating a scheduled request.

Before carrier reservation, the adapter requests a fresh GitHub observation through the existing watch claim, credential lease, fetch and publication path. It respects owner-wide provider backoff and a shared bounded dispatch budget. Source proof binds the exact request, watch, head, grant, incident, policy, authority and persisted observation. Reservation and the final local pre-POST fence recheck current source and route authority under the native owner lock. Client-provided source proofs are never accepted. Failed or expired verification cannot be replaced by an old successful snapshot.

The selected Agent and conversation must be private, active and owned by the exact user. Profile Agents, shared/foreign conversations, retired Agents and unrelated lines are excluded. Current account access, GitHub metadata and Agent-reading permission, proactive GitHub specialist permission, Operator/voice access, recording requirements, owner phone/preferences, assigned line, quiet hours, Calendar availability, frequency limits, idle state and destination opt-out remain enforced. Credential, phone or route changes invalidate the saved binding and require review again.

GitHub owner-call consent is independent of Phone Tracking holder/recipient/device review and email-call enrollment. A paired phone or companion session is not required. The existing **Call me with Chat Canvas updates** checkbox does not authorize GitHub calls. Recorded do-not-call requests still apply to the actual destination. The opening directs the recipient to the owner's signed-in private Chat; private repository details and review actions stay in that workspace.

## Fixed timing and safe uncertainty

Preparation fixes `start_epoch`, a dial deadline at most 300 seconds later, the permitted talk duration and an outer end. The deadline is shortened when necessary so the full call fits the owner's hours and Calendar availability. The outer end equals dial deadline plus the captured maximum duration. Waiting for a later cron pass does not spend the conversation allowance.

Final transport admission fixes `call_expires_epoch` from the admission clock and permitted duration, within the outer end. Carrier response latency cannot extend it. Before submission, admission uses the dial deadline; accepted callbacks use call expiry. Neither polls nor transient retry reasons reset the clocks. An expired prepared request becomes missed and retains its last blocker.

The request projects **prepared**, **submitting**, **submitted**, **uncertain**, **blocked**, **missed** and **ended**. Prepared does not mean submitted. A reserved submission is not confirmed carrier acceptance. If provider acceptance is uncertain, or a process dies after durable reservation without a confirmed safe pre-POST veto, the same incident is not automatically redialed. A temporary blocker known to occur before transport can defer the same request within its original deadline. Repeated polls, webhook deliveries and policy edits cannot create a second automatic request for a consumed incident.

Native carrier attempts remain the transport authority. Acceptance is committed before strict Chat notice delivery, so an unavailable saved conversation cannot roll back a successful call. Pending/deferred receipt fields retain delivery work; only an actual positive message receipt supports “delivered.” There is no fallback conversation. Immutable request owner/event/start bindings classify callbacks, recordings and history even after watch removal, policy withdrawal or mutable Calendar metadata changes. Revocation limits continued content without erasing accepted or uncertain facts.

Receipt cleanup can finish for a suspended owner without admitting new calls or processing. A valid signed recording completion retains its original consent and provider facts even after source removal, repeated revoked callbacks or lost Chat availability. New recording processing checks the exact original private Chat, actual call Agent and current processing permission before media fetch, transcription or analysis, and again at commit boundaries. Historical recording authority does not require a new GitHub grant. If processing permission has changed, the terminal receipt remains recorded without starting a new processing job.

## Storage and upgrade

| Table | Responsibility | Retention |
| --- | --- | --- |
| `agent_github_escalation_policies_v1` | Explicit per-watch consent, triggers, priority, reviewed route and enrollment generation | Removed with its saved watch |
| `agent_github_incidents_v1` | Durable category, episode/work key, score reasons, source identity and owner controls | Preserved when a watch/policy is removed |
| `phone_agent_github_call_requests_v1` | Bound native identity, fixed deadlines, actual request state and strict Chat receipt | Preserved when a watch/policy is removed |

Incident and request history has no watch/policy cascade. Owner-account deletion may cascade. All reads and mutations are owner scoped. State projections redact current GitHub source facts after grant loss while retaining permitted native receipt history. Public reasons are fixed allowlisted codes; internal destination hashes, binding data, credentials and source proof never reach the browser.

`agent_connections_install_v1()` calls the additive escalation schema installer once. `upgrade.php` includes real readiness for all three tables, so an otherwise current installation still exposes Database Upgrade when one is absent. API readers and workers do not autoinstall or grant consent. The installer creates no policies, incidents or calls. The actual Upgrade fixture exercises the production schema through the canonical connection hook while isolating its legacy MySQL-only dependencies.

## API and browser boundary

`api/agent-github-v1.php` adds `escalation_state`, `escalation_review`, `escalation_save` and `incident_control`. It retains POST/JSON bounds, exact owner identity, CSRF, action-specific field allowlists and private/no-store responses. Enabled saves forward expected watch, GitHub, policy and route-binding revisions into the transactional service. Disabled saves may preserve/update priority and triggers without claiming new route consent. Review returns only the native binding's public projection.

The UI renders provider and reason text as text, checks link origins, invalidates reviewed consent on key changes and rereads durable state after uncertain mutations. Mutation requests are not cancelled merely because a view generation changes. Private source snapshots clear promptly on observed authority loss. The inline editor and incident controls retain the existing header/sidebar and one main content scroller on desktop and mobile.

## Qualification and release gates

The existing `package-entitlements-v340.yml` workflow covers these suites without adding a separate workflow:

| Suite | Coverage | Database/runtime |
| --- | --- | --- |
| `tests/agent-github-escalations-v1.php` | Policy authority, enrollment, scoring, episodes, controls and source revalidation | SQLite and native MySQL |
| `tests/agent-github-owner-call-v1.php` | Native preparation, exact routing, fresh proof, transport/answer/recording/receipt lifecycle and fault handling | SQLite and native MySQL; fake external providers |
| `tests/agent-github-owner-call-race-v1.php` | Real owner locks, overlapping dispatch, current revisions, reservation and crash boundaries | Native MySQL/MariaDB; explicit SQLite skip |
| `tests/agent-github-escalations-http-v1.mjs` | Actual PHP controller and browser, real local route binding, source worker, incidents and native request projections | SQLite plus Chromium; fake provider transports |
| `tests/upgrade-database-connection.php` | Missing-table readiness, canonical real-schema installation, read-only GET and no fabricated call authority | SQLite with isolated legacy dependencies |

Existing GitHub browse, watch, webhook and Admin connection journeys remain regression gates. The browser fixture exercises private choice filtering, exact CSRF/owner/revision contracts, disabled-save behavior after access loss, stale/hidden review invalidation, uncertain-save reread, real incident controls, prepared/uncertain receipts, missing upgrade and mobile overflow. No test performs a live GitHub mutation, live model request or live carrier call.

Local acceptance completed with 67 escalation service cases on each database, 103 native lifecycle cases on SQLite and MariaDB, 31 native MariaDB race cases, 120 real-controller/browser checks and 211 Upgrade checks. Existing owner-email calls (53), recording processing (63), ordinary contact call boundaries (23), watch/browser/Admin journeys and the canonical connection installer also passed their relevant regressions. Independent backend and native reviews found no remaining scoped blocker; hosted MySQL 8 and the full PR checks still gate merge.

Release is gated by independent review, the relevant local suites, all required hosted checks on the published head, and a guarded merge. The production workflow includes all three new runtime files and the deployment TXT, and records feature/worker names plus the exact merged commit in `VP3_RELEASE.json`. Deployment instructions are in [GITHUB-OWNER-CALLS-DEPLOY.txt](GITHUB-OWNER-CALLS-DEPLOY.txt). Installed cron health, a real App grant, line readiness and a separately authorized live owner call remain distinct operational acceptance facts.

The following section adds `/github` Chat search/multi-select, persistent conversation watch cards and final combined release proof; see [github-watch-roadmap-v1.md](github-watch-roadmap-v1.md).
