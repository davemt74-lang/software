# Gmail inline selections and saved annotations

Opened private Gmail messages support direct mouse/pen area selection in formatted
and plain views. Drag over the email body to mark a region; no Capture area button
or separate capture mode is needed. The blue shaded boundary and dimensions appear
during the drag and remain after release. A click without dragging retains the
email's normal link behavior. Escape cancels the current drag.

Hold Shift to use native mouse text selection. Touch scrolling and native text
selection remain available. Email actions reads the current native selection,
including when clicking the toolbar would otherwise move focus out of the email.
Right-clicking a selection uses the same selection path.

## Notes and highlights

Save annotation keeps the selected text or area and an optional owner note. It
does not call a model or require enabling the paid Annotation specialist. Saved
annotations appear in the email's Saved annotations list and in the existing
Annotation specialist history. The source email, owner, Agent and Chat stay bound
to the saved record. Retrying a lost save reply uses the same request identity.

Opening the reader restores its first page of saved highlights through a bounded,
read-only endpoint. It makes no Gmail refresh, model request or incidental
background-work dispatch. More annotations loads the next page. The original
email is rechecked before a saved annotation is reopened or used for an action.
Revoking source access withdraws the corresponding private notes and highlights.

Text highlights use an exact quote, nearby context and text offsets. They follow
the passage when the email reflows. A unique exact quote can also match between
formatted and plain MIME bodies. Ambiguous or unavailable passages are not marked
at an invented location; the saved text and note remain readable. Image-only
regions restore only in their original view and matching layout dimensions.

New AI analyses retain their selection anchor too. Older saved analyses can
restore a unique matching text passage. Raw screenshot pixels are not retained.
Capture borders, shading and saved highlights are temporarily hidden while the
selected area's actual pixels are captured, then restored afterward.

## Capture-to-action handoff

Choosing an action from the right-click menu or Email actions opens its editable
form, moves it into view, and fills the relevant fields from the current capture.
Selected text, the current or saved annotation note, and any existing readable
analysis follow the selection. Task titles use the selected passage instead of
an unrelated date suggestion. Tasks and findings retain the context in their
visible notes or message. Calendar and reminder forms include optional notes;
the native save keeps those notes with the existing source receipt.

Calendar and reminder actions prepare dates and location through the existing
Annotation service when no ready result exists. A long research selection can
use that same service to suggest a short public search phrase. Literal text
handoffs to tasks, findings, or the Agent do not need an analysis. Ready results
are reused, including when switching destinations. Concurrent forms for the
same capture share one in-flight reading, and recovery checks that saved attempt
without dispatching a second request.

For an image-only region, choosing an action continues through the browser's
explicit tab-sharing picker, crops the chosen area, stops sharing, then reads
the image and fills the same action form. Capture alone does not start analysis.
Annotation policy and the existing compute/privacy route still apply. Disabled
Annotation, cancellation, unreadable images, missing details, and failed readings
leave the chosen form available for manual completion. A date-only result keeps
its known day without inventing a time or end date. Relative dates are grounded
in the email's received date, not the day the owner opens the email.

Fields remain editable while preparation runs. A later date suggestion fills
only fields the owner has not edited; explicitly choosing a different suggested
date updates its schedule and location. Newly read image context is appended to
an edited request or notes without replacing the owner's text. A shortened
excerpt is marked and the full read text remains visible. If there is no room,
the owner can shorten the field and add the details or keep the current text.
Partial reminder dates remain visible in Notes until a complete date and time
are supplied. Use current details allows immediate manual review;
an already dispatched reading may finish in Recent analyses. Changing selection,
Chat, or destination fences the previous form, and closing a form stops its
automatic fill. Saving freezes the reviewed payload so a lost-response retry
keeps exactly the same details and native effect identity.

Ask Agent in Chat prepares an editable request containing selected text, readable
image text, annotation notes, and source subject/sender. Prepare in Chat stages
it in the originating Chat; the owner sends it when ready. An existing different
Chat draft is preserved. Research product in Chat and Search Amazon receive only
their reviewed public search phrase, without annotation notes or private source
headers. No opaque source token or raw screenshot is inserted into a Chat prompt.

## Storage and deployment

This uses the existing encrypted `agent_gmail_captures_v1` records. Manual records
have `kind=annotation`, `state=saved`, no provider answer and no AI result. Existing
analysis records retain their original interpretation and retry identity. There
is no new annotation table or schema migration for this change. Existing installs
still require the email capture tables from the earlier Annotation release.

The Chat asset URLs already include content hashes, so deploying the complete
source updates the reader scripts and styles on the next page load.

## Verification

The existing Gmail and specialist workflows cover direct dragging, visible live
regions, native text selection, ordinary links, image capture decoration removal,
manual note persistence and source boundaries, reload/mode switching, shared
Annotation history, and narrow-screen layouts. API and native persistence tests
cover request scope, no-inference saves, idempotency, encryption, pagination,
source changes, and revocation. Handoff acceptance covers automatic text/photo
preparation, shared in-flight reading, partial dates and location, edit preservation,
manual fallback, frozen retries, saved notes, Agent prompts, and public-query
separation. Live deployment and actual browser sharing-picker behavior remain
separate from deterministic provider fixtures.
