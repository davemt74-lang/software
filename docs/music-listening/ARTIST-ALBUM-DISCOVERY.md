# Artist and album discovery

Section 5 of the [approved sequence](NEXT-SECTIONS.md) connects a current song in
private Agent Chat to its verified artist, published albums, recordings and earlier
research. The implementation PR owns the exact candidate, final release score,
workflow results, visual review, merge and complete Cloud archive. Local fixture
passes alone do not establish a released score.

## Release status and evidence

The implementation is published on its working branch. Current predecessor
candidate, merge and archive qualification is recorded in
[Intake PR #988](https://github.com/davemt74-lang/software/pull/988). The Discovery
implementation PR owns its exact final candidate, current-base CI, actual merge
and archive gates, including the complete Media reader actions. A final released
score requires all of those gates; none is inferred from a branch checkpoint.

The durable #988 continuation checkpoint records the earlier integrated service
and actual HTTP results: 215 and 1,439 checks respectively on each PHP 8.1/8.4
runtime. The earlier Chromium/WebKit journeys recorded 503 checks and 32 images
per engine. Those are historical results. The original 64 local images, capture
manifest bytes and test logs were not recovered after the execution interruption;
fresh local browser attempts on the prior SM1 integration had stopped at startup.
They do not establish a browser pass for this restored candidate.

At reconstructed checkpoint `ecb99218`, 23 of the 25 recorded capture-source
files matched the earlier published source. The two reviewed differences were
the SM1 permission helper and the fixture's import of that real helper. Later
current-main changes, including the native Profile reply integration, require
a separate reconciliation against the final exact 25-file source manifest. These release notes were reconstructed from the
published source and durable PR records, rather than recovered as the original
unpublished commit. Fresh ordinary CI must qualify service/API/native/browser
behavior on the final exact source and supply new paired images for review.
Current-base candidate checks, actual-main checks and the untouched official
full Cloud ZIP remain required before a final 10/10 score.

## From a song to its artist

Explore artist and View album retain the originating result, playlist or saved
session and its exact revision/index. A compact panel opens within the existing
Chat scroll surface and provides Back and Close. Opening or paging the panel does
not start playback, alter a playlist or preference, create research or call an
external provider or model.

Native identity comes from the current catalog, recording, workspace and artist
profile mapping. A matching display name is never an identity join. Legacy
playable tracks without that complete mapping report that artist discovery is
unavailable. A YouTube result stays a YouTube video/channel; it never acquires a
native artist or album because its title happens to match.

Current owner, Agent, private Chat and original selection access are rechecked for
every action. Catalog publication, archive state, recording/backing availability,
profile access and any selected album remain current requirements. Delayed browser
responses cannot populate a different account, Agent, Chat or selection.

## Reachable albums and recordings

Artist pages return at most 20 albums and 25 recordings per page, scanning at most
200 candidates of each kind. Keyset continuation uses the last scanned identity.
An empty filtered page can still expose a useful continuation; the former initial
40-album and 80-track caps do not make later items unreachable.
Album recording pages preserve the canonical track-number order and existing genre
information. Their continuation uses the current last-scanned row; it does not
claim to freeze an album while its owner edits the ordering. A removed or moved
cursor gives a useful restart instead of silently skipping to another album.

An album request resolves the exact currently published album owned by that
artist. An unavailable album gives a clear unavailable state and never substitutes
the first album. Unpublished album titles and identifiers are not disclosed merely
because a recording can be played on its own.

Public profile destinations use validated `music_album` or `music_track` parameters
and exact native anchors. The profile loads the requested item separately from its
first-page limits. Missing, withdrawn or inaccessible targets display an honest
notice. Native track links open the existing exact Player track; public audio uses
the existing authorized native endpoint. No arbitrary URL or DOM selector supplied
by a client becomes a navigation or playback grant.

## Explicit playback and follow-through

Play is an explicit action. The server rehydrates the current exact recording,
checks the expected native revision and artist/album relationship, and issues the
existing short-lived session-bound Player action. The browser uses the established
Player bridge. It does not construct an audio URL, create another player, or extend
the deferred MC4B queue work.

Earlier research uses the existing Media research reader. Only current canonical
provenance with the same native workspace and artist identity can match a brief.
Results retain their captured time, current availability and exact reference; Open
research uses the established reader and its Save/follow-up/reminder actions.
Bounded research pages preserve continuation even when the current segment contains
no matching artist. Names alone never join private research to a public profile.

The same reader now completes finding-to-action follow-through: Ask a follow-up
prepares an editable question from the exact captured title/date/context/sources;
Show videos opens the original run's eligible unexpired prepared links, or offers
an honestly labeled Find videos in Chat draft; Explore artist uses verified native
provenance or offers a source-bound exploration question. Every action and later
Add question attempt rechecks the exact reference/hash/current authority. Existing
drafts are preserved, and sending remains explicit. The
[Media contract](MEDIA-RESEARCH-FOLLOWTHROUGH.md) owns those shared semantics.

Ask about this artist prepares a source-aware draft through the existing Chat
composer bridge and requires Send. It preserves an existing composer draft. The
draft is a request for dated, sourced research, not a claim that a new research run
has already completed.

YouTube detail is limited to the locally verified provider result. Where the saved
result lacks a verified channel ID, the panel keeps the exact video link and
states that the channel destination is unavailable. Discovery does not infer a
channel ID, refresh provider metadata or consume a new provider request.

## Integration and installation

The JSON-only discovery endpoint uses the current session, CSRF and private Chat
scope, strict action fields and a 32 KiB request bound. Responses are private and
not cacheable. Read, research and prompt operations perform no durable writes;
explicit Play only creates the established short-lived playback proof.

This section adds no tables or cron jobs. Install the complete verified Cloud ZIP
with the prerequisite Music Chat, catalog and Media research schemas available.
The public profile reader does not eagerly load the private Chat runtime. Existing
nonmusic profile sections, owner preview rules and native metadata editors remain
authoritative.

## Ten acceptance criteria

| Criterion | Required evidence |
| --- | --- |
| 1. Exact identity | Current song-to-catalog-to-workspace-to-artist resolution, including identical display names and unmapped legacy tracks |
| 2. Exact destinations | Current published album, public profile, recording and Player links reach their intended target or explain its unavailability |
| 3. Current authority | Account, Agent, Chat, original selection, source availability, publication and profile access checked on reads/actions and delayed UI responses |
| 4. Bounded rediscovery | Stable pagination reaches beyond 40 albums/80 recordings, including empty filtered segments with continuation |
| 5. Existing Player | Explicit Play uses the current recording revision and established signed Player bridge; unavailable items cannot play |
| 6. Quiet browsing | Open, page and reload do not play, queue, save preferences, create research or call a provider/model |
| 7. Research and follow-up | Exact provenance, captured age/current availability, reader Ask/Show videos/Explore artist actions, exact prepared-cache/profile destinations, and explicit drafts that preserve composer text |
| 8. YouTube distinction | Verified video/channel evidence remains separate from native artist identity; absent channel evidence is stated |
| 9. Complete interface | Desktop, 390px and 320px Chromium/WebKit, keyboard/focus, Back/Close, one scroller and safe current-scope withdrawal |
| 10. Qualified release | Actual HTTP, SQLite/native relevant queries, retained music/profile/research regressions, final CI, exact merged source and original full Cloud ZIP |

The final score applies to the recorded automated and visual evidence. Live host
deployment, production database migration and physical-device acceptance are
separate work.
