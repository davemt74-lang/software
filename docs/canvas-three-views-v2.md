# Canvas views with the shared VP3 footer

The Canvas catalog, editor and running app now share the existing VP3 shell.
The current member header, left sidebar and chat footer markup are retained.
The Canvas workspace supplies an input destination selector; it does not create
another instruction/chat composer or a right-hand conversation panel.

The editor layout recovery is verified with the actual shared sidebar/header PHP,
production chat form and late-loaded Chat styles. In that shell `chat-tools.css`
places the footer in its own grid row. The Canvas now fills the native content
row and reserves footer space only when the footer actually overlaps it. Its
width stops at the existing specialist icon rail, which remains visible under
the shell's normal desktop rules. Earlier simplified fixtures missed both cases.

## Behavior

- Catalog cards use the real active/draft pointers, saved artwork and Hidden flag.
  Search, favorites, grid/list and empty states enhance the server-rendered list.
  Favorites and display preference are browser preferences scoped to owner/Agent.
- Edit links review the actual draft (or active version). The Files rail presents
  the existing HTML/CSS/JS artifact as index.html, styles.css and app.js; these are
  UI labels, not a new filesystem or SDK format. Preview, Split, Source and Changes
  reuse the current source editor, comparison and sandboxed runtime.
- Real revision badges remain visible above the editor; build activity is shown
  beside the existing footer, and testing/activation retain their own controls.
  File tabs choose the existing HTML/CSS/JS buffers; source stays left of preview
  in Split. Compact source actions and secondary guidance leave code visible in
  smaller desktop windows. Build recovery and app settings share the bottom row.
  An empty/new editor scrolls as one Canvas surface when its build controls need
  more room, keeping recovery actions reachable above the existing footer.
  Expanded recovery/settings keep a useful source/preview height and use the
  same primary Canvas scroll surface instead of squeezing the editor to a strip.
- Agent chat, Build new app and Edit this canvas use the same main input and send
  button. An ordinary Chat draft is parked while a coding mode is selected.
  Unsent coding instructions are kept separately for each conversation/app/version
  in this page session. Changing versions never silently retargets that text.
- The first build initializes one native Chat conversation. The normal draft and
  Canvas instruction stay separate through admission and recovery. Existing phone
  and Initiative reply targets retain ownership of the input and send route.
- Ordinary Chat sends open the existing popup. Its transcript is still the same
  live thread; the Canvas remains mounted outside that thread, preserving app
  interaction state. The existing Orb remains visible. Popup geometry centers on
  the actual input form, clears the whole footer and follows the visual viewport,
  leaving room for the Orb outside it. Form and footer resizing are observed.
- Source save, test, repair, activation/rollback, live received source, recovery,
  images, permissions, publishing and phone delivery remain native operations.
  The presentation adds no provider, generated-app network capability or database
  migration. Visible errors and phone receipts do not depend on open details.

## Acceptance scorecard

The editor now puts **Saved version** and **Incoming code** in a single source
panel. Incoming output stays inert, preserves unsaved source when switching tabs
and remains available after a failed run. The Build/Test/Use row has been removed;
testing and activation still use their existing explicit controls. The native
footer reports the saved request state, received bytes and provider duration,
including mobile layouts. Opening an existing app leaves recovery details closed
until requested instead of automatically stretching the editor.

For edits, a source field may be `null` to preserve that exact file from the pinned
original revision. Changed files are complete strings; an empty CSS/JS string
still clears a file deliberately. New builds cannot use null source, missing fields
remain invalid, and the merged artifact passes the original validator. Existing
workflow checks, source/version fences, app records, quotas and the single-attempt
meter remain in force. An output-limit stop is distinguished from other interrupted
responses. Manual recovery can reconstruct a valid compact response against its
original source without claiming provider success or starting another request.

The full-shell browser journey now has 68 checks, including an existing app receiving
code, saved/incoming tab switching, a cutoff that preserves the active preview and
visible mobile footer status. The native response suite has 34 assertions, including
compact edit normalization and explicit recovery with unchanged app data.

The target is 10/10 for these ten concrete acceptance criteria, not a claim that
an arbitrary generated app is correct or that vp3.me has been deployed and tested.

| Point | Completion evidence |
| --- | --- |
| 1. Catalog discovery | Actual template journey: real states, search, grid/list, favorites, escaped titles, empty state and owner preference separation. |
| 2. Complete editor | Full native shell at 1920×1080, 1536×864, 1440×1000 and 1280×800; bounded header controls, visible specialist rail, source/preview height and visible code area. Keyboard tabs and native immutable save/test/use/restore suites remain. |
| 3. Running apps | Same restricted iframe/runtime, available footer, retained iframe during popup and tab changes. |
| 4. One existing footer | Actual production form extracted in the journey; original controls/classes retained, no second instruction field; phone reply destination retained. |
| 5. Existing shell | No changes to member-header.php, workspace sidebar files, chat-legacy footer markup or chat.css; existing header/sidebar element identities and footer form controls are retained through responsive native controls. |
| 6. Popup placement | Centered above actual footer at 1440, 768, 390 and 320 pixels; existing Orb and work tracks remain outside the popup; grown footer repositions it. |
| 7. Correct instruction ownership | Per-version drafts, rejection preserves input, first conversation creates once; native Chat/phone routes and ordinary drafts remain separate. |
| 8. Lifecycle controls | Failed saved v1 with working v2 keeps full editor height, version controls and the startup error; no automatic metered repair. Recovery, live source, workflow, image/gallery/selection, email-source and phone regressions retain native authority and explicit admission. |
| 9. Context safety | Late source/comparison/API responses, changed owner/Agent/conversation/participant and popup restoration retain their existing fences. |
| 10. Delivery | Syntax/patch checks, focused browser/native suites, final-head CI and full package asset checks. CI workflow count remains 26. |

All local journey results are synthetic fixtures using the actual browser modules
and native PHP/API regressions. They do not claim a live model/provider call,
a physical connected phone or a production database session. Final-head CI is
the merge gate; MySQL coverage runs there.

## Validation commands

```sh
node tests/canvas-three-views-browser-v2.mjs
node tests/chat-coding-canvas-browser.mjs
node tests/chat-coding-canvas-email-browser.mjs
node tests/coding-canvas-editor-workspace-browser.mjs
node tests/coding-canvas-source-editor-browser.mjs
node tests/coding-canvas-recovery-browser.mjs
node tests/coding-canvas-live-source-browser.mjs
node tests/coding-canvas-workflow-editor-browser.mjs
node tests/agent-orb-cloud-browser.mjs
node tests/agent-orb-browser.mjs
node tests/chat-history-progress-browser-v1.mjs
node tests/phone-test-mode-browser-v1.mjs
node tests/gmail-capture-reply-browser-v1.mjs
node tests/ci-workflow-consolidation.mjs
```

Native store, job, source, workflow, response and HTTP suites are retained in the
existing HomeServer Runtime Journey. Screenshot evidence is emitted under
`artifacts/canvas-views` and uploaded by the same workflow. Production packaging
checks the new catalog script, styles/template and deploy note explicitly.
