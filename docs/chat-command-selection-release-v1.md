# Reviewed source commands in private Agent Chat

## Product contract

The `/capture`, `/emails`, and `/images` commands let the owner choose several
inputs, review the selection beside the existing Chat composer, and submit one
request. Searching, selecting, and reopening saved results do not start inference.

`/capture` finds saved annotations. Its scope explicitly distinguishes the current
Chat from the owner's other Chats with the same Agent. A reused annotation keeps
its originating Chat and native source authority.

`/emails` searches recent Gmail messages with pagination. Each selection is an
exact message. Expanding a conversation is explicit and shows its message count.
The reviewed group identifies body coverage and attachment inclusion; it does not
claim that an unselected attachment was read.

Captures and emails can share a reviewed source group. The group and submitted
instruction remain attached to the result. Subsequent source questions use the
visibly selected group. Removing it returns to ordinary Chat.

`/images` stages several numbered photos as references for a new image. The
creative prompt can explain how each reference contributes. The number of inputs
is separate from the requested number of outputs. Generated results retain the
ordered reference set and prompt. Existing single-image editing stays compatible.

All three commands preserve the existing page header, sidebar, specialist rail,
and Chat footer. The picker has one scrolling results area and fits phone screens.

## Qualification rubric

Each section is scored against ten observable checks. A point is earned only
after its behavior is implemented and verified; the release requires all ten.

| Check | `/capture` | `/emails` | `/images` |
| --- | --- | --- | --- |
| 1. Discovery | Command menu and optional query | Command menu and optional query | Existing command and multiple-photo action |
| 2. Finding inputs | Search annotations and explicit Chat scope | Recent messages, search and pagination | Library browsing, search and selection |
| 3. Several inputs | Keep choices across searches and pages | Keep exact-message choices across searches and pages | Keep ordered photo choices across searches and pages |
| 4. Review | Selected passages, notes and source identity | Message identity, body and attachment coverage | Numbered previews, removal and input budget |
| 5. Submission | Reviewed selection plus editable instruction | Reviewed selection plus editable instruction | Reviewed photos plus creative prompt |
| 6. Correct execution | Authoritative selected evidence reaches analysis | Exact selected messages reach analysis | All selected image bytes reach generation in reviewed order |
| 7. Saved relationship | Selection, instruction and result survive reload | Selection, instruction and result survive reload | References, prompt and outputs survive reload and reuse |
| 8. Recovery | No duplicate turn after an uncertain response | No duplicate turn after an uncertain response | No duplicate paid generation after an uncertain response |
| 9. Current authority | Source, owner, Agent and Chat checks | Current Gmail and attachment access checks | Source ownership, revision and content checks |
| 10. Usability and compatibility | Keyboard, phone layout and native capture actions | Keyboard, phone layout and existing reader | Keyboard, phone layout and existing editing/galleries |

## Release evidence

All ten behavior checks in each column are exercised by the focused suites below.
The release score is conditional on the required GitHub checks passing for the
exact PR head. The PR records that head, the final score, and the merge result;
the complete Cloud package records the merged commit in `VP3_RELEASE.json`.

| Area | Evidence |
| --- | --- |
| Source storage, scope and recovery | `tests/chat-sources-v1.php`: 78 native database assertions, including exact email/capture overlap, long captures, saved attachment review permanence, session checks and duplicate-dispatch prevention |
| Cloud and HomeServer execution | `tests/chat-sources-provider-v1.php`: 13 governed provider checks; `tests/chat-sources-homeserver-v1.php`: 25 route and adapter checks |
| Source HTTP boundary | `tests/chat-sources-api.mjs`: 74 checks against the production endpoint and real session/password revalidation helper, with a deterministic source-service fixture |
| Source picker and real Chat | 14 picker journeys and 15 production Chat journeys in `tests/chat-source-commands-browser.mjs` and `tests/chat-source-commands-chat-browser.mjs` |
| Exact photo inputs | `tests/chat-image-references-v1.php`: 53 assertions on ordered references, current bytes/revisions, storage, replay and missing-reference rejection |
| Image UI and transport | Production composer, media command, Image Studio and HTTP API suites; provider transport verifies all three selected originals and a four-reference memory boundary below 128 MiB |
| Existing workflows | Native capture and annotation suites, 29 capture Chat browser workflows, 20 shared Media Library picker cases, Profile conversation/call/speech/attention recovery and usage-accounting checks |

The production browser fixtures load the normal Chat sender, composer styles and
tools, Automatic Mission routing, and Chrome research interception. Local commands
and explicit private attachments reach their intended Chat handler; ordinary task
and research routing resumes when the selection is cleared. Phone screenshots
verify both the existing `+` tools control and the new `/` menu, source citations,
the reference strip and Send control, with one scrolling conversation.

Qualification also covers late search/preview/review responses, renewed selection
tokens, unchanged-group re-review during an uncertain send, disabled-composer
ownership, revoked source projections, and exact saved attachment review content.
These are behavior checks; unavailable external services are represented by
controlled failures and do not trigger automatic paid retries.

## Material limits and rollout

- Captures and emails share one reviewed group of up to ten sources, with a
  24,000-character body/capture prefix and a 60,000-character combined text budget.
  Truncation, missing text, decoding loss and excluded attachments are disclosed.
- Attachment inclusion uses an explicitly selected, currently authorized saved
  review. Browsing the picker does not start new attachment analysis.
- HomeServer must accept the complete instructions and source packet within its
  existing 6,000-character limit. Larger selections require fewer sources or an
  explicit change to an available Cloud route in Agent settings.
- New image references support one to four JPEG, PNG or WebP photos, at most
  4 MiB each, 8 MiB combined and 4096 pixels per side. Input count is separate from
  output count. Existing single-image editing remains available.
- Run the normal Database Upgrade after deploying the complete Cloud package.
  The additive `chat_source_sets_v1` table stores encrypted reviewed source sets.

Implementation details and operating contracts are in `chat-sources-v1.md`,
`chat-image-generation-v1.md` and `CHAT-SOURCE-COMMANDS-DEPLOY.txt`. The source jobs in the existing Gmail
gate run PHP 8.1/8.4 with MySQL, HTTP tests and desktop/phone browser journeys.

Production deployment is separate from repository merge and package delivery.
Tests use fixtures and controlled provider transports, never real email sends or
paid image generation.
