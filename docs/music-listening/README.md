# VP3 music listening and Stoneward streaming

Canonical planning entry point for the VP3 music revival, `/music-workspace.php`, song metadata and rights, hosted streaming, and the standalone Stoneward integration.

**Status:** ML0 through ML3A are merged. VP3 [PR #951](https://github.com/davemt74-lang/software/pull/951) delivered all-time listening totals as `98cccd1e8a56a182a19e8007601915757840889a`, following the Music Workspace reporting in [PR #948](https://github.com/davemt74-lang/software/pull/948). Stoneward [PR #391](https://github.com/davemt74-lang/stoneward/pull/391), v1.3.333 at `a15a0505627a18e0ead2310c9ac3915b044711d6`, remains the paired public-page attribution client. Their complete release archives were verified. [MC1 music Chat and private playlists](MC1-MUSIC-CHAT.md) and [MC2 personal history](MC2-MUSIC-HISTORY.md) are released in [PR #957](https://github.com/davemt74-lang/software/pull/957) and [PR #962](https://github.com/davemt74-lang/software/pull/962). [MC3 preferences and shared Agent context](MC3-MUSIC-PREFERENCES.md) is released in [PR #968](https://github.com/davemt74-lang/software/pull/968) at `ffe4ec312d941e669f8dc321b71b10bfbc0c66df`. [MC4A saved listening sessions](MC4A-MUSIC-SESSIONS.md) is released in [PR #972](https://github.com/davemt74-lang/software/pull/972) at `841a485557decde13153289142c59f7a87fe1b7e`. [Media research and follow-through](MEDIA-RESEARCH-FOLLOWTHROUGH.md) has its core merged in [PR #978](https://github.com/davemt74-lang/software/pull/978), with cumulative source/readiness qualification in #980; the complete reader action set follows in Section 5. [Artist performance](ARTIST-PERFORMANCE-ASSISTANT.md) is released at 10/10 in [PR #980](https://github.com/davemt74-lang/software/pull/980) (`009e3e41`), and [catalog metadata review](CATALOG-METADATA-REVIEW.md) is released at 10/10 in [PR #983](https://github.com/davemt74-lang/software/pull/983) (`61fcf370`) in the [five approved next sections](NEXT-SECTIONS.md). [Song intake/recovery](SONG-INTAKE-RECOVERY.md) is merged in [PR #988](https://github.com/davemt74-lang/software/pull/988) at `f84a6f65`; that PR records its actual-main and complete archive qualification before assigning the released score. [Artist and album discovery](ARTIST-ALBUM-DISCOVERY.md), including the remaining Media reader actions, is implemented in [PR #1001](https://github.com/davemt74-lang/software/pull/1001), which owns final current-source candidate, actual-main and archive qualification. Its restored integration requires fresh exact-source CI and paired images; the original local captures were not recovered. MC4B queue refinement remains on hold. Each section’s implementation PR owns exact candidate, CI, merge and archive qualification. See [development status](DEVELOPMENT-STATUS.md). Joint live acceptance, funded earnings, payments and managed hosting retain their separate gates.

## Product direction

- VP3 is the main catalog and audio host for connected recordings.
- Each artist has a standalone Stoneward installation, either self-hosted or operated through a VP3 managed hosting/subdomain package.
- Stoneward adds **Import Music from VP3**: connect the intended artist workspace, select music, and use it through existing site/player capabilities while VP3 hosts the audio.
- Each listen retains its originating site and safe playback-page context, with explicit limits on what is independently verified.
- Main Add Track and Music Workspace use a shared song metadata/rights workflow.
- Workspace analytics, music earnings and payments have separate, clearly defined sources and authority.
- The Media/Entertainment specialist has two audio sources: the VP3 main catalog and YouTube. Stoneward distributes the VP3 catalog; it is not a third specialist source. Explicit song count, saved private playlists and actual playback use the same shared Chat contract.

These user requirements are distinct from engineering recommendations and unresolved policy choices. The documents mark those distinctions; an unset financial policy never becomes a production rate.

## Read in this order

| Document | Purpose |
|---|---|
| [Master specification](MASTER-SPECIFICATION.md) | User requirements, ownership, user experience, data relationships, lifecycle and scope |
| [Source audit](SOURCE-AUDIT.md) | What the two audited repositories actually contain, reusable modules, gaps and evidence limits |
| [Streaming contract](STREAMING-CONTRACT.md) | Proposed provider/client contract, permissions, source attribution, playback identity and joint acceptance |
| [Rights and earnings](RIGHTS-AND-EARNINGS.md) | Metadata, readiness, rights/financial distinctions, accounting requirements and financial decision register |
| [Delivery plan](DELIVERY-PLAN.md) | Ordered phases, ML1 engineering handoff, dependencies, release criteria and nonfinancial decisions |
| [ML1 implementation](ML1-IMPLEMENTATION.md) | Implemented metadata/API contract, migration, recovery and acceptance evidence |
| [ML2A implementation](ML2A-IMPLEMENTATION.md) | Native receipt protocol, timing/identity/source boundaries, migration and acceptance scope |
| [ML2B implementation](ML2B-IMPLEMENTATION.md) | Site verification, selected public catalog grants, visitor sessions, pinned streaming, provider API and rollout |
| [ML3 implementation](ML3-IMPLEMENTATION.md) | Workspace-scoped listening reports, cohort/timezone definitions, coverage, public page attribution and acceptance |
| [ML3A lifetime totals](ML3A-LIFETIME-TOTALS.md) | All retained measured history per song/workspace and authorized platform, SQL aggregation, retention limits and acceptance |
| [MC1 music Chat](MC1-MUSIC-CHAT.md) | Exact requests across VP3 and YouTube, durable private playlists, coordinated playback, source authority and scored release criteria |
| [MC2 music history](MC2-MUSIC-HISTORY.md) | Shared private session history, filters/pagination, exact Agent recall, source coverage and scored acceptance |
| [MC3 music preferences](MC3-MUSIC-PREFERENCES.md) | Exact private choices, distinct listening/Next evidence, shared suggestions and Agent context, retry safety and scored acceptance |
| [MC4A saved listening sessions](MC4A-MUSIC-SESSIONS.md) | Durable exact queues, confirmed progress, quiet restore, explicit Resume, session-to-playlist saving and scored acceptance |
| [Approved next sections](NEXT-SECTIONS.md) | Ordered research, performance, metadata, intake/recovery and discovery builds |
| [Media research and follow-through](MEDIA-RESEARCH-FOLLOWTHROUGH.md) | Exact saved results, sourced briefs, bookmarks and canonical timed reminders |
| [Artist performance assistant](ARTIST-PERFORMANCE-ASSISTANT.md) | Private saved workspace reports in Chat, comparable calendar periods, honest coverage and reviewed Top of Mind evidence |
| [Catalog metadata review](CATALOG-METADATA-REVIEW.md) | Bounded findings, exact editor fields, complete shared contributor previews and atomic reviewed changes |
| [Song intake and project recovery](SONG-INTAKE-RECOVERY.md) | Explicit multi-song associations, resumable content-verified uploads and durable draft/project receipts |
| [Artist and album discovery](ARTIST-ALBUM-DISCOVERY.md) | Exact song-to-artist navigation, published catalog pagination, existing Player and sourced research follow-through |
| [Development status](DEVELOPMENT-STATUS.md) | Current completion state, test evidence, pending verification and next action |

## First complete integration milestone

One authorized recording is saved with metadata in VP3, imported into Stoneward without duplication, played through the existing main player and supported Agent path, renewed within the same playback session, reported once with site/page attribution, and made unavailable correctly after revocation. Preserve local playlists, fan privacy, purchased-content authority and personal listening history.

This milestone spans ML1 and ML2A–ML2D. It does not require inventing a royalty rate or automatically activating earnings. ML3 provides the complete workspace reporting interface; ML4 and ML5 add funded earnings and payments after their specific policies are decided.

## Working rules

1. Recheck relevant source and open changes before each implementation phase. Audit snapshots are evidence, not a claim about the current deployment.
2. Reuse existing catalog writers, player controls, permission services, event receipts, commerce and operational tools through stable interfaces. Avoid competing players, ledgers or identity systems.
3. Preserve the distinction between user-owned listening history and workspace-scoped artist reporting.
4. Mark proposed contracts as proposed until shipped. Record actual compatible VP3 and Stoneward commits when joint behavior is verified.
5. Give a phase a completion score only against named criteria with supporting evidence. Keep live-provider, deployed-host and physical-device acceptance explicit.
6. Keep these documents current as implementation changes their assumptions. Record a decision once in its owning document and link to it elsewhere.

This package supplies project context. It does not expand the active task's authorization or supersede user instructions or existing repository guidance.
