# Catalog review and shared credit correction

## Purpose and implementation status

Section 3 of the [approved sequence](NEXT-SECTIONS.md) adds a dedicated private
catalog review page, exact repair/editor links and a fully disclosed shared
credit correction. It preserves canonical catalog, recording, composition,
party and asset identities. The existing metadata editor remains the route for
ordinary individual edits.

Implementation and acceptance are in progress on the artist performance
candidate. A written implementation or an unexecuted harness is not a release
pass. The ten criteria below require service/HTTP evidence, native database
races, actual browser journeys, visual review and exact release qualification.
No live deployment or production migration is included.

## Current workspace and source authority

The native page is /music-catalog-review.php?workspace=W. It requires an explicit
workspace before any ambient resolution. Current active account, enabled
workspace and canonical track-management permission apply to every list,
lookup, individual read, preview, apply and receipt replay. Production/Studio
access alone does not confer catalog management.

Catalog integer ID, Player/source integer ID, recording UUID, composition UUID,
party UUID and asset UUID are different identities. Links retain their proper
catalog target. Missing/conflicting mappings remain visible but cannot be
selected for credit correction. Reading never imports or invents an identity.

Named-Agent checks additionally require the requesting account's music_catalog
resource policy for the exact workspace, an owned private Agent and current
positive private Chat. Workspace management and Agent policy remain separate.
Profile Agents and participants do not inherit the owner's catalog. Retained
results check their original and current Chat, original user/assistant messages,
current workspace ownership and current manager grant.

## Search and truthful coverage

Filters support state active/draft/published/archived/all, review category
all/credits/identifiers/artwork/audio/duplicates/integrity, literal query and
exact album, composition or party. Active means not archived, independent of
publication; draft/published further constrain the catalog publication flag.

Queries contain at most 120 characters. Search matches literal song title,
recording version, effective album title, composition title, canonical provided
ISRC/ISWC, or exact recording/composition UUID. Percent and underscore remain
literal. Private contacts, rights notes and storage paths are not searched.
Party lookup resolves a contributor to an exact immutable party UUID; similar
names are never treated as identity.

Each request examines at most 1,000 structural candidates and returns at most
25 matches. An opaque signed cursor binds current scope and all normalized
filters and advances only past examined candidates. An empty matching page
with continuation offers Continue review. It does not imply the rest of the
catalog has no findings.

Coverage reports the checked window, candidate bound, structural eligible
catalog count, unknown or proven matching total, unavailable candidates and
whether candidates remain. scan_complete concerns the current window's end,
not proof that a person viewed all earlier pages. Counts from mutable pages are
never added together to manufacture a whole-catalog match total.

Party, composition and album pickers return pages of 25 plus separately
authorized selected identities. A valid selection beyond the old option
windows remains selected.

## Findings and implemented destinations

Unknown credits or identifiers are described as not entered. Explicit
unassigned identifiers are supported states. Format problems remain separate
from unknown values. These assertions do not establish ownership, clearance,
registry validity, royalty entitlement or payable earnings.

Artwork uses effective song/album artwork. Audio uses the canonical readable
listening source and distinguishes a missing file from an unpublished or
archived item. Possible duplicate ISRC evidence compares distinct recordings;
possible duplicate ISWC evidence compares distinct compositions. Recordings
sharing one composition are not duplicate compositions. Authorized archived
evidence participates; no finding automatically merges entities.

Read/list responses expose safe identities, labels, readiness, bounded findings
and actual actions. Full credit arrays, IPI/PRO facts, contacts, notes, paths
and assets are excluded. Exact party facts appear only in authorized lookup
and credit preview.

Actions open the implemented song/album editor, song-specific file repair,
Studio/import route or exact review filter. Composition/party review links use
all states so archived shared membership is not silently hidden. No invented
field anchors or guessed source IDs are used.

## Complete server-owned credit proposals

The new mutation is replace_party. The manager explicitly selects at most
100 recording UUIDs, one exact source party UUID, one or more of writers,
publishers, performers and label, and an existing replacement party or new
party facts. Existing immutable parties are never renamed in place. Every
matching occurrence retains its position and role; unrelated fields and
production's free-text credits are preserved.

Writers/publishers belong to a shared composition. Their impact includes every
linked recording, including archived versions. Performers/label affect only
matching selected recordings. An incomplete selection discloses the additional
exact records and cannot apply. Selecting them is a new explicit selection
followed by a new preview.

Affected recordings are capped at 100. The selected/affected union may contain
up to 200 rows because some selections may be unchanged. Oversized closures
or proposals reject rather than truncate. Unchanged selections receive no
revision bump. Duplicate resulting party-and-role occurrences block the
proposal; credits are never silently collapsed or reordered.

