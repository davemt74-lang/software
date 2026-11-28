# Artist performance assistant

## Purpose and current state

Section 2 of the [approved sequence](NEXT-SECTIONS.md) brings existing Music
Workspace reports into private Agent Chat and Top of Mind. The implementation
reuses the dated analytics and all-retained-history readers. It adds immutable
report snapshots and exact review links, without another listening ledger,
mutable counters, royalty calculation or interpretation of YouTube channel data.

The implementation is locally verified. Hosted native MySQL, Chromium/WebKit,
visual review and exact release qualification remain required. GitHub Actions
currently reports an account billing/spending-limit block before affected jobs
can start. No unexecuted gate is counted as a pass and no live migration or
deployment is performed by this development change.

## Identity, authority and source reuse

`includes/music-performance-v1.php` owns report creation, immutable reads,
render acknowledgments and the compact Last report projection.
`includes/music-performance-chat-v1.php` owns the constrained model plan,
deterministic response, exact replay and pre-insert assistant binder.
`includes/agent-music-performance-runtime-v1.php` adapts the real typed and
NDJSON transports and reprojects retained Chat messages.

Every use requires an active current account, an owned named Agent or the
owner's System Agent, and a positive private Chat. Current manageable workspace
permission and workspace enablement remain authoritative. Named Agents also
require the requesting account's `music_performance` resource policy for that
exact workspace. That policy does not confer workspace access. Participant and
Profile Agent contexts cannot impersonate the owner's private Chat.

The service rechecks current workspace ownership, selected recording/album/site
relationships, the original Chat and bound messages. Source or grant loss clears
the projected answer, metrics and actions. A saved hash is evidence identity,
not authorization. Global platform listening permission, personal listening
history, HomeServer library access and website analytics are separate scopes.

## Report scope and honest coverage

Dated reports call the existing `music_analytics_v1_report` reader. They retain
the canonical session-start cohort, inclusive absolute start/end dates,
reporting timezone and at most 366 dates. The same native/provider/legacy
channel rules and audience/test-traffic distinctions apply. Recording, album
and site filters keep their exact canonical identities. Ranking follows the
canonical listening-time/starts order and exposes a fixed first 20 with the
complete result count and remaining-page disclosure.

Totals call `music_listening_totals_v1_report`. They cover all retained measured
history and explicitly do not claim complete lifetime history. Their supported
selectors are only workspace, native/provider/all channel and traffic. Date,
timezone, song, album, site and external paging fields are rejected instead of
silently discarded. Totals retain the qualified-play/listening-time ranking.

Both projections preserve playback requests, starts, qualified plays, accepted
listening time, completion counts and known-duration denominator. A qualified
play follows the existing ten-second rule; completion follows the existing
80-percent known-duration rule. Unknown completion stays unknown. Legacy
listening and service byte/request usage remain separate. Measured sessions are
not represented as unique people, streaming income or YouTube channel analytics.

Conversation plans can select an exact workspace ID or unique exact name.
Missing or ambiguous scope requests clarification. Relative 7/30/90-day windows
resolve once using the current user's canonical reporting timezone; retries
retain the original absolute dates. Explicit invalid timezones are rejected.
Filtered reports carry bounded canonical labels even when they have no sessions.

## Immutable request and Chat delivery

The additive `music_performance_results_v1` table stores one bounded immutable
snapshot, exact scope/provenance, request identity, result hash, server generation
and private render-proof nonce. Canonical report readers run outside the short
write transaction; authority is checked again before committing the snapshot.
Runtime reads never create schema.

A request UUID binds the owner, Agent, API-versus-Chat kind and frozen request.
For Chat, the original requested conversation ID, including literal zero, and
exact trimmed query are immutable. The newly created positive Chat and user
message are provenance, not a replacement retry identity. A changed query,
Agent or original Chat conflicts instead of reopening a different report.

Typed and NDJSON entry points attempt existing-only recovery before creating a
Chat, saving another user turn, classifying or aggregating. An interrupted
snapshot with no bound assistant is recoverable. The shared binder locks the
snapshot before invoking the assistant persistence callback, verifies its opaque
marker and commits the assistant insertion and binding together. Normal and
recovery paths use that same binder. Deleted bound messages are unavailable;
they are never recreated as an interrupted delivery.

The binder returns the original canonical Chat and message IDs if simultaneous
initial attempts meet the same saved request. A concurrently created transient
Chat is not treated as the snapshot's origin. This change does not broadly
delete independently created Chat context or attachment records.

