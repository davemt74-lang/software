# Media research and follow-through

## Status and purpose

Section 1 of the [approved sequence](NEXT-SECTIONS.md) has its report/save/remind
core merged in [PR #978](https://github.com/davemt74-lang/software/pull/978).
The cumulative [PR #980](https://github.com/davemt74-lang/software/pull/980)
release at `009e3e41` qualifies the core and corrected upgrade readiness, with
all 21 actual-main workflows and the original full Cloud ZIP verified. The
original #978 Home cancellation remains historical unqualified evidence.
Full action coverage also requires Ask a follow-up, Show videos and Explore
artist in the exact Section 5 release; it is not inferred from the core gate.
The complete finding-to-action path is integrated with
[artist and album discovery](ARTIST-ALBUM-DISCOVERY.md), whose exact release
qualification also owns the final reader actions below.
Its focused PR must supply fresh exact-source Media gates and paired Discovery
reader-action images. The original local Discovery captures were not recovered
after the execution interruption; the recorded earlier results are historical.
The full-scope score therefore remains pending the final Section 5 candidate,
actual-main and untouched Cloud archive qualification. Neither the original
#978 cancellation nor the narrower #980 core release completes that action set.
The initial audit found that a private ready research result could have no usable
Open result action, transient specialist progress was not a research archive,
and overview research opened only two pages after searching four subject areas.

The implementation uses existing research workflow receipts and persisted direct
Chat results as the content authority. The research library adds references and
explicit bookmarks; it does not create another copy of the findings. Its PR
owns the exact candidate, final ten-point score, merge and full archive evidence.

## Result and access contract

`includes/agent-media-research-v1.php` is the shared reader for exact results,
library pages and bookmarks. `api/media-research-v1.php` accepts scoped JSON POST
requests for read, list and save operations. Read/list are side-effect free: no
provider search, page fetch, model inference, workflow, Chat delivery or schedule.

References distinguish `initiative` run IDs, direct `chat` assistant message IDs,
opaque `saved` bookmark IDs and exact `reminder` IDs. Every read checks the current owner, Agent and
destination private Chat, the originating private Chat, canonical result and
receipt, source authority and immutable result hash. Initiative task/transcript
research and delegated Missions retain their separate readers.

An explicit bookmark stores a source reference, exact result hash, revision and
server-only access provenance. It preserves captured public evidence through
ordinary interest aging, while current source grants, consent, account/Agent
access and original Chat remain necessary. It is not a new grant. Unsaved legacy
results retain current source eligibility checks. The interface shows the actual
checked time; opening older evidence does not refresh it or make an expired
provider result playable.

Direct Chat history and voice retries reconstruct the view from the saved exact
result. The transport cache retains an opaque reference instead of a research
body. An invalid or inaccessible result removes the old action and content from
the returned projection.

## Brief and follow-through contract

Structured brief fields are optional, versioned additions to the canonical tool
result. Findings refer to validated source IDs and exact fetched excerpts.
Search-only leads remain labeled as leads. Overview collection covers requested
areas within the explicit bounded provider budget. Existing draft formatting and
receipt equality remain backward compatible.

**Ask a follow-up**, **Show videos** and **Explore artist** use the read-only
`followup` action on the same scoped research API. The request contains the exact
reference, displayed result hash and a fixed intent. Two current loads validate
the original result and current source; a changed projection rejects. No action
publishes an unposted result or silently submits a Chat turn.

Ask prepares a bounded editable question containing the captured subject, date,
source context and complete source URLs. The existing composer bridge preserves
an unfinished draft, busy/voice state and participant context. If staging cannot
proceed, the reader keeps the proposed question and an explicit Add question
action; that action reauthorizes before trying again. Sending remains explicit.

Show videos exposes at most six exact eligible links from the original run's
currently unexpired prepared-video cache or exact delivered result. The cache
association is bound by the original worker receipt; current YouTube consent and
eligibility still apply. It does not convert a search lead into a verified video,
start playback, create a playlist or refresh provider metadata. When no prepared
videos remain, it explains that state and offers a clearly labeled Find videos
in Chat question for review.

Explore artist opens a current public profile only when canonical native
workspace/artist provenance proves that destination. Other artist findings offer
a source-bound exploration question, with no native artist inferred from a name.
Topic findings do not claim to identify an artist. Prepared video expiry and the
original research date remain visible.

Save for later creates a bookmark only. It has no due time and never schedules
work. Remove from Saved retains the revision and request history needed to reject
stale retries. A frozen request identity cannot be reused with different input.

Remind me requires an explicit local date, time and IANA timezone. The typed
`api/media-research-reminder-v1.php` adapter calls the existing reminder kernel
and stores `research_origin_json` on the canonical reminder row in the same
transaction as its creation receipt. The origin binds owner, Agent, destination
Chat, result reference, result hash and server-captured access provenance, and
must match its immutable creation receipt. It creates one one-time Chat reminder,
with no implicit bookmark, provider work or new scheduler. Its own bounded
provenance preserves the captured source through normal interest aging; the due
result link reads through the exact reminder origin and current authority.

Creation/replay, rescheduling/snoozing, due delivery and presentation recheck
current research access. Generic owner-wide reminder labels do not repeat a
research subject. Due Chat includes an opaque Open result reference; its history
projection verifies the canonical occurrence/message link. A cancelled or removed
reminder cannot be revived by replaying its old creation request. Cancel/delete
remain available for cleaning up an owner's commitment when source access is lost.

## Ten acceptance criteria

| # | Criterion | Required evidence |
| --- | --- | --- |
| 1 | Every ready private/pending/delivered result has a working exact Open result action | Canonical receipt service and actual HTTP/browser cases for artist/topic and native sources |
| 2 | Current owner, Agent, private Chat and source authority control every result | Wrong-scope, revoked access, changed evidence and delayed-client cases; stale content clears |
| 3 | Briefs are useful, accurately sourced and actionable | Requested-area coverage, checked time, exact quote/source binding, search-only leads, no matches, partial provider failure and exact reader follow-up/video/artist actions |
| 4 | Earlier completed research is rediscoverable | Deterministic bounded paging/search, older-than-24-hour and more-than-eight results, exact reopening and no read side effects |
| 5 | Archive age and access are honest | Saved provenance versus unsaved legacy policy, changed source/receipt, consent revoke/regrant and expired provider data |
| 6 | Save and timed reminders have distinct effects | Bookmark-only writes; missing timing writes nothing; explicit timezone and exact source use the canonical reminder ledger |
| 7 | Retry and concurrency preserve one intended effect | Frozen identities, revision conflicts, two-tab changes, lost acknowledgements, cancelled/deleted reminder replays and database row counts |
| 8 | Typed, voice and reopened Chat share exact saved evidence | Production Chat/NDJSON persistence and replay with opaque references, current authority and unchanged source identity |
| 9 | The interface works on desktop and phone-sized views | Chromium/WebKit at 320 px, 390 px and desktop, keyboard/focus, safe links/text, no horizontal overflow and final screenshots |
| 10 | The exact released source carries the evidence | Native SQLite/MySQL, PHP compatibility, relevant regressions, all applicable candidate/merge CI and verified original full Cloud ZIP |

The core criteria have cumulative release evidence in #980. The complete
reader action set and its exact candidate/merge/archive qualification remain
part of Section 5. Final full-scope scoring is recorded in the owning PRs.
Local passes alone do not complete that release gate.

## Validation and deployment

The focused gate is `.github/workflows/media-research-v1.yml`, with native
database and PHP compatibility checks plus actual HTTP and Chromium/WebKit
journeys. Existing Chat, Initiative, Media, reminders, music and recovery gates
remain applicable according to their source scopes.

[Deployment notes](../MEDIA-RESEARCH-DEPLOY.txt) describe the additive bookmark
tables and nullable reminder origin column. Installers run only through explicit
setup/upgrade; readers never perform DDL. No live production migration or host
deployment is performed by this development phase.
