# Profile image use in owner Chat

## Purpose

A visitor's completed Profile render should tell the owner that their reference
images were used. The owner should be able to see those references, inspect the
finished creation, and reply in the same visitor conversation from Main Chat.

This extension uses the existing Profile conversation, image request, event,
attention, native Chat card and owner reply systems. It does not create a second
image job, owner question, Knowledge store, or reporting aggregate.

## Owner experience

The existing visitor card gains an image-use section containing the visitor's
request, the collection name, the original reference images used, and the
finished creation. A revision has its own completed render identity. The card's
reply control opens the existing reviewed owner reply form.

The Profile specialist shows the same verified image information in the
conversation. Reference images are distinct from the visitor's uploaded input.
An unavailable original reference retains its historical label and an explicit
unavailable preview; the UI must not substitute the asset's current contents.

An earlier render remains historical context when a visitor sends another
message. Sending a reply always uses the current conversation and turn revision.
Reading a notice does not take over the conversation or send anything.

## Completion and delivery

Only an image request with a saved successful result and the exact canonical
execution receipt may become a completion notice. Queued, staged, failed,
cancelled and unconfirmed requests do not qualify. The existing deterministic
result `message_sent` event is the notice identity.

Attention is recorded in the same transaction as the completed result and its
receipt. Retrying publication, delivery or polling must not create another
semantic notice. The existing native card owns presentation, including after a
normal Agent answer, so generic coordination does not announce it again.

Saving the native Chat card records delivery; it does not mark the render read.
The browser acknowledges only the exact image-use groups actually visible in
the current card. Below-fold images and a dropped delivery response stay unread
and discoverable. Multiple tabs and separate owned Chat copies can acknowledge
the same saved completion once, without starting a visitor pickup deadline.
Away and Do not disturb govern live pickup, not private image review.

Completed image conversations receive a narrowly verified exception to normal
Agent-mode first-delivery filtering. Pending notices are considered separately
from the latest conversation/history limits. They do not manufacture an owner
input request or change the owner's configured response mode.

## Images and authority

The private media action is `owner_image_notice` on `api/profile-agent.php`.
It accepts an exact owned Profile conversation, completed request, result or
selected reference, and an optional exact Main Chat scope. Reads require current
account, Profile Agent and Profile Chat authority before and after loading bytes.
Native Chat links also carry the owned Chat conversation and Agent binding.

The result is checked against its saved output hash. A reference is checked
against the render's frozen asset ID, content hash, revision, MIME type, size
and dimensions. Changed, removed, transferred or inaccessible source bytes are
unavailable. A historical owner review does not require the public catalog to
remain approved or generation to remain enabled.

Media responses are private and not cached. They prohibit MIME sniffing,
cross-origin embedding and executable content. Saved Chat markers contain
identities, not image bytes, storage paths or provider URLs. The browser checks
the expected endpoint and exact request/reference identities before embedding.

Newly displayed or explicitly refreshed previews fetch authenticated bytes with
the browser cache disabled. A verified preview can be reused within the same
unchanged view; ordinary status polling does not download every full-size image
again. Changing the owner, Chat, visitor, source or permissions cancels pending
loads and releases the view's private image objects. A fresh byte read that no
longer matches the frozen reference produces the unavailable state.

## Replies and existing systems

Replies retain the existing owner authority, turn revision and operation request
ID. The owner reviews the reply and explicitly sends it. Retrying after a lost
acknowledgment recovers the same saved operation instead of sending again.

Knowledge Access Allow/audience controls and existing Knowledge folders remain
authoritative. Showing or answering an image-use notice does not grant future
Profile visitors access to a saved answer or source. Free render allowance and
completed image analytics keep their existing counting rules.

## Acceptance requirements

1. One verified completed render or revision produces one native owner notice.
2. Incomplete, failed or mismatched evidence produces no completion notice.
3. First delivery works for an otherwise undiscovered Agent-mode conversation.
4. The exact completion remains retrievable beyond recent message limits.
5. Reference and result previews are from the exact completed request.
6. Changed sources show unavailable previews without replacement pixels.
7. Current owner, permissions, conversation and Main Chat scope are rechecked.
8. An owner reply reaches the current exact visitor conversation once.
9. Native presentation prevents a competing generic completion announcement.
10. Desktop/mobile presentation, SQL, HTTP and release integration are verified.

Deterministic verification uses isolated databases and simulated image providers.
Installed-site acceptance is described in
[the deployment notes](PROFILE-IMAGE-OWNER-NOTICES-DEPLOY.txt).
