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
source changes, and revocation. Live deployment and actual browser sharing-picker
behavior remain separate from deterministic provider fixtures.
