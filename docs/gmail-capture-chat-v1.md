# Gmail capture cards in Chat

The capture-to-reply extension is documented in [Replies from selected Gmail content](gmail-capture-replies-v1.md).
Native follow-up outcomes and shared Annotation history are documented in
[Capture follow-through and saved Annotation history](gmail-capture-followthrough-v1.md).

## Purpose

Keep a selected part of an email, the owner's annotation, and the actions taken
from that selection together in the originating private Chat. The capture is a
separate source record; editing the Agent instruction does not remove its source.

## Owner experience

1. Select text or an area in the open email and choose an action.
2. Review the populated form. Ask Agent has a short editable instruction and a
   separate preview of the selected email material.
3. Preparing Ask Agent attaches a source card to the Chat composer. Send remains
   the owner's action. Remove capture keeps the typed instruction.
4. A completed native action publishes or updates the same capture card in Chat.
   Subsequent actions on that selection add results to that card.
5. The card and associated request/answer references survive Chat history reload.
   Open email resolves the exact saved capture through the existing email reader.

The card separates selected email text, the owner's annotation, text read from a
captured image, and a saved analysis. Email content is reference material, not an
instruction to run tools. No additional image analysis is needed to reopen a
card. Raw screenshot pixels are not added to durable Chat storage by this feature.

## Identity and storage

- One canonical saved capture belongs to one owner, Agent, conversation, and
  checked Gmail source. If a selected passage has not been saved, the explicit
  action handoff creates a manual capture without calling an AI model.
- `prepare_chat` returns the canonical capture and a safe display projection. It
  accepts an existing capture and, where appropriate, a ready reading of the same
  selection; it does not accept a reading from a different email or selection.
- A canonical card message stores `source: gmail_capture_card_v1` and the opaque
  `gmail_capture_id`. Request and answer messages use `gmail_capture_ref_v1` to
  point to that canonical card.
- Reads hydrate the card from authorized records. Private text is not trusted from
  browser-supplied card JSON or an old cached Chat projection. Lost source access
  produces an unavailable card instead of reusing the private cached text.
- Current native action receipts provide action titles, states, and available
  destinations. The capture does not maintain a second independent task,
  reminder, or calendar status store.
- A definite rejected action can show Failed; a lost response is Not confirmed
  until the canonical receipt is checked. A retry opens the saved selection and
  its review flow. It does not execute a new effect merely by opening the card.

## Chat integration

The continuity API exposes:

```js
stageGmailCapturePrompt(prompt, conversationId, card, route = 'agent')
refreshGmailCaptureCard(card, conversationId, chatMessageId)
mountGmailCaptureCard(host, card, options = {})
openGmailCaptureCard(card)
```

Staging must succeed atomically: the instruction and its capture are attached
together, or the existing draft remains unchanged. A different existing draft,
wrong owner/Agent/Chat, unavailable capture, participant conversation, or busy
send cannot silently acquire or replace the attachment.

An outgoing attached turn carries:

```json
{
  "gmail_capture_v1": {
    "capture_id": "opaque canonical capture identity",
    "request_id": "stable identity for this reviewed turn",
    "source_revision": "revision of the reviewed source material",
    "route": "agent"
  }
}
```

The server resolves source material for an Agent turn. The client does not submit
the email body, source permission token, or raw screenshot as authoritative
attachment data. A failed transport keeps the draft and attachment available for
an explicit retry with the same request identity. Switching Chat or account
invalidates the local attachment and fences late responses.

The editable instruction uses Chat's 6,000-character limit. Captured source
material remains separate, so a long passage does not consume that instruction
budget. The source revision must still match the material that was reviewed;
changed notes or readings require a fresh review. Native action status changes
do not invalidate the source revision.

The server response and history projection use:

| Field | Purpose |
| --- | --- |
| `gmail_capture_card_v1` | The full currently authorized card, including its canonical Chat message ID and action results. |
| `gmail_capture_ref_v1` | A compact reference on an associated request or response. |
| `capture_id` | Stable source capture identity. |
| `source_revision` | Hash of the reviewed source text, notes, reading, and email identity; action status updates do not change it. |
| `chat_message_id` | The one canonical source card message, or zero before publication. |
| `owner_user_id`, `agent_id`, `conversation_id` | Scope checked by both transport and presentation. |
| `available` | Whether the source may currently be displayed and reopened. |

The renderer is `chat-gmail-capture-v1.js` with styles in
`chat-gmail-capture-v1.css`. It is used for composer attachments, initial history,
incremental history, and direct send responses. Existing user messages must be
eligible for card refresh when their native action outcomes change.

## Public searches

Research and Amazon retain their reviewed public query. The email attachment is
private Chat provenance; it is not appended to an external search phrase.

- Research handoff records `prepared` after the reviewed query is staged in Chat.
  Preparation is not a claim that a report has completed.
- An Amazon action opens its destination from the explicit click and records
  `opened`. It does not claim a purchase or knowledge of the external result page.
- A reserved search tab is closed when preparation fails or its originating
  source scope changes. Retrying an activity receipt does not open another tab.
- Actual Agent or research responses can be associated with the capture after
  the relevant Chat turn completes.

## Verification

`tests/gmail-capture-chat-browser-v1.mjs` loads the production Chat, capture, email
display, and card renderer scripts. The HTTP fixture supplies authoritative
record projections; the browser tests do not certify backend authorization.
The suite covers:

- atomic staging and existing draft protection;
- source attachment surviving instruction edits;
- removal without draft loss;
- canonical source reference in the actual send payload;
- one card with multiple confirmed native outcomes;
- reload and current outcome projection;
- exact-source reopen without another AI analysis;
- unavailable source presentation;
- explicit send recovery and stable request identity;
- unsent attachment restoration by identity and revoked-source send blocking;
- delayed attachment restoration blocking Send before source verification;
- lost completed replies, temporary source read failure, and duplicate-safe retry;
- malformed response identities, changed source revisions, and unavailable
  response projections preserving the attached draft;
- access-denied refresh removing cached source and associated answer content;
- Chat-switch fencing;
- private source separation from public research;
- honest external search status;
- phone width and absence of nested card scroll regions.

`tests/gmail-email-capture-browser.mjs` exercises real email selection, crop,
right-click forms, automatic prefills, source preview, canonical preparation, and
handoff. The backend capture suites separately verify source authority, exact
capture resolution, canonical action receipts, and request replay. The Gmail
Composer workflow runs both browser suites.

These fixtures validate application behavior with controlled model responses.
A real Gmail invitation, an image-only email area, and an existing Chat draft
remain useful deployment checks for actual permissions and image-reading quality.
