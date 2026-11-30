# Proactive engagement, Phone and Gmail recovery

## Evidence and scope

The owner report from build `cc1bef6f8172` confirms Chat opened conversation 35 in
13,755 ms. Its open-Chat pump was running, but two Media reviews failed with
`source_changed` before delivery. The scan contained 17 Media findings, 10 Tasks
findings and 7 Profile findings. An OB1 assessment was queued. App Suggestions
failed assessment validation; the report did not contain its rejection code.
The latest verified proactive Chat post was from November 26.

Gmail read permission and Inbox Review were enabled. Twenty messages had already
been checked and classified, one content analysis completed and one stopped for
no readable body. Connection status alone did not prove a complete import or a
reviewed finding eligible for Chat. No server worker heartbeat was observed;
foreground jobs nevertheless ran, so worker absence did not explain Media's
verification failure.

Chrome subsequently confirmed repeated HTTP 503 responses from
`phone-workspace-v1.php?action=state` for conversation 35, Agent 1. The generic
response does not identify the live database failure. A legacy CRM reproduces
the same failure in the actual bootstrap: its table exists, but the Phone
Contacts query references owner/status columns not yet installed. This aborts
the entire state response, including calls and voicemail.

## Repairs

- Music preferences retain their complete snapshot revision and now separately
  expose a revision for the live owner, Agent, Chat and source-consent scope.
  Each specialist card binds that scope, its own canonical playback revision
  and its exact preference/listening facts. Checking one song no longer changes
  its revision merely because discovery included other songs. Current consent,
  source access, explicit dislikes, changed metadata and measured listening
  remain authoritative. The coordinator's strict equality checks are unchanged.
- Phone checks the owner-private CRM read columns before loading contacts. An
  old CRM yields an explicit Contacts upgrade state, preserving assigned lines,
  calls and voicemail without reading unscoped contacts or running a migration
  during polling. The existing full database upgrade restores contact editing.
- Saved Phone state skips optional bootstrap maintenance, releases the PHP
  session after resolving the identity/page binding, and retains all live
  account, assignment, entitlement and exact Chat checks. Its local projection
  does not call carrier reconciliation, whose transport deadline was the same
  15 seconds as the browser read. Existing call preparation and visitor-state
  paths still reconcile calls; no failed transport is treated as completion.
- An already authorized, due Gmail catch-up page can continue in open Chat
  immediately. New scans retain the worker's two-minute grace; active claims,
  retry backoff and provider/owner/settings fences remain. Opaque continuation
  references now bind the saved mailbox page as well as the policy and due
  time. A fresh page bypasses an earlier page's client cooldown; repeatedly
  failing the same reference still backs off. This does not retry stopped paid
  content analysis or start a first review without authorization.
- `ddd` records only allowlisted Phone/Gmail transport metadata and includes a
  receipt-verified, closed assessment rejection code for any specialist failure.
  Response bodies, URLs with query strings, credentials, email content and
  generated model output are not retained by the transport observer.

## Validation

- The new Media regression fails on the old implementation even when playback
  identity and preference facts match. It now passes through the actual
  coordinator; a real preference change is still rejected. The specialist
  suite passes 54 checks; canonical preferences pass 121 SQLite checks.
- Native MariaDB with the full production bootstrap exercises legacy CRM,
  exact Agent/Chat scope, existing voicemail, all optional Phone features,
  canonical contact upgrade, foreign-owner isolation and blocked reads.
  Locked history or Phone reads leave another same-session authenticated
  request responsive. Locked unrelated product work cannot block saved tabs.
- Native Gmail coverage checks due continuation, stale references, active
  claims, one provider import and duplicate suppression, alongside the existing
  account, classification, privacy and Chat-delivery cases.
- Canonical Initiative runtime, coordinator and cross-specialist brainstorm
  pipelines verify leases, receipts, delivery, source changes, routing,
  bounded retries and duplicate suppression. Browser tests cover Gmail page
  continuation, same-reference backoff, report privacy/copy/download, and the
  existing desktop/mobile Phone journeys.

## Deployment acceptance

Upload the complete Cloud package and run the normal administrator database
upgrade if Contacts shows the explicit upgrade message. Refresh Chat, open each
Phone tab and check that Gmail's checked count advances across pages. Leave the
saved Chat visible with an empty composer long enough for a due specialist
review and OB1 assessment. Confirm a new receipt-verified Chat post rather than
inferring engagement from a connected badge. If failure remains, download the
new `ddd` report: it now includes Phone/Gmail HTTP results and the specific
assessment rejection. The unrelated thumbnail 404 and ScriptProcessor warning
do not diagnose the Phone 503. The paired-device location 401 is a separate
authorization response and is not bypassed by this repair.

The exact production Phone exception and actual live proactive delivery still
require deployment verification. No merge, deployment, model-output validity,
all-specialist health, or closed-browser worker execution is implied by the
local results.

## Remaining Phone failure after ea69be5945f0

The owner confirmed restored YouTube searches. The live report verifies Gmail
digests and specialist posts, Media's handoff and a Research delivery. Phone
continues to show the generic unavailable state even after a hard refresh. The
latest report also records an Initiative `storage_error`; that separate job
does not establish the cause of the Phone failure.

The copied report's last twelve requests can omit Phone when unrelated polling
is busy. The follow-up retains the latest Phone state request separately,
including its eventual completion if it aged out of the general request list.
The endpoint supplies only closed fault categories, a Phone component, an
allowlisted source basename and line number through response metadata and its
error JSON. Diagnostics still do not read response bodies or retain exception
messages, SQL, query parameters, phone numbers or credentials. Existing
authentication, assignment, Chat scope and explicit-upgrade responses remain
unchanged. A native missing-column fault verifies the complete HTTP response
and recovery; browser tests flood the request list before the Phone response
arrives and check Copy/Download and owner isolation.

This follow-up repaired failure visibility. The owner then reported the exact
remaining failure described below.

## Confirmed call-companion collation repair

The report from the diagnostic candidate identifies `call_companion`,
`storage_collation`, `phone-call-companion-v1.php` line 96. A native MariaDB
fixture reproduces that exact HTTP 503 and diagnostic through the unmodified
controller and full production bootstrap: the saved contact has an approved
paired phone, and a completed call has one shared information item.

The call-share installer specified `CHARSET=utf8mb4` without a collation, while
the pairing/information tables specify `utf8mb4_unicode_ci`. The companion
projection joined their opaque string IDs directly. Incompatible collations
therefore abort the complete Phone state, hiding otherwise valid connections,
contacts, recent calls and voicemail. A legacy CRM link can have the same issue
in the preceding device lookup. SQLite-only companion coverage could not expose
the native collation conflict.

The repaired read compares device, profile and exchange tokens as bytes
(`CAST(... AS BINARY)` on MySQL/MariaDB, `CAST(... AS BLOB)` on SQLite). This
changes no names, message text or database collation. Owner, exact original
Chat/call, approval, current profile revision, request permissions and expiry
checks remain in place. New call-share tables explicitly use the canonical
collation; existing tables need no conversion or polling-time migration.

The native HTTP suite passes 47 authenticated requests. Coverage includes the two mismatched-collation lookups, one exact
shared item, all four saved sections, unchanged stored collations, another Chat,
another owner, revoked permission, expired/stale information and changed token
bytes. The same fixture fails at the reported source line before the repair.
Existing SQLite Phone/contact/schema suites remain compatible. A fresh deployed
Phone read is the remaining acceptance step; no live recovery is claimed from
the local reproduction.
