# Several-song intake and recoverable project imports

Section 4 of the [approved sequence](NEXT-SECTIONS.md) adds **Add several songs**
to Music Library and durable recovery to the active REAPER importer. The section's
PR owns exact candidate, merge, CI, visual and complete Cloud archive qualification.
Local fixtures alone do not establish a released score.

## Release status

Implementation and release qualification are tracked in
[PR #988](https://github.com/davemt74-lang/software/pull/988), following the
qualified Catalog release in #983. The owning PR records the current candidate,
merge status, final score and untouched Cloud archive qualification. The corrected
c6 Intake artifact recorded 138 checks and 18 images per engine, with all 36 hosted
images reviewed. Its own API, native database and compatibility gates passed.

The earlier retained Performance browser failures remain failed historical
evidence. The owning PR records the source-backed distinction between native
uncaught errors and WebKit reload diagnostics, the corrected lifecycle probes,
and the required fresh paired browser results. No diagnostic correction waives
those failures or establishes a release without the exact candidate, actual-main
and archive gates. Earlier failed layouts and fixture attempts are also retained.

## One explicit row per song

A batch contains up to 30 intended songs. Each row has a title, an optional existing
workspace album, one required listening master, optional artwork and an optional
REAPER ZIP. The association is explicit: a filename never chooses another song's
master or project. The existing audio/image validators decide accepted content.
The current host's upload and post limits determine safe chunk sizes.

Each successful row creates one unpublished canonical catalog recording and its
existing Player/production identity. It uses the same catalog writer, immutable
metadata/assets and request receipts as Add Track. The new internal staged-asset
object is constructed only from the current locked session and verified bytes;
ordinary multipart APIs still require genuine HTTP uploads. No request can supply
a trusted filesystem path or bypass the upload provenance checks.

The completed draft has exact Open song, Studio and project-import destinations.
An optional project failure preserves that draft, its listening master and artwork.
No upload publishes a song, grants external streaming access, changes rights, or
activates earnings.

## Current authority before private output and durable writes

Intake scope requires the current active account's `account.access` grant and its
current Music Workspace management access. The same checks apply to saved reads,
exact retries, chunks and state changes. Removing a grant blocks a previously
prepared upload or retained completion receipt; restoring access permits an
explicit retry against that same identity and original file evidence.

The native intake page rechecks its complete scope after collecting the private
album list. The project-import page checks account permission before reading
private project details and again after collecting project/stem state, before
releasing its HTML and browser configuration. Its consumed source query is closed
so a later permission read can observe current SQLite state.

Intake mutations own their transaction. On MySQL, each uses READ COMMITTED for
that transaction only, keeps the canonical workspace/session locks, and repeats
current scope after its work and before commit. This final check can observe an
independently committed permission change and roll back all song, metadata,
asset-reference, intake-state and receipt writes together. The sealed verified
assets object selects this transaction path for staged catalog saves. Ordinary
catalog writes keep their existing transaction behavior; canonical nested helpers
reuse the owned transaction. An ambient caller transaction is rejected.

A rejected save preserves the original staged files and removes its unreferenced
final media copies. Copy preparation may initialize the two existing deny-all
Apache storage controls; tests require their exact paths and contents and allow
no other new final file. Account revocation does not renew a staging lease or
silently create a replacement session.

## Recovery has an explicit next action

The browser stores only bounded identifiers, file descriptors and stable operation
keys. It stores no file bytes, CSRF token, credential or playback URL. Reopening
reads current server status without uploading, committing or starting a player.
Select the original files again and choose Resume. Content fingerprints must match
the immutable manifest before any resumed byte is sent.

Pause retains uncommitted staging until the displayed seven-day absolute expiry.
Reads, duplicate requests, pause and resume do not renew that expiry. Cancel
discards only uncommitted staging; completed songs and projects remain. Expired
and cancelled identities remain tombstones, while completed identities retain
their original receipt. A temporary network error leaves useful progress available.

The shared fingerprint is SHA-256 over a versioned file size, fixed chunk size and
the ordered SHA-256 hashes of every chunk. Browsers hash bounded chunks. Servers
hash actual received multipart bytes and verify the completed physical file again
before committing. Names and byte counts alone are never proof of content.

Each chunk advances a durable acknowledged offset. A repeated exact chunk returns
the original acknowledgement; changed bytes reject. If a process stops after
writing bytes but before committing progress, retry truncates the unacknowledged
tail and writes the exact expected chunk. Missing or inconsistent saved bytes are
reported as unavailable staging, not as completed work.

## Existing REAPER pipeline, durable state

The active v79 browser parser, metadata review and staged project writer remain
in use. Their shared engine supports both the one-project page and the intake
queue. Legacy callers retain their existing protocol.

New project imports bind the exact signed-in account, workspace, production track,
ZIP and extracted-file fingerprints. Probe returns the current target revision
and whether a project exists. Starting a replacement requires explicit confirmation
and that same revision inside the workspace lock. A project created or edited
while the prompt is open requires a new review. An already initialized upload
resumes its immutable baseline without asking for an unrelated replacement.

Parsing prepares metadata; it does not approve a save. Save Import follows explicit
review. Project-only review leaves song title, mood, credits, listening master,
artwork and publication unchanged. Those fields remain separate native edits.

Every stage records its operation receipt with its database effects. Project and
stem rows receive the exact workspace ID. Competing tabs cannot create duplicate
rows or activate a partial replacement. The final project activation and original
completion receipt commit together. Current user, workspace membership, recording
mapping, target revision and active project media are rechecked under lock.

Final file copies use deterministic session-owned paths. Original staging remains
until completion is durable. Completion, cancellation and expiry retain a pending
cleanup marker, so a worker stopped just after commit cannot strand untracked
staging. Bounded retries acquire the same workspace/session locks. Referenced
current and historical listening assets, current projects and active stems are
preserved. Pending cleanup continues to reserve its byte/session quota until it
actually succeeds.

## Limits and installation

Intake permits at most 60 uncleaned sessions and 2 GiB of declared staging per
account/workspace, subject to configured per-file maxima. Project recovery permits
20 uncleaned sessions per account and a declared-byte reservation bounded by the
larger of the configured package maximum and 2 GiB. A project has at most 96 stems.
Current host upload/post and free-disk checks still apply; a smaller host limit
requires starting new staging with safe chunk geometry.

Only setup and the existing explicit Database Upgrade install the additive intake,
recovery and operation-receipt tables and indexes. Readers perform no DDL. The
existing Music Workspace and Music Metadata upgrades remain prerequisites. No new
cron is required; bounded cleanup accompanies explicit work and retries. See the
[deployment note](../MUSIC-INTAKE-DEPLOY.txt).

## Ten acceptance criteria

| # | Criterion | Required evidence |
| --- | --- | --- |
| 1 | Multiple intended songs have distinct canonical identities | Actual multi-row upload; one catalog/recording/Player identity per explicit row |
| 2 | File associations survive reload | Master/artwork/ZIP descriptors, exact content reselection, no filename-only association |
| 3 | Current scope and actual upload content are enforced | Owner/workspace/account grant/role/CSRF, host/body/size/content/path validation, revoked native-page access and independently committed revocation before durable writes |
| 4 | Recovery uses durable server progress | Reload without writes, acknowledged offsets, missing staging, real process interruption |
| 5 | Retries and concurrent tabs cannot duplicate effects | Lost init/chunk/row/placement replies, byte-before-state interruption and independent connection locks |
| 6 | Pause, cancel and expiry are distinct | Absolute lease, retained tombstones, completed-resource preservation and bounded durable cleanup |
| 7 | Completion survives a lost reply | Original canonical song/project receipts after commit, including process death before response |
| 8 | Failed or stale projects preserve current work | Revision races, exact replacement review, atomic rollback, historical asset and metadata preservation |
| 9 | The full queue and native project workflow are usable | Desktop/390px/320px Chromium and WebKit, keyboard, useful states and destinations, one page scroller, final image review |
| 10 | The released source is fully qualified | PHP compatibility, actual HTTP, native database/process cases, retained importer/writer regressions, final CI, exact merge and original full Cloud ZIP |

Controlled fixture evidence does not certify physical devices or a live deployed
host. This implementation does not perform a production migration or deployment.

The focused account-authority suite exercises 102 actual PHP HTTP checks, including
both native pages, JSON/multipart requests, a grant revoked after initial scope,
retained retries and exact file/row preservation. Its permission readers are the
canonical implementation backed by SQL role grants; login and legacy host schema
remain explicit fixture adapters. The native suite adds 28 real database checks,
including a separate connection revoking permission after a canonical insert,
full rollback, unchanged ordinary transaction isolation and rejected ambient
transactions. The PHP 8.1 and PHP 8.3 jobs each configure MySQL 8 and run the
retained intake, retained v79 recovery and focused authority native suites, with
their explicit isolated-database reset guards. Both jobs also retain the actual
HTTP coverage. These two hosted native gates remain pending until their exact
candidate logs are inspected; CI registration alone is not execution evidence.
Local MariaDB results are identified separately and do not substitute for hosted
MySQL 8 qualification on either supported PHP version. The existing browser and
retained importer gates remain part of complete release qualification.

## Automatic music folder uploads

Run **Admin → Database Upgrade**, then **Music Library → Map folder on computer**. Accounts with several artist
workspaces choose the destination first. Only track managers can enroll. One connection is available per account
and workspace. Keep the browser open for setup. Download the Windows helper, run it with PowerShell on the
computer with the files, create a code and paste it into the prompt. Check the HTTPS address, select one local
folder, confirm the existing-file choice and verify the destination workspace. Codes are single-use and expire
in ten minutes. Disconnect an incomplete setup before pairing again.

The Windows task runs every minute as the signed-in user, including with the browser closed. A Cloud scheduler
cannot inspect an unmounted PC directory. Sleeping or signed-out computers catch up on a later scan. No new
hosting cron or HomeServer installation is needed. Windows must permit the script to run. On a managed PC
follow the organization's signing policy. Do not relax system security settings.

The task reads top-level MP3, M4A, OGG and WAV files only, excluding links, hidden files and subdirectories.
Use a dedicated local folder. Existing files are skipped by default. It waits at least a minute after a write
and opens each file against concurrent writers. The local index remembers successful versions. The server verifies
chunks and the final SHA-256, then records the canonical draft and its receipt together. Identical folder uploads
by the same user to that workspace resolve to the same draft even after renaming. Changed audio creates another
draft. The scanner never modifies or deletes source audio. Existing manual catalog uploads are independent.

**Review song** opens the exact editor. **Mark reviewed** acknowledges the card without publishing the recording
or starting an AI listening request. The existing private Main Feed receives only a generic message. Details
are loaded for the uploader after checking current workspace rights. The next scan retries pending posts when
a feed is available. No background sidebar chat is created.

Use **Refresh status**, **Pause uploads**, **Resume uploads** or **Disconnect** in the mapping dialog.
Disconnect immediately invalidates the upload key. The Windows task removes itself at its next authenticated
rejection. For an offline computer, remove the specific VP3 Music task from Windows Task Scheduler and its
matching local setup directory under %LOCALAPPDATA%\VP3\Music. The local last-scan.log records file errors.
No browser password or session cookie is stored in the helper. Windows protects the per-connection key for
the current user. The local path and local index remain on the PC.