Persisted assistant messages and voice caches contain generic receipt text and
opaque scope/reference/hash markers, with no figures or review proof. Retained
history is reconstructed through current authority at the final completed-page
boundary. Model history retains only a generic report receipt, not report
figures; exact figures remain behind the current-access reader. Live replies
recheck their snapshot after outer authority callbacks before returning content. The exact original request
can recover its still-valid original proof; expiry is never extended and an
expired proof does not prevent an otherwise authorized snapshot read.

## Rendering, Last report and native destinations

The Chat controller reads the exact snapshot before displaying metrics. It
acknowledges a matching live proof only after rendering the current owner,
Agent and Chat snapshot. Ordinary reads, history and Top of Mind polling do not
acknowledge or aggregate. The label Last report means the highest server
generation with a valid render acknowledgment; it does not claim the user read
or approved every figure. A delayed retry cannot promote an older report.

Refresh is explicit, retains every selector and allocates a new frozen request.
Uncertain retries reuse the exact UUID and body. Account, Chat, Participant or
CSRF changes remove delayed results and stale figures from the enclosing answer.

Open report uses `music-performance-report-destination-v1.php` to produce and
parse exact native Music Workspace links. Duplicate, unknown, missing or
incompatible parameters fail closed. The destination hydrates the supported
controls before fetching and verifies the response's complete normalized scope.
Exact valid selections outside initial option lists remain selected. A linked
arrival loads its intended dated or totals panel; the other panel waits for an
explicit refresh.

## Ten acceptance criteria

| # | Criterion | Evidence and current state |
| --- | --- | --- |
| 1 | Canonical metrics and ranking, with no parallel listening ledger | SQLite service equality against both canonical readers; local pass |
| 2 | Exact current owner, Agent, private Chat and workspace authority | Service/API policy, ownership, relationship, revocation and stale-projection cases; local pass |
| 3 | Precise dated/totals selectors and honest coverage | Strict plan/API cases, timezone precedence, zero-result labels and native destination scope; local pass |
| 4 | Explicit immutable snapshots and unchanged retry meaning | Frozen request/hash, literal CID0, scope conflicts and no repeat aggregation; local pass |
| 5 | Typed and voice delivery recover the original result | Actual HTTP routes and database-triggered assistant-insert/bind-update failures; local pass |
| 6 | Saved history remains private and current | Opaque persistence/cache, current reprojection, deleted-message denial and proof expiry; local pass |
| 7 | Last report reflects the exact rendered generation | Actual render-proof/retry ordering, compact polling, no read side effects and delayed-client cases; local pass |
| 8 | Accessible desktop and narrow-screen journeys | Chromium/WebKit at desktop, 390px and 320px, real controls/contrast and final screenshot review; pending |
| 9 | Native database races and shared integration remain correct | Native prepared MySQL, separate processes/connections, PHP 8.1/8.3 and applicable regressions; hosted gate pending |
| 10 | Exact final source, qualified merge and original full archive | Current base/head/tree, all required jobs, actual merge and source/manifest/CRC/digest verification; pending |

Current supported implementation score: **7/10**. Criteria 8–10 are outstanding;
the final release score can reach 10/10 only after their actual evidence exists.
The implementation PR owns the exact candidate and final evidence updates.

## Local evidence and rollout

Actual PHP 8.1 and PHP 8.4 pass 77 service and 61 Chat checks. The real PHP 8.1
API/typed/NDJSON suite passes 469 checks with zero skips, including committed
independent-writer revocation during completed history, later Top of Mind
collectors, live typed/voice responses and voice replay. The shared production
capability HTTP suite passes 1,222 checks on PHP 8.4; shared awareness/Chat
passes 37/55 checks on PHP 8.1. The shipped controller
passes 157 client checks and exact destination hydration passes 77. Send recovery
passes 401 assertions plus two handoff cleanup cases. Existing Media research
HTTP/client, music history runtime and installer parity also pass.

The first hosted candidate exposed two isolated harness dependencies: fresh
MySQL workers needed explicit Chat boundary imports, and the HTTP fixture
needed the real CSRF verifier for native report destinations. Both are fixed;
actual destination equality and rejected-CSRF checks are now in the HTTP suite.
The original failures remain in the PR evidence.

Native MySQL and browser suites are implemented in the existing
`music-analytics-v1.yml` workflow, with no additional workflow. Its runtime matrix
covers PHP 8.1/8.3 and actual native prepared MySQL; the existing browser matrix
covers Chromium/WebKit and publishes performance screenshots with the analytics
artifact. These are pending executions, not local passes.

The [packaged deployment note](../MUSIC-PERFORMANCE-DEPLOY.txt) describes the
additive setup/upgrade requirement. Account billing, live deployment, production
migration and physical-device acceptance are distinct from implementation.
