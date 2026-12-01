# Replies from selected Gmail content

The next-stage native outcomes and shared history contract is
[Capture follow-through and saved Annotation history](gmail-capture-followthrough-v1.md).

## Purpose

The owner can choose **Draft reply about this capture** from an email selection
or its saved Chat card. The selected passage, private annotation, saved image
reading, and optional owner direction prepare an editable reply in the existing
email composer. The reply belongs to the original Gmail recipient and thread.

The normal composer remains responsible for editing, saving, queued writing,
review, sending, and send recovery. A capture retains the native draft identity;
it does not maintain a second email draft or send ledger.

## Owner flow

1. Choose Draft reply from the capture menu or the saved card in private Chat.
2. Review the captured material and optionally give a short writing direction.
3. Prepare the reply, or reopen the existing reply for that reviewed capture.
4. Review and edit in the existing Chat email canvas. Save draft or explicitly Send.
5. Return to the same capture card to see the native draft or send outcome.

A private annotation supplies drafting guidance. Source text and saved model
interpretations remain reference material, and the outgoing body is visible in
the composer for review. The normal whole-email body is not substituted for the
selected material in a capture reply's model context. Original-message and thread
reads establish recipient, source freshness, and reply authority.

Preparing a reply must preserve a different active email draft and any typed
Chat instruction. If an editor becomes busy or changes while preparation is in
flight, the prepared reply remains saved for later review. Closing a form or
switching Chat fences late UI changes.

## Identity and recovery

The canonical reply identity includes the owner, Agent, private Chat, capture,
and reviewed source revision, including the saved reading's coverage. Reopening uses the same native draft and preserves
its edits. An existing draft is revised through the normal composer; a different
instruction on a repeated capture click does not silently rewrite it.

An explicit request identity also binds its capture, revision, and instruction.
Changed request data is rejected. A lost response can be checked without creating
another draft or another model request. A queued or uncertain writing attempt is
handled by the native draft worker and recovery contract.

Concurrent preparation must converge on that same draft and preserve any newly
committed source note or action. Transactions serialize the exact Gmail connection
before the owner and use current source reads after waiting for those locks.

Current capture authorization and source revision apply to ordinary Drafts reads,
editing, generation, worker advancement, and Send as well as the initial capture
endpoint. Newer-message checks remain part of native reply handling. Reviewing a
newer message must not silently bind an old selected capture to a different email.

The card reads the canonical draft and send receipt. It reports Sent only after
the native send is confirmed. Composer outcome events contain identities, and
Chat rereads only matching capture cards without switching the canvas or changing
either draft. An interrupted status read leaves an explicit refresh notice.

## Acceptance score

Each row is one point. A point is earned by passing the relevant browser, HTTP,
or native database acceptance; the PR records the final evidence and score.

| Point | Required behavior |
| --- | --- |
| 1 | The right-click selection menu opens capture reply preparation. |
| 2 | A saved Chat card opens the same reply flow and its exact saved source. |
| 3 | The server derives and freezes the original account, recipient, and thread. |
| 4 | Drafting uses selected text, saved image reading, private annotation, owner direction, and Email Soul with honest coverage. |
| 5 | The existing composer displays an editable reply and retains explicit reviewed Send. |
| 6 | Current Chat text and existing email edits survive navigation, cancellation, and late responses. |
| 7 | Duplicate clicks, reloads, and lost responses recover one native draft without silently repeating inference. |
| 8 | The same card shows verified native draft/send outcomes and reopens the same reply. |
| 9 | Current source revision, grants, account, Chat, and newer-message checks apply to every native entry point. |
| 10 | Phone layout and the complete capture/composer integration pass, including failure and recovery cases. |

Browser acceptance uses the production capture, card, composer, and Chat scripts
with deterministic transport responses. Native MySQL acceptance uses the real
capture, draft, worker, and send kernels with physical provider transport replaced.
These checks do not claim a live send or operating-system sharing-picker test.

After deployment, check one text capture and one saved image reading, a preserved
email draft, a reply reopened after reload, and the confirmed outcome on the card.
Use the normal Send review for any real email.
