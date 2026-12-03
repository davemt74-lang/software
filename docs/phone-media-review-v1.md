# Phone media review and retakes v1

This release completes the private companion media loop. In an original media Chat card, open **Review take / request retake**, mark the take reviewed, approve it, or send text/voice retake instructions. The paired phone sees fresh status and its original file in **Editor**, with pending retakes also in **Requests**. An enabled PWA subscription uses the existing notification worker. Approval does not edit a timeline.

## Acceptance sections

Each section is complete only when its native/HTTP/browser checks and current-head hosted gate pass. A software score does not claim delivery on a physical iPhone, live microphone recognition quality, or production deployment.

| Section | Completion evidence |
| --- | --- |
| Owner and holder authority | Real private session, current CSRF/page binding, participant denial, native receipt/Agent/conversation/file ownership; paired token, Editor grant, credential and current thread checks for holder reads/files. |
| Durable decisions | Account-first transactions, expected review revisions, immutable operation nonces; retries return current authorized state. Native MySQL tests race identical and competing owner actions. |
| Retake lineage and history | Original and child assets remain private and independently playable; each native child produces one existing high-priority Video Specialist/Top of Mind Chat receipt and owner notice. Parent status changes to New take received. |
| Safe project placement | A retake is filed as managed project media in the original request's project, even after the global phone destination changes. It never automatically appends/replaces a timeline clip, including with an editor open. Deleted projects fall back to retained media needing review. |
| Explicit timeline replacement | Approve a child, preview the exact original saved clip, then confirm. Source/clip ownership, lock, lineage and saved project revision are rechecked. Trim resets to 0; shorter known video duration can leave a gap. Positions, clip ID and other clips/settings remain. Lost responses replay once; stale editor saves conflict. Unknown video duration requires editor review. |
| Recovery and cancellation | Native hash-prefix resume and the existing seven-day local draft vault retain the opaque retake reference. A cancelled, expired, moved or permission-changed request cannot finalize. Discard tombstones fence delayed chunks; cancellation clears staging; at most 20 upload attempts per request. Accepted original/child media are never discarded by these operations. |
| Existing screens and voice | Owner controls remain in the native Chat card; companion controls remain in Editor/Requests. Safe text rendering and narrow-screen layout; no capture/upload on selection or restore. Dictation temporarily holds Chat recognition and fills only a draft. An explicit Send is required; close, visibility/context change and lost microphone lease stop dictation. |
| Notification source and privacy | Owner review decisions enqueue through the existing opaque PWA outbox, atomically when enabled. A queue write failure rolls back its decision; an unavailable source does not block owner review. Dispatch/open only read existing Chat bindings and recheck source revision, pairing, Editor access, credential, expiry and conversation. Quick approval/replacement retains a current alert. The alert contains no file URL or instructions; opening resolves the exact Editor review. Provider/display/open statuses stay in existing notification history. |

## Verification

- `php tests/phone-media-review-v1.php`: native SQLite decisions, routing, private source/receipt checks, cancellation, expiry, stale writes, retained media and shared history.
- `VP3_TEST_MYSQL_DSN=... php tests/phone-media-review-v1.php --mysql`: same native contract on MySQL plus real concurrent processes; absence of the DSN fails this gate.
- `node tests/phone-media-review-browser-v1.mjs`: actual Chrome, shipped owner/holder/draft/upload modules, real PHP HTTP endpoints, independent owner and paired-holder cookies, protected original preview, explicit Send, reload recovery, approval and confirmed replacement.
- `node tests/chat-voice-dictation-v1.mjs`: canonical Chat voice runtime; hold/release, late-result fencing, prior preference preservation, no automatic Chat turn and manual Stop precedence.
- Retain the full Phone media/editor gate, native project-routing races, PWA sources and draft browser suite.

## Installation and limits

Upload the full merged Cloud archive, run **Database Upgrade**, then reload existing pages. Upgrade creates four `vp3_phone_media_*_v1` review/retake/event tables. Live requests never create tables. Existing accepted uploads remain readable before upgrade; new review controls show the fixed upgrade instruction until ready. Historical native receipts can enter review explicitly; no migration sends alerts or calls a model.

No new cron job. Background PWA delivery still requires the already-configured `phone-push-worker-v1.php --once`, server credentials, installed app, granted browser notification permission and a current subscription. Review never overrides OS notification permission or enables Editor uploads. Retake requests expire after seven days. Local draft limits remain five unfinished files / 128 MiB on that phone; browser eviction and uninstalled apps require a device-level test.

All media and instructions remain private to the owner and the specific phone under its current permission. No carrier call, live-host deployment, external message or AI analysis is performed by this release.
