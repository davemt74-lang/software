# Production Desk v1

Production Home lists owned and explicitly shared productions. Each production
has one shared desk; each account saves its own layout across devices. The
retained capture workspace remains the canonical production/story/assignment and
take-progress service. This release adds a desk around those records.

## Acceptance sections

Every section requires its native/HTTP/actual-Chrome evidence plus fresh
final-head hosted gates. Scores qualify as 10/10 only after those gates pass.
The PR records the exact tested tree, final check state and guarded merge.

| Section | Software-verifiable completion criteria |
| --- | --- |
| Production Home and stories | Owned/shared/archived productions, paged Home, native create, canonical stories and approved take progress, retained capture workspace reachable. No autonomous specialist execution. |
| Shared content and personal arrangement | Pointer drag, keyboard moves, card width, tidy layout and narrow-screen list; per-account durable positions with revision conflicts; layout requests cannot edit/delete shared data. |
| Team authority and contributions | Exact existing account membership, Owner/Producer/Editor/Contributor/Viewer roles, real session/CSRF/page binding, no participant/holder grant, contributor-only removal and Undo. Removal/regrant generations fence stale membership actions and old sharing. |
| Knowledge folders | Native create/attach, live owner-scoped contents, main Knowledge visibility, explicit owned-item filing through native Canvas guards; cross-account sources retain original ownership. |
| Sources and previews | Existing VP3 media bytes, native Music catalog/playlist authority and Player links, strict YouTube links, source-scoped Canvas/task/list/contact/call references. Per-request media grant/path/MIME/range checks; no execution from relationships. |
| Email filters and history | Current native Gmail grant, owner-controlled incoming From verification, optional subject/label/UTC date bounds, explicit checks and page continuation, encrypted config/results, ordered success/failure/interruption history. No provider access during save or ordinary reads. |
| Email sharing and recovery | Private by default; explicit sharing creates stable references; tombstones prevent watch recreation; explicit full-text reads. Grant/config/team/specialist changes during provider work fence publication. History and Stop remain available after lost provider access. |
| Lifecycle and release | Non-executable labeled connections, private layouts, ordered paged activity, source revocation retains unavailable contributions, archive fences writes, idempotent upgrade, concurrent SQL writers, retained regressions and complete merged-source package. |

## Authority and data boundaries

The owner is implicit and can appoint producers. Producers manage non-producer
membership. Editors can edit shared card annotations and folder assignments.
Contributors add/edit their own references. Viewers arrange their own desk and
can remove their own earlier contributions. Only the original contributor can
remove/restore a contribution or relationship, including when the viewer is the
production owner.

Adding membership sends no invitation or message. Emails are used only for
exact account lookup; team lists contain display names and roles. Removed
membership retains a generation, disables watches, withdraws source sharing and
deletes its private layout. Rejoining does not republish old sources. Author
attribution and production history remain. A downgrade to Viewer stops watches.

Desk deletion removes a reference, never a canonical file, Knowledge record,
assignment, task, email or Calendar call. Source owners can withdraw/delete
native sources; their desk contributions become unavailable. Removing a folder
reference never deletes children or another person's work. Unavailable endpoints
hide relationships; restoring them restores available links without execution.

The desk coordinator owns each transaction. SQLite uses the retained BEGIN
IMMEDIATE coordinator. MySQL uses transaction-local READ COMMITTED so a read
before waiting for a production row cannot freeze an old membership, revision or
lease snapshot. The production row serializes content/membership, operation
receipts, layout saves and email check claims/finalization. Entry points reject
unknown outer transactions; other VP3 services retain their normal isolation.
Mutations use actor-bound nonces and payload digests.

## Canonical sources

Knowledge uses artist_transcript_folders_v177, shared with Knowledge,
Transcriptions and Music. Native folders are flat. Desk grouping under a series
or story does not invent another Knowledge tree. Filing one's own Knowledge
item into one's own folder updates knowledge_items.folder_id after capability
and saved-Canvas guards. Cross-account references never transfer source records.
Live native folder/story titles are read unless a custom desk title is saved.

