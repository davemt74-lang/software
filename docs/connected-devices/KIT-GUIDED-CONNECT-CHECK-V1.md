# Guided Connect & Check Kit v1

The guided flow lives in the existing **My hardware** installation view. The
new Connect & Check Kit action on a supported purchased kit opens that unit's
existing record and progress card. Chat, the Agent orb, manual installation
fields, connection cards, pairing form, permissions and Builder entry stay in
place. No new account, media permission, service, database migration or physical
command is introduced.

## Flow and evidence

The five software steps are purchased-unit selection, pairing, gateway/USB
contact, component reports and a VP3 round trip. Each uses the current owner API;
approved pairing alone cannot make the gateway online, and a gateway heartbeat
cannot keep an old component report current. Gateway delivery and USB/component
health remain independent. The exact installation is selected inside the
purchased unit's context; identical model names never establish identity.

One available installation can restore its progress from fresh server state.
Multiple installations require an explicit selection. Starting the unit's
simulator selects the exact newly created installation. The simulator uses real
pairing, session, report and acknowledgement endpoints. Its labels remain
SIMULATION; no sensor or output is accessed. Audio exposes four components;
Screen + Camera exposes seven. Power stays unmeasured when no measurement exists.
Component buttons focus the existing diagnostic details, preserving the UI.

Freshness uses server time plus a monotonic browser clock. Stale, suspended,
disabled, revoked and unavailable states withdraw current progress. Text booleans,
future timestamps, mismatched installations, old-session receipts and another
Agent/conversation's acknowledgement cannot satisfy the steps. A successful
round trip means gateway delivery to the selected installation and a saved
acknowledgement in the current private Agent conversation; it is not physical
acceptance. Expired tests and old receipts permit an explicit new test.

An uncertain owner-test response keeps the same request ID, including when the
cached view still displays an older acknowledgement. The guide marks the new
outcome unconfirmed; retry recovers the same durable request rather than enqueuing
another message. In-flight intents are scoped to device, Agent and conversation.
Only the matching server receipt confirms the pending request. This repairs the
same retry path in the retained connection cards.

Pairing review in a unit record locks approval to that exact unit. A code for
another profile is explained and cannot be approved there. Editing a code while
its review is in flight invalidates the pending review. The generic connections
view retains its normal owner-selected unit picker.

USB setup instructions link the existing HomeServer reader. A copyable command
requires a verified-HTTPS endpoint and an explicitly entered local port; it
rejects remote serial URLs, credentials/query/fragment URLs, implicit ports and
shell fragments. The command is prepared for the user's PowerShell terminal;
the browser never launches it. Ports remain in memory and are cleared on dispose.
Native reader behavior and source identity are unchanged from the preceding
[diagnostics milestone](KIT-LIVE-DIAGNOSTICS-V1.md).

## Support download and privacy

Download kit diagnostics performs an owner-authorized unit read, reads the
selected device's bounded history, then rechecks the owner/unit/installation
before creating a local JSON download. A failed final read or owner/selection
change prevents download. It does not send a report to another person or service.

The v1 report explicitly whitelists unit/installation identity, reported versions,
component states and registered bounded measurements, progress states, the
current private-conversation test result and at most 25 diagnostic summaries.
It omits bearer/session tokens, pairing codes and verifiers, local ports, raw
device payloads, private Chat text and other units. Token-shaped text is redacted
even if it appears in an owner-supplied label or a future log summary. Failed
read/export paths clear cached guide progress. Account/participant context
changes dispose the guide and its pending callbacks.

## Software qualification

The bounded target is **10/10 per software section** after local acceptance and
the exact current-head hosted gates pass. The PR records the final score and
merge/source proof; pending CI is not a passing result.

| Section | Completion criteria | Local evidence |
| --- | --- | --- |
| Owner and installation binding | Actual purchase; exact unit/installation; wrong-profile approval blocked; other account isolated | Actual backend browser journeys with two identical Audio kits and one Screen kit |
| Progress and recovery | Independent gateway/component freshness; typed permissions; faults, USB loss, stale reports and revoke withdraw readiness | 53 focused model/export/command checks; simulator and physical-gateway-report browser cases |
| Durable round trip | Correct private Agent/conversation/session; real saved acknowledgement; uncertain response retries one intent | Actual service commits a response that the browser deliberately loses; retry produces no duplicate message |
| Private support export | Fresh checks before/after history; whitelist, redaction and bounds; blocked after failed read or context withdrawal | Focused export regressions and actual browser download/failure/race scenarios |
| Existing UI and compatibility | Original form/Chat preserved; clickable components; no media/physical dispatch; responsive layout | 40 new browser checks; retained connection25 and ownership46; desktop/tablet/mobile screenshots; zero JS errors |
| Release integrity | Existing Section 15 gates, database behavior, current-head CI and source-qualified merge | 105 SQLite device checks, 99 ownership checks; workflow inventory remains26; hosted SQLite/MySQL/browser and broader checks required |

Useful commands:

```sh
node tests/hardware-device-guide-v1.mjs
node tests/hardware-device-guide-browser-v1.mjs
node tests/hardware-device-browser-v1.mjs
node tests/hardware-owned-browser-v1.mjs
php tests/hardware-device-v1.php
php tests/hardware-owned-v1.php
node tests/ci-workflow-consolidation.mjs
```

The source is tracked in [Cloud #1056](https://github.com/davemt74-lang/software/pull/1056),
stacked on Cloud #1053.
Parent release qualification and this candidate's own hosted CI govern merge.
No live deployment is included. Physical sound, microphone quality, screen,
touch, camera, wiring and electrical acceptance remain **pending the kits**.
Protected persistent credentials, authenticated embedded identity, media,
signed updates and per-kit Tracky are outside this flow's score.
