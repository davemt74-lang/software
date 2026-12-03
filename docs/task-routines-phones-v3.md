# Task templates, recurring routines and connected-phone lists

## Delivery plan and scoring

Each section targets **10/10 on software-verifiable acceptance**. Final scores require the exact PR head's relevant hosted checks, including native MySQL, to pass. Physical microphone and installed cron/phone operation remain deployment acceptance.

| Section | Target | Acceptance gates |
|---|---:|---|
| Reusable templates | 10/10 | Reviewed source snapshot; canonical independent instances; preserved values and old completions; fresh open state; stale review detection; source policy on replay; atomic failure rollback; archive/restore |
| Recurring routines | 10/10 | Daily/weekly/monthly/custom calendar intervals; IANA/DST/month-end anchors; actual existing CLI scheduler; bounded one-cycle catch-up; pause/resume; frozen version; persisted history; concurrent scheduler uniqueness |
| Connected-phone sharing | 10/10 | Exact current phone credential plus explicit per-list grant; independent view/check/add permissions; shared canonical state; current membership/policy/Agent/owner checks; selective revocation; no private notes; safe lost-ack replay; atomic batch grants and concurrent writers |
| Popup and phone UI | 10/10 | One owner specialist popup; desktop and 390px flows; Requests tab integration; real canonical HTTP writes; controlled dictation; preserved retry intent; revoked-data clearing; no horizontal overflow or extra nested scroller; no list-content local storage |

## Source and authority

Templates store reviewed owner/Agent snapshots of up to 50 non-archived canonical tasks, with source bindings. A preview includes the complete source revisions and memberships, so an added item invalidates an earlier review. A copy uses the existing canonical list and task mutation kernels in one account-locked transaction. Fresh identities and child rows commit with the parent receipt; an interrupted acknowledgement can replay the same result. Source permission is checked again before using a saved snapshot, including on receipt replay and CLI dispatch.

Routines freeze the snapshot when scheduled. Their repeat clock is anchored to the original local day/time, preserving month-end and later wall times across DST. The existing reminder CLI creates at most one cycle per due routine per tick, advances beyond now, and records real cycle list IDs. Each cycle gets one-time reminders so the routine owns repetition. No page poll creates a cycle. A failed source or save pauses that routine for explicit review, keeping the due queue available to others. Pause/resume and template archive retain earlier cycles. Active routines are capped at 50 per owner.

Phone grants bind one list, Agent namespace and current device credential. Pairing alone gives no list access. The holder endpoint stays under the existing narrow HttpOnly-cookie path and retains JSON, custom-header, origin and transport checks. Each request locks the owner before reloading current device, generation, grant and source. Phone projection includes only the selected list name and permitted task title/status/priority/due fields. It omits notes, other memberships, Chat, account data, secrets and template snapshots.

Phone check-off and add use existing canonical task kernels, account serialization and durable request receipts. Check-off requires the exact current task revision and membership; add binds the current parent list/grant. Source and permission checks precede replay, so a receipt cannot resurrect revoked access. Parallel distinct requests for the same normalized item name still produce one canonical membership. A sharing batch validates all selected phones before changing any. Credential rotation requires explicit re-sharing; other phones keep their independent grants.

## UI and deployment

Templates, routines, history, per-phone permissions and activity render inside the existing owner specialist popup. The phone module appears in Requests, stops capture/polling on scope loss and uses the current phone generation. It presents completion only after the canonical response, retains a lost-ack request identity, clears revoked content and never stores list content locally. Template copies and routine cycles start private and can be explicitly shared as individual lists.

See [TASK-ROUTINES-PHONES-DEPLOY.txt](TASK-ROUTINES-PHONES-DEPLOY.txt). Run `upgrade.php` once and keep the existing reminder cron. List sharing is in-app; it does not turn on push, change receiving preferences or add another background worker.
