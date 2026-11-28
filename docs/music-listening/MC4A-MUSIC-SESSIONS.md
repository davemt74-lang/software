# MC4A — Saved listening sessions

## Scope and release ownership

The user approved MC4A on 2026-11-28, with scoring and implementation continuing
until all ten criteria below pass. The build starts from main
`6b3126daa272c399cab769c04771cd7186a53103`, which includes
[MC3 preferences, PR #968](https://github.com/davemt74-lang/software/pull/968)
and [grounded specialist invitations, PR #970](https://github.com/davemt74-lang/software/pull/970).
The implementation PR records the exact qualified candidate, actual merge,
complete CI result and original full Cloud archive. Written code or local tests
alone do not earn the release point.

MC4A preserves a private listening session across page closure and changes of
private Chat. It uses exactly two sources: native VP3 music and YouTube. Stoneward
distributes the native catalog and needs no separate session implementation.
Semantic changes such as “make the rest calmer” remain MC4B work.

## Owner experience

- The existing coordinated player checkpoints the exact queue, its order and
  current entry. It preserves repeated entries intentionally present in a queue.
- The Player and saved Chat session card restore quietly. Opening the page,
  refreshing a card, reading history, or replaying a completed voice response
  never starts audio.
- **Resume session** revalidates the selected entry and uses the existing native
  or visible YouTube player. A typed or voice request to continue the session
  displays a fresh quiet card with an explicit Resume or Play control; that Chat
  response itself does not start audio. Browser playback denial leaves a usable Play
  control and does not claim that playback started.
- The last confirmed position is shown only when a matching canonical receipt
  supplies it. Position is separate from measured listening and is not proof of
  audibility. An absent or ineligible position remains unknown; an unsupported
  seek does not become a claim that playback resumed at that time.
- **Stop** retains the session for later. **End session** discards its saved queue
  and progress, without deleting a playlist, history, or preferences.
- **Save as playlist** uses the existing owner-private playlist writer. The same
  session order and exact items are saved once; the action does not start audio.
- An unavailable entry has a safe placeholder and can be removed. It is not
  silently replaced by a new search result. Existing source permissions, consent
  and provider expiry continue to apply.

Example Chat requests include “Show my listening session,” “Continue my last
listening session,” “Save this session as Evening playlist,” and “End my listening
session.” An ordinary request to resume one song is not reinterpreted as a saved
session operation. Negated, ambiguous and unrelated requests do not mutate it.

## Session identity and current authority

One current session belongs to one owner and one private Agent. A different
authorized private Chat for that same owner and Agent can reopen it. The current
request and every retained source origin must still pass their existing account,
Agent, conversation and source-policy checks. A participant, public Profile,
foreign account or different Agent cannot adopt the session by knowing its ID.

The maximum queue is 100 entries, matching the coordinated player. Search result
counts retain their separate existing limit. Saving a session as a playlist does
not increase the number of results returned by an ordinary music search.

An entry retains a frozen exact source identity and opaque original source
references. Editing or reordering the original playlist cannot silently rewrite
the saved queue. Current titles, artist labels and availability are reprojected
from authorized sources. The new session tables do not retain provider titles,
thumbnails, descriptions, media URLs or raw YouTube IDs. YouTube identities are
hashed and bound to the accepted consent period. A renewed consent period does
not silently revive an older saved source grant.

All reads use existing authorized cached sources and recheck the full projection
before returning it. A session read does not run a provider search, refresh
provider metadata, install schema, create a listening receipt or alter taste.

## Checkpoints, positions and recovery

The server accepts exact stored result, playlist or saved-session selections,
not client-supplied titles, URLs, source metadata or claimed playback positions.
The queue and current entry are saved under an expected revision. A matching
canonical native or YouTube receipt can supply its confirmed position. A receipt
for another owner, source or entry cannot establish progress for this session.
Changing the current entry cannot inherit the previous song's position.

Request identities are frozen to their operation and original input. Repeating
an acknowledged request returns current authorized state without repeating its
mutation. A changed request payload conflicts. Independent requests at the same
revision cannot both overwrite it. Ending a session retains an opaque revision
marker, so a delayed checkpoint cannot resurrect its discarded queue. A later
intentional session receives a new lifecycle identity and a newer revision.

Client generations suppress obsolete asynchronous responses after source,
account, Agent, Chat or playback changes. Reopening a session does not reclaim
audio automatically. The existing shared controller remains responsible for one
active source in the current page and normal transport behavior. This release
does not claim a remote device playback-control or automatic handoff service.

Saving the session as a playlist reuses canonical playlist identity, revision
and request receipts. An exact retry returns that same playlist, including its
current authorized edits, and cannot create a second copy. Explicit session
choices remain authoritative even if a song has an MC3 Dislike; a stored queue
is not a new unsolicited recommendation.

## Acceptance criteria

Each criterion earns one point only after its required evidence passes.

| ID | Criterion | Required evidence |
| --- | --- | --- |
| MC4A-01 | Exact durable two-source session | Stored queue, order, repeated entries, current item, 100-entry boundary and independent original-playlist edits |
| MC4A-02 | Current private authority | Owner/Agent/Chat/source isolation, CSRF, source-origin changes, expiry, consent renewal and mid-read revocation |
| MC4A-03 | Honest confirmed progress | Matching canonical native/YouTube receipts, unknown position, backward seeks, current-item changes and non-listening checkpoints |
| MC4A-04 | Quiet restore and explicit Resume | Reload/reopen, one active source, actual player outcomes, blocked starts and no autoplay or replayed action |
| MC4A-05 | Unavailable-entry handling | Current metadata redaction, exact safe removal, current-index adjustment and no invented replacement |
| MC4A-06 | Save through the existing playlist writer | Exact order/repeats, owner-private list, retry after rename, rollback and no duplicate creation or playback |
| MC4A-07 | Retry and concurrent-update recovery | Frozen request identity, optimistic revisions, independent-process SQL races, End tombstone and stale client responses |
| MC4A-08 | Typed/voice and saved Chat continuity | Exact session commands, scoped references, current-state replay, original conversation binding and quiet history restoration |
| MC4A-09 | Supported runtime and responsive interface | PHP 8.1/8.3, real SQLite/native MySQL, actual HTTP, Chromium/WebKit and reviewed desktop/320px/390px screenshots |
| MC4A-10 | Exact release qualification | All applicable final PR/main jobs, actual tested merge tree, untouched official full archive and complete generated manifest |

Automated fixtures exercise production PHP, SQL, HTTP and browser controllers,
with controlled authentication, Google responses, YouTube iframe transport and
speech hardware boundaries. They do not establish a live Google account, deployed
host, physical iPhone, background playback guarantee or production migration.

## Deployment

Use the full verified Cloud package and follow
[the installation note](../MUSIC-SESSIONS-DEPLOY.txt). Preserve configuration,
private data and uploads, and run Database Upgrade explicitly. The upgrade is
additive and repeatable; ordinary reads report a missing upgrade without running
DDL. The original release and later current-main packages have distinct exact
source identities, recorded in their release descriptions.
