# Scheduled call recovery

Phone → Contacts → contact → Scheduled call history offers **Retry call** and **Reschedule call** for a missed window or a confirmed unanswered carrier call. Both open a new one-time Operator schedule for review. Retry starts with the next available minute; the owner can choose a different date, timezone, duration or objective before saving. The source result remains in history. Recovering a daily or weekly occurrence leaves the repeating series and its next due time unchanged.

The editor previews one call time, or the next three daily/weekly occurrences, before Save. The backend uses the same local-time parser and Calendar recurrence projection as Save and the worker. Phoenix midnight, UTC day boundaries, weekly DST shifts and nonexistent spring-transition times follow the canonical Calendar behavior. Changing date, time, timezone, duration or recurrence invalidates the preview; an older response cannot approve changed fields. Previews are read-only, private GET requests. No carrier, microphone or permission mutation is made.

## Recovery boundary

`recover_phone_contact_schedule` requires authenticated private owner/Agent/Chat scope, POST, CSRF, the current contact revision and an exact source event/start/revision. It owns its transaction and serializes with the existing owner lock, using current locking reads for the source Calendar event, occurrence, assignment and carrier attempt. A request cannot inherit an earlier MySQL consistent snapshot. Historical Chat attribution cannot be reassigned by a caller.

Eligible sources are an expired native missed/blocked/prepared window with no transport attempt, an expired one-time Calendar observation, a committed pre-transport veto, or a signed terminal unanswered call. Terminal outcomes require both the native occurrence and matching ended browser-call receipt. Busy, no answer, failed, canceled and ended-before-consent/no-input are eligible. Declined or completed conversations, unresolved submissions, uncertain carrier acceptance, changed assignments/destinations/lines and current recipient opt-outs cannot authorize recovery. An active original window without a terminal result stays blocked.

The server generates `recover-SHA256(owner|event|start)` as the mutation identity. The existing owner/contact-bound Calendar source reference persists that identity without a new schema. The same source can create only one replacement under the owner lock, regardless of client mutation IDs, tabs, double submits or lost replies. An exact replay acknowledges the saved result without advancing assignment revision or rearming dispatch. Different details conflict. Canceling the replacement cannot make the original request reusable. History links to the existing replacement.

Recovery calls native atomic schedule Save with Operator enabled and recurrence `none`. Current assigned-line access, Auto Call and recording permission, calling hours, contact revision and canonical Calendar conflicts are rechecked. No new permission is granted. Save never contacts the carrier. The ordinary worker later rechecks authority, recipient opt-out, daily limits, minimum spacing, phone availability and call context before its committed, single-use carrier reservation. A policy change after Save can still veto dialing. There is no automatic retry loop.

## Verification criteria

| Section | Completion evidence |
| --- | --- |
| Original result and recurring schedules | Native missed result survives recovery unchanged; recurrence and next due time stay intact. |
| One replacement per occurrence | Stable server identity; exact replay; changed replay rejection; canceled replacement cannot rearm; repeated worker ticks submit once. |
| Current authority and safe transport | Owner/Chat/participant/CSRF boundaries; current permission and recording checks; original window fencing; line/contact changes; signed terminal result; unresolved/uncertain/declined calls blocked; post-save revocation enforced. |
| Timezone preview | Same parser/projection as Save; one/three dates; Phoenix and Kiritimati day boundaries; daily skipped DST occurrence and weekly DST wall time; GET numeric parsing; no writes. |
| Browser recovery | Reviewed replacement at desktop and 320px; locked one-time Operator setting; preview invalidation and stale-response fencing; single-flight submit; private teardown; history retained; no call or microphone from opening, previewing or saving. |

`tests/operator-schedule-recovery-v1.php` runs against SQLite and the hosted disposable MySQL 8 database. It reuses the production Save → worker → injected carrier → signed callback path. `tests/phone-workspace-v1.mjs` covers request ordering and private teardown. `tests/phone-workspace-v1-browser.mjs` covers real Chrome desktop/mobile forms, existing audio behavior and the new recovery journey. Existing Phone, Profile, Calendar, menu and Store suites remain release gates.

Software completion requires all five sections above to pass on the final revision, including hosted MySQL and browser gates. An actual answered carrier call and logged-out Profile call on the deployment remain user acceptance checks; local injected-carrier tests do not establish those live outcomes.
