# Catalog metadata review

Section 3 of the [approved sequence](NEXT-SECTIONS.md) adds a bounded review view
to the existing Music Library and an explicit shared contributor review. Its PR
owns the exact candidate, ten acceptance results, actual merge and complete Cloud
archive qualification. A working implementation does not establish a release score.

## Released acceptance

All ten criteria are qualified at **10/10** in
[PR #983](https://github.com/davemt74-lang/software/pull/983), merged as
`61fcf370b38066e688689377d5147fe526503a1e`. Its candidate
`4208e4be826511cdde377121e3eed84c39582799` and actual merge share tree
`f6bc21fe037d693fbc12dc2d963d1c08c17bf648`. All 22 candidate workflows passed
(65 successful jobs and four scope-proven skips), followed by all 21 actual-main
workflows (62 successful jobs and four skips), with every software checkout
verified. Both browser engines passed 165 checks; all 36 hosted images were
reviewed. The [actual-main Catalog workflow](https://github.com/davemt74-lang/software/actions/runs/46184519056)
also passed the 88 service, 211 client, 409 HTTP and native concurrency checks.

The untouched [official full Cloud ZIP](https://github.com/davemt74-lang/software/actions/runs/46184519121/artifacts/15278384625)
matches all 3,349 expected source files and the complete 105-field manifest.
Its SHA-256 is
`596ba956cf3a76c80402efdf309c8d7baaab6791c08cf4ec79cb7906b796712c`.
These are the recorded Catalog release results, not fresh results for a later
integrated candidate. Live deployment, migration and physical-device acceptance
retain their separate boundaries.

## Review the current catalog

Choose **Review catalog** in a Music Workspace you manage. Search by song and
filter credit, identifier, artwork, audio or mapping findings. Active, archived
and combined views remain explicit. Findings distinguish unknown identifiers,
explicitly unassigned identifiers, absent assets and unavailable assets. Missing
optional credits are review information; they do not make a draft legally invalid
or establish ownership, clearance, earnings or payout readiness.

The review reuses canonical catalog and metadata identity, current workspace
management permissions and existing readiness checks. It returns at most 25 rows
and scans at most 400 matching catalog rows per response. A continuation advances
past every scanned row, even when an issue-filtered page returns no matches.
The interface must offer Continue while more rows remain; a scanned-page count
is never presented as the complete catalog or its complete issue count.

Each finding opens the exact shared editor group or the existing song-specific
audio-repair workflow. The field focus uses a fixed token map. It opens enclosing
details and focuses the real control; URL text is never evaluated as a selector.
Validated return parameters preserve the review search, filter and continuation.

Current selection reads rehydrate up to 50 exact catalog IDs across pages. Only
current authorized rows and contributor choices are returned. Private rights
notes, contact email, stored filesystem paths and financial settings are absent
from the review projection.

## Review a contributor replacement

Select songs, choose the exact writer, publisher or performer occurrence and its
role, and select an existing workspace party or enter corrected name/IPI/PRO
facts. Existing party facts stay immutable. A valid commit may create a new party
and replace only the reviewed occurrences, preserving the contribution role.

Preview shows the existing and proposed credit, affected and unchanged selected
songs, and all recordings that share each affected composition. Writer/publisher
changes require the complete linked set to be selected and editable. An unselected,
archived, unavailable, corrupt or oversized linked set blocks the batch with a
specific explanation. Adding linked songs is an explicit selection action followed
by a new preview. The service never clones a composition or silently edits an
unselected recording.

Preview saves a bounded server-owned plan and immutable request identity. It does
not change catalog rows, works, recordings, parties or media. Plans expire after
30 minutes. A repeated preview UUID with the same normalized payload returns the
same plan; changed content under that UUID rejects.

**Apply reviewed changes** sends only the exact preview reference and plan hash.
The server uses its saved plan, rechecks current membership and every catalog,
metadata and work revision under the canonical workspace transaction, and verifies
the complete shared affected set again before writing. Any stale item rejects
the whole batch. The interface retains the draft and offers an explicit new
preview rather than quietly accepting a different set of changes.

Performer updates use the canonical metadata writer in a metadata-only workspace
transaction. Shared writer/publisher updates use a narrow reviewed-work operation
in the canonical metadata module, update each work once, and record consistent
recording/work revisions and snapshots. A complete catalog rewrite would have
unrelated backing/provider side effects, so this operation preserves the existing
catalog, Player and asset identities, publication, artwork, audio and private fields.

A lost commit acknowledgment replays the same committed plan and receipt, including
after the preview's original expiration. It never applies another batch. Current
authority is still required. Concurrent requests cannot commit a partial set or
overwrite another editor's revision.

### Authority changes during an operation

The shared service checks current `account.access` as well as workspace management,
plugin availability and entitlement. Review-owned preview and commit transactions
use one-shot `READ COMMITTED` while retaining the canonical workspace, plan and
metadata locks. A final check before commit observes separately committed role,
plugin, package, subscription and direct-grant changes and rolls back the complete
batch when authority has been withdrawn. Other catalog writers and the connection's
default isolation are unchanged.

Before a list, selected-record read or contributor search returns, it rechecks only
the bounded rows and source facts it is about to disclose, then checks current
scope. A moved or withdrawn source returns an unavailable or refresh response;
ordinary metadata changes remain refresh conflicts. This protects the completed
projection without rescanning the entire catalog or creating public fingerprints.
The final current-authority check is the operation's boundary; it does not lock
every permission or entitlement table against subsequent changes.

## Ten acceptance criteria

| # | Criterion | Required evidence |
| --- | --- | --- |
| 1 | Every read, preview, commit and replay checks current authority | Owner/account/role/workspace isolation, current membership loss, no foreign record details |
| 2 | Review reaches a growing catalog with bounded work | Search/filter/state cases, stable continuations, more than one scan window, zero-match pages with further results |
| 3 | Findings accurately describe saved facts | Missing/unknown/unassigned/unavailable distinctions, canonical readiness, no inferred rights or payment status |
| 4 | Findings open the exact field or repair target | Actual browser focus, expanded details, exact song/workspace and preserved return filters; malformed tokens rejected or ignored safely |
| 5 | Preview exposes every shared composition effect | All linked recordings, explicit selection expansion, archived/foreign/corrupt/oversized blockers, no catalog write during preview |
| 6 | Commit changes only the reviewed contribution | Immutable party facts, one shared work update, consistent snapshots, unchanged media/publication/identities/private fields |
| 7 | Stale edits reject atomically | Catalog, recording, work and linked-set races; no partial changes, new party or receipt after rollback |
| 8 | Retries retain one intended batch effect | Frozen preview UUID, changed-payload rejection, lost preview/commit acknowledgments and concurrent commit replay |
| 9 | Review works on desktop and phones | Chromium/WebKit at desktop, 390px and 320px; keyboard, visible controls, clear conflict state, no additional competing scrollbar and visual review |
| 10 | Released source is completely qualified | PHP compatibility, SQLite/native MySQL, actual HTTP/browser, retained canonical writer/media regressions, final CI, exact merge and original full Cloud ZIP |

Controlled fixtures establish the stated software behavior. They do not certify
physical devices or change a live host. Exact results and limits belong to the
implementation PR.

## Deployment

Install the complete Cloud archive and complete the current Database Upgrade.
Only setup/upgrade installs review-plan storage. Readers perform no DDL. Existing
Music Metadata schema remains required. See the [deployment note](../MUSIC-CATALOG-REVIEW-DEPLOY.txt).
