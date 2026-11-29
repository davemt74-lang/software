# Page understanding and specialist suggestions

“Read this page” produces a saved summary, quoted key points and useful next
actions in the existing protected Browser Companion Agent panel. It reads the
page when requested, including when a text highlight already exists. The
selection and photo workflows retain their previous behavior. The page action
opens a captured-text preview; the owner starts paid analysis using Read page in
Chrome's protected panel. A webpage can modify its own public controls, so a page
launcher click alone never authorizes paid analysis.

The text capture includes up to 6,000 characters of rendered main/article
content, or rendered body content when no suitable main/article exists. Form
fields, editable text, hidden ancestors, navigation, embedded frames, scripts
and extension controls are excluded. It does not read a PDF viewer, inaccessible
frame or image-only page; those can use explicit selection or region capture.
The UI labels partial captures. There is no background or automatic site reader
in this release.

Analysis runs through the existing foreground Conversation service with the
selected Agent, Chat, route, quota and accounting. Its dedicated JSON contract
has no tools. Only captured text, title, source domain and supplied date/time
context enter this analysis; the private page URL stays in the encrypted source
receipt. The existing one-dispatch claim and encrypted answer recovery apply.
Recent selections reopen the original saved result without another inference,
including after a first capture creates its native Chat. Each new page gesture
creates a fresh capture identity so Chat changes cannot inherit an old request.

Key points, Curiosity questions, product research and suggested dates must carry
a literal quote present in the frozen capture. Unmatched proposals are omitted;
this validates provenance, not the truth of a claim. Quotes can be highlighted
inside the protected source review. Calendar details still require review and a
native save. Knowledge uses the real private folder and indexing path.

Research and Curiosity use their current specialist enablement ceiling. Preparing
a request refreshes that state and preserves the current canonical Chat draft.
The user sends the request through the existing Agent runtime. A follow-up keeps
the saved summary and a bounded excerpt as context without rereading the page.
Nothing in this feature directly starts an autonomous specialist job, researches
a product, fetches a link, or changes a calendar merely because a suggestion was
rendered.

## Scoped release checks

The following ten checks define the score for this increment. A passing fixture
does not certify a live provider's summary quality or a user's browser setup.

1. The stable-ID MV3 package includes the page reader and retains its permissions.
2. Explicit page reading ignores a highlight and excludes fields/hidden/embedded content.
3. Captures and analysis are bounded, with truthful partial-coverage labels.
4. Dedicated page inference uses native metering, one dispatch and no fallback.
5. Paid results and invalid received answers can be reopened without paid retries.
6. Suggestions require actual captured quotes and render as text, never executable HTML.
7. Date/Knowledge actions preserve reviewed native saves and existing replay guards.
8. Follow-up questions preserve drafts and reuse the selected canonical Agent/Chat.
9. Current specialist/account/document changes withdraw stale suggestions and late results.
10. Matching full Cloud and Chrome archives reproduce the qualified merged source.

Validation lives in `tests/browser-page-reading-v1.php`, the retained page capture
provider/HTTP/worker suites, the actual browser review suite and the shipped MV3
extension acceptance. Source and archive verification complete check 10 after CI.