Media previews authorize team membership, contributor sharing, active source
account, native asset ownership, real private-root containment and allowed MIME
on every request. Responses are no-store with byte ranges. File paths,
credentials, private phone Chat context and editor tokens are excluded. Take
approval remains the native review service's state.

Music uses get_tracks, get_track_by_id, can_view_track and
music_catalog_playlist_tracks, including Artist Workspace player identities.
Sharing a playlist never publishes its private songs. Playback opens the native
VP3 track/Player flow. YouTube opens the exact validated video/playlist on
YouTube; no second player, download, listen receipt or rights grant is created.

Canvas cards expose a title/reference and owner-native open link; they do not
execute a teammate's app under another account. Task/list previews are read-only.
Contacts share the selected name/phone only. Call cards preserve Calendar
timezone, recurrence and status. Attaching a call never assigns Operator,
authorizes dialing or creates a new occurrence.

## Email operation

Filters are controlled by the production owner and pin their native Gmail authorization
key and OAuth client. Config and results use existing installation encryption.
Incoming From matching verifies bare mailboxes after Gmail search, with fixed safe
failure reasons and UTC date bounds. Each provider page has at most 25 candidates;
More results resumes the saved opaque page. Check IDs bind node, revision and
page. Checks are numbered under the production lock so same-second results keep
their real order.

Save and ordinary reads never contact Gmail. Check now and an explicitly enabled
watch use only that saved filter. Watches default off and join the existing
Cloud agent-worker-v1910.php cadence, once per five minutes per due filter with
bounded batches. They do not change Inbox Review queries, enable a paused
specialist or require another cron. Native Gmail installation and specialist
background controls remain authoritative.

A claim is saved before provider work. Finalization rechecks member, active
production, node revision, read grant, lease and background specialist generation.
A delayed response after edits, removal, pause or reconnect cannot publish stale
content. Provider failure is failed history, never a successful empty result.
Abandoned claims become interrupted after the lease. Retrying a completed check
returns its saved result.

Private results are visible only to the filter owner. Explicitly sharing matches
creates references with stable per-filter/grant/message identities. Removed
references stay tombstoned across later checks. Disabling sharing withdraws
references produced by the filter. Stopping checks preserves earlier explicitly
shared references. Full text is fetched only on explicit open, with authorization
checked again after provider I/O. Text is literal; attachment names are references
to the account owner's Gmail. No reply, forward or send action exists here.

The latest 20 checks remain readable by the filter owner after disconnect or
installation pause. Stop does not require working provider access. Production
activity is separately paged in stable event order; private layout moves and raw
provider error text are excluded.

## Evidence and boundaries

- PHP tests/production-desk-v1.php uses real SQLite, encrypted state, private
  files and concurrent processes.
- PHP tests/production-desk-v1.php --mysql requires a real database and runs the
  same service gates plus concurrent writers. Hosted acceptance uses MySQL 8.
- Node tests/production-desk-browser-v1.mjs uses actual Chrome, real PHP APIs,
  separate signed-in cookies and native media bytes. Only remote Gmail HTTP is
  a deterministic fixture. No user's actual mailbox is accessed.
- Retained production/capture, Phone/editor/review, Knowledge, Music and release
  checks remain required. Desktop and narrow-screen screenshots are retained.

Storyboards/image generation, executable if/then/call rules and a Production
Specialist remain future work. Real phones, a real Gmail provider, carrier calls
and a deployed shared-host installation require David's later testing. Software
qualification does not claim those live outcomes.

The owner inbox picker and exact-reader Add to production flow are described in
[Owner-controlled production email](production-email-routing-v1.md). Earlier
contributor rules cannot execute; original private history and Stop are retained.
