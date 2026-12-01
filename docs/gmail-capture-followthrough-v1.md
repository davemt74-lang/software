# Capture follow-through and saved Annotation history

## Owner experience

A capture stays useful after its reply is sent. The reply action on its source
card shows the existing Gmail follow-through outcome, response deadline, time
zone, and last check. **Open follow-up** expands the native controls in the card:
check Gmail, review an available follow-up draft, read a verified reply, change
the deadline, pause, resume, or mark the exchange resolved.

The confirmed **Reply sent** receipt remains distinct from follow-through.
Waiting, overdue, reply received, resolved, and paused states describe the native
follow-through record. Overdue requires a verified no-reply check after the
deadline; an unverified outcome says **Needs checking**. Preparation and failure
details remain those of the existing native follow-through view. Opening or
refreshing a card does not check Gmail or prepare another draft.

Saved Gmail entries in the Annotation workspace reuse the same capture card.
They show the current owner note, selected text, linked saved reading, extracted
text, reading coverage, and native action outcomes. Historical capture time and
owner-note versus model-interpretation labels remain visible. **Open email**
opens the exact saved source. **Open capture in Chat** appears only when a valid
canonical Chat message already exists; reading history never publishes a card.
Pending/failed email attempts and Browser Companion/manual page histories retain
their existing review flow.

## Canonical records and authorization

The feature adds no schema, watcher, follow-up scheduler, action ledger, or
parallel annotation store. It projects existing encrypted captures, action
receipts, native drafts/sends, and `agent_email_followthrough_v1` records.

A sent reply action adds one optional field:

```js
followthrough: null // No native follow-through record.
followthrough: {available:false} // Current access or binding cannot be proved.
followthrough: {available:true,item:nativePublicItem,href:exactNativeChatUrl}
```

The nested item uses the unchanged native public DTO. Capture binding verifies
the originating draft, operation, confirmed send, mailbox, authorization,
fingerprint, recipient, and Gmail thread. Follow-through permission is checked
independently of capture access. A failed follow-through check withholds its
private fields without changing the separately confirmed sent receipt.

Annotation history exposes the currently authorized card at
`annotation.gmail_capture_card_v1`. Its Chat message ID is proved against the
scoped mapping and the message's owner, conversation, role, source marker, and
capture ID. Invalid or missing provenance returns zero. Source permission loss
removes private content from every mounted copy; it cannot fall back to cached
history text or old follow-up metadata.

History and card projections make no Gmail, OAuth, or model request and no
incidental database mutation. Explicit projection modes support MySQL
`READ ONLY` transactions without locking grant reads. Native mutation paths
retain their existing connection-first locks and current authorization checks.

## UI integration and preservation

Chat exposes the shared `mountGmailCaptureCard(host, card, options)` and
`openGmailCaptureCard(card)` continuity methods. Annotation history uses the same
renderer and callback bridge. Native follow-through views survive same-source
refreshes and buffer changed state while a deadline is being edited. A different
source revision disposes the old view. Closed history, removed hosts, Chat
switches, participant changes, and source denial fence late callbacks.
Annotation's full report stays within the Chat area, leaving the header and
composer footer visible on a phone and using one outer scrolling region.

Native follow-up draft/reply navigation rereads the exact capture action. It
requires the same source revision, follow-through reference, nonregressing native
revision/state version, and exact draft or reply target. Existing composer
navigation checks protect edited email drafts and pending Agent/image directions.
Opening a saved Chat card preserves typed Chat text. Native email restoration
retains pending Agent/image instructions even when its message body is unchanged.
Unsaved or publishing writing preferences keep the email editor open until those
changes are finished; active email requests also finish before Chat navigation.

Passive action refreshes cannot replace an attached source revision. If the
saved note or reading changed, the pending attachment keeps its reviewed identity
and requires removal, review, and explicit reattachment before Send. An unchanged
source can receive updated action outcomes without disturbing the pending request.
Superseded reads cannot overwrite newer results or generate a false error notice;
actual refresh failures leave a visible retry instruction.

## Acceptance score

Each row is one point. The PR earns a point only after its relevant acceptance
checks pass. The final PR description records the measured score and evidence.

| Point | Required behavior |
| --- | --- |
| 1 | Source cards show canonical waiting, overdue, replied, resolved, and paused outcomes independently of confirmed Send. |
| 2 | Deadlines, time zones, last checks, uncertainty, and preparation states remain honest native projections. |
| 3 | Inline native controls and exact draft/reply navigation work without an effect or new paid work merely from a read. |
| 4 | Saved Annotation history shows current notes, linked OCR/interpretation, and coverage from the same authorized capture. |
| 5 | Actions/outcomes and Chat-card identities reuse canonical records, including captures not yet posted to Chat. |
| 6 | Exact email/Chat navigation and refresh preserve typed Chat, email edits, deadline edits, and frozen attached-source review. |
| 7 | Owner, Agent, Chat, participant/Phone, source-grant, and independent follow-through-grant boundaries hold. |
| 8 | Native MySQL read-only history/card projections make no provider/model request or database change. |
| 9 | Late responses, stale versions, replaced sources, closed history, and revoked access cannot restore old private state. |
| 10 | Desktop/phone journeys, existing Gmail/Annotation regressions, and the complete production package qualify. |

`tests/gmail-email-capture-reply-v1.php` exercises real capture, draft, send, and
follow-through kernels on MySQL with deterministic physical-provider doubles.
It includes lifecycle and scope cases plus read-only projection and table-hash
checks. `tests/gmail-capture-reply-browser-v1.mjs` loads production Chat, capture,
composer, follow-through, and activity scripts with deterministic transport.
`tests/annotation-workspace-browser.mjs` and the existing capture/Chat/follow-through
suites retain their native regressions in CI.

These acceptance checks qualify application behavior and package integrity. Live
Gmail delivery, OCR quality, and the operating-system sharing picker require
their normal deployed checks. No actual message is sent by these fixtures.

## Deployment

Install the complete Cloud ZIP and refresh the Chat, capture-card, native
follow-through, and activity-workspace assets together. This change adds no
database migration. The release metadata identifies this feature as
`gmail_capture_followthrough: native-outcomes-and-annotation-history-v1`.

After installation, inspect a sent capture reply with a response deadline in
both Chat and Annotation history; open its native follow-up controls, preserve a
deadline edit across refresh, and review its exact received reply or saved draft.
Check a manual capture with a linked image reading and an unposted capture.
Keep a typed Chat request while opening its source card and email.
