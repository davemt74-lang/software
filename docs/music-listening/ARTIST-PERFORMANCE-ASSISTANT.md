# Artist performance assistant

Section 2 of the [approved sequence](NEXT-SECTIONS.md) makes the existing Music
Workspace reports useful in private Agent Chat and Top of Mind. Its implementation
PR owns the final candidate, exact CI results, actual merge and verified complete
Cloud archive. Implementation and local passes alone do not establish 10/10.

## What the owner can do

Ask for a Music Workspace listening report, specify a workspace and dates, or ask
for all-time listening totals. A dated brief gives the exact reporting period,
qualified listens, accepted listening, completion and its denominator, leading
songs, and reported playback-page activity. It compares the preceding equal
number of calendar days under the same filters, then suggests one relevant review.

Open report carries the workspace and exact selectors into the existing Music
Workspace reporting interface. Refresh explicitly captures new evidence. A saved
Chat reply reopens its original snapshot; it does not silently recalculate it.
Top of Mind's **Last report** shows the newest report actually rendered and
acknowledged through a still-valid live review proof. Merely reading history or
polling Top of Mind does not acknowledge a report or run analytics.

## Evidence and interpretation

The assistant reuses `music_analytics_v1_snapshot` and
`music_listening_totals_v1_snapshot`. A dated pair is collected under one consistent
read-only database snapshot, using one captured clock and the same workspace,
channel, traffic, recording, album and site selectors. Dates shift by calendar
labels in the reporting timezone, rather than by fixed millisecond intervals.

Qualified plays retain the existing ten-second accepted-listening definition.
Completion retains the existing 80% of known duration definition. Unknown
completion is null, never zero; a completion change is percentage points. A zero
previous-period value supports an absolute change but no relative percentage.
Current-day, ongoing, partial and missing-source coverage is disclosed. These
observations do not establish unique people, attention or a cause for a change.

Source pages retain canonical URL sanitization and their reported provenance.
The brief shows the current top page/surface groups; it does not infer page-level
changes from absence in two independently paged lists. All-time totals describe
retained measured history and carry no invented previous-period or page report.
Rankings are bounded to 20 rows with explicit total/has-more information.

Observations and the suggested next step are deterministic projections of the
saved metrics. Reviewing a brief makes no provider request or model call. An
explicit conversational request may use the existing governed capability
classifier; the classifier selects a bounded read plan and supplies no authority.

## Scope, persistence and retry behavior

`includes/music-performance-v1.php` stores immutable report snapshots, request
bindings and review acknowledgments. It does not maintain another listening
ledger. Each access rechecks the current account, Agent, destination private Chat,
original private Chat, current workspace management permission, original user
turn, saved result hash and bound assistant message.

The API accepts `report`, `read` and `review` through a scoped JSON POST. A report
request has a frozen UUID. Its immutable identity includes owner, Agent, origin
kind and original requested Chat ID, including literal `0`. Chat requests bind
their exact saved query; API requests bind their explicit selectors. A later
retry message ID cannot replace that identity. Existing-request lookup precedes
Chat creation, model classification and aggregation whenever the client supplies
the UUID or a stable voice identity.

Normal assistant persistence and interrupted-reply recovery use the same
transactional pre-insert binder. It locks the snapshot and inserts at most one
assistant message, then binds the message and snapshot in that transaction.
Deleting a previously bound assistant message does not authorize its recreation.
Chat stores an opaque reference and generic receipt; current projections supply
the private metrics. Typed, voice and history readers clear inaccessible content.
Performance results and their saved user turns are excluded from Brain indexing.

Explicit workspace identifiers must name one valid integer workspace and agree
with the classified request. Multiple or malformed numeric identifiers require
clarification before any listening aggregate or snapshot write. Literal names
resolve only among currently authorized workspaces; an exact recorded retry
reopens its original request before considering a new classification.

### Current authority across retained reports

Named Agents also need the existing resource policy's permission for
`music_performance` and the exact workspace. A report binds its original
workspace owner and the bounded recording, catalog, album and provider-site
relationships that support its selected or displayed evidence. Retained reads
revalidate those relationships without running listening aggregates. A moved or
deleted source, changed workspace owner, or revoked Agent policy makes the saved
report unavailable; the interface requires an explicit fresh request.

The source binding lives inside the immutable hashed snapshot payload and is
removed from all public projections. Earlier snapshots without this versioned
binding cannot establish their original source relationships and require Refresh.
The follow-up does not invent historical bindings or rewrite saved results.

