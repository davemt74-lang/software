# Companion submissions: saved projects and closed-editor auto-add

## Use

Run Database Upgrade after deployment. In Connected phones, select a phone, open Permissions, enable Editor uploads, then choose its Editor submission destination. The default is Media library only. Selecting an owned saved project associates future submissions with that project's media. Enable automatic append to place future submissions on its saved timeline even when every editor and Chat page is closed. Save Editor destination applies this choice; existing media stays where it is.

The companion Editor tab shows only that selected destination. Take Photo, Record Video and Choose Media still require local review and explicit Submit. It never receives the owner's project catalog or permission to read/edit saved projects. Each successful submission also saves its private library asset and high-priority Video Specialist receipt in Chat through Top of Mind. This path makes no model call and does not require an enabled paid Video Specialist slot.

The editor's Source selector switches between All my media and This project. Project media includes associated submissions and existing timeline sources. Photos, Videos and Audio filters apply within that selection. Its existing Auto-add button controls local imports and unassigned arrivals in this browser; a phone's saved destination and server append setting take precedence for routed submissions. Manually using + remains available.

## Behavior and boundaries

The selected destination revision is pinned when the holder chooses a file and checked again inside publication. If the owner changes the route during review/upload, a project is deleted or changes owner, its JSON is invalid, or its 300-clip/24-hour limit would be exceeded, the valid media still reaches the private library and Chat with placement marked Needs review. It is never silently sent to a different project. Editor permission revocation still blocks upload and clears staging. A cached preceding-release upload may finish under its old library-only contract after the upgrade; it cannot authorize a new project route.

Publication saves the private asset, deterministic clip, destination receipt and specialist Chat receipt in one database transaction. Independent writers lock the account before the device and project. Replayed chunks and simultaneous retries produce at most one asset, Chat receipt and timeline clip per submission. Photos append to visual lane 0 for five seconds. Video uses its supplied browser duration, or ten seconds if unavailable. Original media remains unchanged; codec decoding, transcoding and final video rendering are separate capabilities.

Every update to an existing saved project requires a source revision. A stale/cached browser receives HTTP 409 with the current owned snapshot, preserving phone arrivals. A visible editor refreshes saved-project changes, merges append-only phone arrivals into local edits, and moves new clips past locally edited visual timing. Other concurrent edits pause autosave and offer Load saved version or Save my work as a copy. Text entered during an in-flight save remains unsaved until acknowledged by a later save. Loading a saved version asks before replacing unsaved edits.

Project choices are limited to the 100 most recent owned projects; an existing permitted destination remains selectable. Project media associations return the latest 500 assets, while saved timeline sources are resolved independently. Library intake, conversation binding, owner session checks, current asset ownership and existing media limits remain enforced. A delivery/announcement receipt does not prove the owner heard a voice announcement.

## Verification ledger

Scores concern the stated software contracts, not physical-device acceptance or release completion.

| Section | Local score | Evidence |
| --- | --- | --- |
| Owned destination and permission boundary | 10/10 | Production owner/holder HTTP endpoints; CSRF, page binding, companion rejection, foreign projects, stale revisions and revocation |
| Closed-editor placement and media retention | 10/10 | Real chunk publication into stored projects without editor/Chat pages; retry, project-media-only and library modes; changed destinations, malformed/full timelines, ID/time bounds and withdrawn ownership |
| Concurrent publication and stale saves | 10/10 | Independent PHP processes against native InnoDB: simultaneous appends/retries, competing browser save and two owner tabs; actual HTTP 409 snapshots |
| Open-editor merge and companion review | 10/10 | Actual canonical editor and companion DOM runtimes: pinned destination, escaped titles, routed deduplication, retained local trims, arrival during save, reload/copy choices and in-flight text |
| Existing phone/editor/specialist regressions | 10/10 | 26 local PHP, HTTP and DOM suites across private Chat, camera/recording, specialist runtime, Top of Mind, canonical editor and explicit upgrade checks |
| Release qualification | Pending | Hosted checks on the final published revision must pass before merge. Local Chromium cannot start in this executor because Unix sockets are unavailable; hosted browser checks remain required. |

Primary commands:

```sh
php tests/phone-project-routing-v1.php
node tests/phone-project-routing-http-v1.mjs
node tests/phone-project-routing-dom-v1.mjs
node tests/phone-project-companion-dom-v1.mjs
php tests/phone-project-routing-mysql-v1.php
```

HTTP tests accept `VP3_PHP_BINARY`; DOM tests accept `VP3_DOM_MODULE`. Native database tests require `VP3_TEST_MYSQL_DSN`, `VP3_TEST_MYSQL_USER` and `VP3_TEST_MYSQL_PASS`; they create and remove their own random disposable database. Local concurrency evidence used MariaDB 10.11/InnoDB with native PDO prepares and repeatable-read isolation. The existing Phone MySQL CI gate runs the same checks on its MySQL service. New checks stay in the reviewed workflow set; production packaging verifies both PHP helpers and the new project coordinator are present.

Physical iPhone/Android picker/recording behavior, Safari lock/resume and device codec coverage remain device acceptance checks. Advanced specialist editing, captions and finished-video export are outside this routing release.
