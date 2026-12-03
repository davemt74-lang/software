# Owner location on connected phones

In Phone Tracking, select an approved connected phone, choose a **Sharing duration**
(15 minutes, 30 minutes, one hour, or until stopped) and choose **Push location**.
The default is 30 minutes. Changing the selector applies to the next explicit push;
the current share keeps its original deadline and displays its remaining time.
The browser asks for the account owner's current location and updates the selected
phone about every five seconds. The phone's **Location** tab opens to a trip map:
green for the owner's shared point, blue for the receiving phone's independently
shared point, with an accuracy circle for each. This works with one VP3 account and
two paired devices; a second account is unnecessary. Receiving a trip does not
grant or start phone GPS sharing.

When both points are available, the trip shows their approximate straight-line
distance in feet or miles and the owner's remaining sharing time. This is distance
apart, not a road route or travel-time estimate. Paused or stale updates are marked
as last known and shown in amber. Missing location data displays a waiting state.
The map fits both pins; dragging pauses automatic fitting and **Fit trip** resumes
it. Reading time, accuracy and directions to the shared point remain below the map.
Personal location sharing, history, saved-place permissions, arrival alerts and
check-in/check-out controls are under **Your location & check-ins** below the map.

Live updates require the owner's page to stay active. Closing or hiding that page
stops its sensor loop and attempts to remove the share. If connectivity prevents
cleanup, the phone labels updates older than 20 seconds as last known. The share
expires after five minutes without fresh updates. A selected time limit is also
enforced by the server: updates cannot extend it, notification taps cannot resolve
an elapsed share, and expired coordinates are removed on the next read. The phone
also removes an elapsed point locally at its deadline. Until stopped has no fixed
deadline but still requires active updates and the five-minute refresh lease.
Reopening a page never restarts
sharing. **Stop pushing location** removes the shared point and stored coordinates.

Run `upgrade.php` after deploying this version. The migration adds a separate
per-recipient owner-location table and adds its duration column in place for
existing installations. It does not change phone-holder GPS consent.
Receiving the owner's point does not start GPS on the receiving phone. Owner
session binding, CSRF, pairing status, exact recipient and installation identity
are checked before writes, reads and notification resolution.

Starting a share queues one event through the existing phone notification outbox,
when notification delivery and that phone's subscription are enabled. Movement
updates do not enqueue more alerts. Notification taps open the Location tab and
recheck the current share. The owner sees queued, provider-accepted, displayed and
opened outcomes separately. Push payloads contain opaque event references, never
coordinates. The phone's existing foreground refresh runs every three seconds;
updates are polling-based rather than a guaranteed background tracking service.

Street imagery uses OpenStreetMap. If it cannot load, the bundled area map and
city labels provide a fallback; coordinates and directions remain available.

When the receiver is also sharing their location, the owner approaching that
phone triggers one arrival alert per visit through the same notification outbox.
Both readings must be less than 30 seconds old and accurate within 50 metres.
The owner must move from outside 200 metres to confidently inside 100 metres and
remain near the phone for at least ten seconds across distinct owner readings.
An initially nearby owner, a stationary owner approached by the phone, isolated GPS jumps,
stale readings and ordinary polls do not create arrival alerts. A changed phone
position or interrupted observation requires a new baseline.

The Location map shows arrival confirmation and the common notification history
labels the arrival alert. A confirmed receipt can finish delivery after the owner
closes their page; its ten-minute lifetime, device credential and holder sharing
generation remain authoritative. Stopping location sharing on the receiving phone
erases those receipts and invalidates pending arrival sources.

Validation:

```sh
php tests/phone-owner-location-v1.php
php tests/phone-owner-arrival-v1.php
node tests/phone-owner-location-share-v1.mjs
node tests/phone-trip-view-v1.mjs
node tests/phone-owner-location-browser-v1.mjs
node tests/phone-shell-checkins-browser-v1.mjs
node tests/phone-agent-chat-holder-v1.mjs
node tests/phone-location-holder-browser-v1.mjs
node tests/phone-tracking-e2e.mjs
```