The 15-minute preview captures normalized selection/change, exact mappings,
recording/catalog/composition revisions, source/replacement party facts, full
shared membership and ordered before/after occurrences. Its hash identifies
the complete baseline. Preview creates no canonical party, work, recording,
asset or revision. Reading does not refresh its expiry or baseline. A new
party receives its UUID only during apply.

The page requires the unchecked confirmation: I reviewed the recordings and
credit changes above. Apply reviewed change sends only the frozen request
UUID, preview ID/hash and exact acknowledged selection. Page load, restoration,
Chat text or opening a preview never checks confirmation.

## Atomic canonical writes and uncertain retry

music_catalog_credit_apply_v1 is a sibling of the existing catalog writer and
uses its workspace transaction. It does not replay reconstructed full-song
requests that could alter publication, audio or archive state. Pure party
validation and locked composition/recording primitives retain canonical
validation and revision snapshots.

The transaction locks current actor, workspace and relevant manager-grant
rows, then preview, catalog, recording, composition and party dependencies in
deterministic order. It compares the full baseline, including unchanged
selected rows and freshly read shared membership. Any conflict rejects all
changes.

Apply creates one new replacement party when requested, updates each changed
composition once and each affected recording once. Media, assets, source
mapping, publication, archive state and unrelated private metadata survive.
Canonical revisions, preview consumption and typed completion commit together.
A late failure rolls everything back.

Existing music_catalog_requests_v1 receives an additive request kind and typed
result. Legacy ordinary-write hashes and receipts keep their meaning. Batch
receipts use a nullable catalog ID, not a fake song ID. The explicit schema
upgrade preserves existing rows and composite keys.

A lost response is an uncertain outcome. Retry sends the identical UUID/body.
A completed same-key request returns the original receipt after preview expiry
or later edits, subject to current authority. Changed content under that key
conflicts. A second key cannot apply a consumed preview. Historical completion
and current revisions are separate. A later correction requires a new preview.

## Read-only Chat, voice and Recent catalog check

music.catalog.review selects a bounded read using an exact workspace and native
filters. It cannot preview or apply a correction. Missing/ambiguous workspace
asks for exact scope. Open catalog review takes the manager to native controls.

music_catalog_review_results_v1 stores at most 25 catalog IDs and revision
fingerprints, normalized filters, original coverage and immutable request
provenance. It stores no full credit facts, titles, rights notes or contacts.
Typed/voice recovery binds original requested Chat (including literal zero),
exact query, original user turn and one assistant message. Interrupted binding
recovers atomically; deleted bound messages are not recreated.

Retained reads revalidate only those exact rows. Changed/unavailable rows show
generic stale states without old findings/actions. Row-local metadata, audio
and artwork checks are current; history/Top of Mind do not rerun duplicates or
whole-catalog matching. Original coverage stays with its original checked time.
Refresh explicitly creates a new check with the same filters.

Recent catalog check does not claim a person reviewed or approved metadata.
It needs no acknowledgment. Polling does not scan the whole catalog, allocate
a preview or mutate metadata. Persisted assistant text, transport caches and
model history are generic. Private details are projected through current
authority at the final complete-response boundary.

## Ten acceptance criteria

| # | Criterion | Required evidence |
| --- | --- | --- |
| 1 | Current account, workspace, manager and private Agent/Chat authority | API, typed/voice/history/ToM scope and revocation cases |
| 2 | Whole-catalog traversal and exact lookup | Beyond-cap identities, literal filters, cursor integrity and honest zero-match continuation |
| 3 | Correct identities, findings and actions | Canonical sources, archived/shared-work distinctions and actual editor/repair routes |
| 4 | Pure preview and immutable parties | No canonical preview writes; ordered before/after; new-party allocation only at commit |
| 5 | Complete shared impact | Archived siblings, 100/101 bounds and exact selection expansion |
| 6 | Atomic canonical changes | One work update, one affected recording revision, preserved media/private fields and rollback |
| 7 | Honest conflicts and replay | Changed grants/mapping/membership/revisions/party facts, original receipts and no silent rebase |
| 8 | Private bounded Chat and Top of Mind | No polling scan, opaque persistence, stale clearing, original CID0 and interrupted binding |
| 9 | Actual browser journeys and native races | PHP 8.1/8.3, independent MySQL workers, Chromium/WebKit, keyboard/contrast/mobile and screenshots |
| 10 | Exact release qualification | Candidate/base/tree, all applicable jobs, qualified merge, actual-main checks and original full ZIP |

No criterion is complete until its recorded evidence passes. The implementation
PR owns exact candidate and final scoring. The [deployment note](../MUSIC-CATALOG-REVIEW-DEPLOY.txt)
describes the explicit upgrade prerequisite.