Current and previous analytics periods retain their consistent read snapshot.
Persistence, binding and review use current committed authority, including after
the persistence callback. Live responses revalidate after the outer authority
callback. Completed history pages and Top of Mind recheck again after their other
collectors have finished. Private report text is replaced with a generic marker
before subsequent model classification; it is not model-history context.

Live workspace-choice clarifications retain only a bounded internal set of exact
workspace and original-owner references. Their names are reprojected under current
authority immediately before typed output or the first voice choice delta. A late
policy change or owner transfer removes that choice; the stored and replayed
clarification stays generic.

A confirmed workspace access denial clears every matching rendered report and
the matching Last report in Top of Mind. Pending responses cannot restore those
details, including responses started before a later authorized read. Reports
for other workspaces remain available; a missing or conflicting snapshot is
handled only on that snapshot.

Dated reports show the names of active recording, album and site filters,
including zero-activity selections. These optional bounded labels are displayed
as text. Older projections without a name use an explicit unavailable label.

A completed or already-recorded request reopens without aggregation. Simultaneous
first-time requests can each compute read-only aggregates before the unique
owner/request write chooses one immutable result. This has no provider cost and
does not create two saved reports. The normal/recovery binding race is covered by
native MySQL acceptance.

Only a live report or exact unexpired original-request replay may carry its review
proof. Reads, history and Top of Mind never mint a new one. Acknowledging an older
generation cannot move it ahead of a newer reviewed snapshot; lost-ack retries
preserve the first review time. Refresh creates a new request and snapshot.

The raw voice retry identity is independent of the requested Chat ID. That ID
remains part of the immutable request hash, so changing original Chat `0` to a
positive ID under the same voice key conflicts instead of creating another
request. Review acknowledgment belongs to the snapshot's originating Chat.
When no timezone is requested, the user's canonical calendar timezone is
resolved once and the absolute reporting dates are then frozen.

## Exact report destinations

`music-performance-report-destination-v1.php` parses the raw query before ordinary
workspace resolution. Unsupported keys, repeated keys, missing workspace,
malformed values and incompatible dated/totals combinations reject explicitly.
Dated links carry absolute custom dates and timezone; totals links carry only
their supported workspace/channel/traffic selectors. A playback-page action may
select the fixed `pages` breakdown. Destination hydration precedes the first API
fetch and suppresses the other report's unrelated automatic request.

## Ten acceptance criteria

| # | Criterion | Required evidence |
| --- | --- | --- |
| 1 | Dated and all-time values match canonical authorized reports | Native metrics/ranking/coverage parity; bounded rows and honest retained-history limits |
| 2 | Changes use matching calendar periods and correct denominators | DST/leap/date boundaries, same filters/cutoff, zero prior, null completion and current-day limitations |
| 3 | Every projection respects current private and workspace authority | Account, Agent, Chat, workspace, original-turn and revocation cases; stale evidence clears |
| 4 | Observations and next steps follow actual source evidence | Deterministic explanations, source-page provenance, missing coverage and exact recommended targets |
| 5 | Open report reaches the exact native report | Strict raw-query tests and actual browser first-request selector checks; no fallback to another workspace |
| 6 | Retries recover the intended report | Frozen identity, original Chat `0`, changed-query conflicts, interrupted binding and no recalculation for existing snapshots |
| 7 | Concurrent normal/recovery paths bind one assistant reply | Native prepared MySQL, two independent connections and immutable row/message counts |
| 8 | Typed, voice, history and Top of Mind share current evidence | Actual HTTP/NDJSON, opaque storage, proof lifecycle, reviewed-generation ordering, no Brain leakage or polling aggregation |
| 9 | Reports work on desktop and small phones | Chromium/WebKit desktop, 390px and 320px, keyboard/focus, safe text/links, no page overflow and screenshot review |
| 10 | Released source has complete qualification | PHP compatibility, SQLite/MySQL, retained regressions, all applicable final CI, exact merged tree and original full Cloud ZIP |

The implementation PR records each final result. Controlled provider/browser
fixtures do not certify actual hosted accounts or a physical device.

## Deployment

Install the complete Cloud ZIP, then run the existing Database Upgrade once.
The additive snapshot table is installed only by explicit setup/upgrade; readers
do not perform DDL. Existing music measurement upgrades remain prerequisites.
See [deployment notes](../MUSIC-PERFORMANCE-DEPLOY.txt).
