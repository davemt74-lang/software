# Connected-phone notification audit v1

Tracks #1054. This release repairs enrollment and adds evidence for delivery; it does not certify a production push or an actual iPhone display.

## Setup and operation

1. Upload the merged full Cloud package and run Database Upgrade. The explicit Phone installer creates `vp3_phone_notification_preferences_v1` and `vp3_phone_owner_notices_v1`. Upgrade readiness includes both tables. Ordinary reads do not install or repair storage.
2. In **Admin → Phone → Connected phone notifications**, prepare enrollment and enable server delivery with a valid VAPID contact. Preserve the installed protected key; an unavailable key is an actionable failure, never a reason to silently generate a replacement.
3. Run the existing dedicated notification worker once per minute:

   ```cron
   * * * * * /usr/local/bin/php '/home1/ywzyeite/public_html/phone-push-worker-v1.php'
   ```

   The CLI sender requires PHP 8.2 or newer and its existing transport extensions. The scheduled-call and recording workers do not dispatch PWA notifications. No additional cron is introduced by this release.
4. On the phone, use the installed Home Screen app. **Connect** requests OS permission directly from its trusted gesture where supported. New VP3 connections default to notifications On; already-granted permission reconciles without opening Info or requiring a second VP3 enable step. Denied permission is explained without repeated prompts. OS permission remains controlled by the device.
5. Explicit saved Off is preserved. Historical subscription rows in state Off have ambiguous provenance, so migration conservatively preserves Off. Manual Enable remains available; automatic registration cannot overwrite a concurrent saved Off.
6. In **Phone Tracking → selected approved phone → PWA notifications**, send a test, refresh status, expand history or copy notification health. The existing companion Connection/Info test remains available. Tests may be queued while the worker is stale; the UI reports the missing cron heartbeat and does not call that delivery success.

## Delivery evidence

History contains the latest 30 events created in the last 30 days for the selected device, including tests, approval, owner activity and existing authorized sources. It reads the existing native outbox, survives reload and settings/subscription changes, and includes request time, attempt count, current stage, provider acceptance, installation-reported display, authenticated opening, last attempt, next retry and fixed reasons. The underlying terminal outbox cleanup retains records for 30 days after event expiry.

**Queued**, **attempting**, **service accepted**, **display reported**, **opened**, **retry**, **uncertain**, **failed**, **canceled** and **expired** remain distinct. Service acceptance does not confirm display. An installation display receipt does not confirm a person saw the alert. Uncertain sends are never automatically retried. Stable native identities, rate limits, bounded attempts, revision fences and the event-only display capability remain authoritative. Owner and companion test controls preserve a stable intent after a lost response.

The safe Phone health/ddd projection includes sender state, worker observation and latest test state/reason. Copy health also explains subscription and setup requirements. No endpoint, bearer, subscription secret, private response body or notification payload is included.

## Approval and owner events

A pending holder may register only its own push endpoint for its eventual approval. It receives no test, private message, location or owner-inbox authority. Native owner approval saves a credential-bound marker in the same transaction. An installed subscription queues one approval alert; later enrollment or the existing push worker can reconcile a still-current marker for up to 24 hours. Dispatch occurs after commit. Missing subscription/settings do not prevent approval or invent successful delivery. Tapping the generic privacy-preserving alert opens the exact current connection. Explicit Off clears a waiting approval marker.

Phone responses, information acknowledgments/replies, consented camera-session start and accepted recording submissions create deduplicated native VP3 owner notifications in their source transaction. Heartbeats, chunks and idempotent replays do not create notices. The existing Chat/Operator/Top-of-Mind path remains the announcer; this module does not create another Chat post or invoke Agent Voice.

Phone Chat responses reuse the existing cross-page `connected_phone_activity` notification and its exact native message link. Publishing the Chat card does not create a second bell entry. When an information response gains its native Chat card, the saved response notice is updated to that exact message; the same durable notice and PWA source remain in use.

Owner PWA alerts reuse the existing **explicitly owner-authorized Agent workspace receiving enrollment**, including its notification preference, credential binding, owner password fingerprint and conversation authorization. An owner role label or shared account ID alone is insufficient. The native response/session/accepted-submission receipt is re-read at dispatch and opening. Notification taps first resolve an opaque notice, then the private owner API rechecks authorization before returning the native Chat, selected phone or editor link. Each destination retains its own access checks.

Phone Editor submissions notify directly in their existing accepted-upload transaction after project routing and the Video Specialist receipt are saved. The notification opens the saved project when placement succeeded, otherwise the private asset. The existing push worker can also reconcile missed completed receipts from the last 24 hours, at most 30 per tick, using the same stable identity; uploading chunks never notify. It safely skips absent/partial storage. The merged Phone Editor, project routing and closed-editor auto-add behavior are retained.

## Validation and remaining acceptance

Software coverage includes `phone-notification-audit-v1.php` (native PDO; SQLite and hosted MySQL), `phone-push-delivery-v1.php` (leases/races/revocation/retries), `phone-push-delivery-ui-v1.mjs` (automatic consent/enrollment and stale callbacks), `phone-push-http-v1.mjs` (real shipped authenticated endpoints), `phone-push-owner-browser-v1.mjs` (actual Chrome owner UI/history/reload/mobile/lost replies), and the retained service-worker/crypto/transport suites. Existing Phone pairing, communication, Chat, camera, recording, diagnostics and upgrade journeys remain required regressions. CI runs the new native audit on SQLite and MySQL and the owner UI in Chrome.

Physical acceptance remains separate: install the merged build on David's iPhone, grant permission once, send an owner test in foreground/background/locked states, confirm the alert and tap target, inspect the recorded stages, approve a backgrounded enrolled phone, and verify owner alerts and the single existing Chat announcement. No production push, carrier call, live deployment or email scan is part of automated validation. The installed production failure cannot be diagnosed conclusively without its current notification health report.
