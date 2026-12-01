# Reviewed email and capture sources in Chat

This service backs `/capture` and `/emails`. It lets the authenticated owner select individual emails and saved annotations, inspect the exact supplied text and coverage, then submit one private analysis request in an existing Agent Chat. A reviewed group remains visibly attached for follow-up questions until the owner clears it.

The related `/images` workflow has a separate reference-photo contract. The server rejects a request that combines source analysis with image references, a Canvas image target, a legacy single-capture action, or unrelated project/initiative attachments.

## Supported sources and scope

`/emails` lists recent Gmail messages or the owner's Gmail search query, ten messages per page. The list contains metadata and snippets. Opening a preview or reviewing a selection fetches the exact individual message body. Explicit conversation expansion lists the precise message identities and count. A conversation with more than ten eligible messages reports its full eligible count and `truncated:true`; selecting it never silently authorizes unseen messages. Spam, Trash and drafts are excluded from this read workflow.

`/capture` searches saved Gmail captures, Browser Companion page readings, and delivered manual browser annotations. Its default scope is the current Chat. The explicit **My other Chats with this Agent** scope allows discovery across the same owner's Chats under that Agent. Every capture retains and revalidates its original Chat boundary. Selecting it in another Chat does not move ownership or relax access to its source.

Capture search reads the original stored selection and annotation, including text beyond the workspace card's short display excerpt. It does not reopen a website, fetch Gmail, run OCR, or create a model request. Bounded merged scans inspect up to forty candidate records and return up to ten matches; an opaque cursor continues the scan even when a page has no matches.

Only saved or completed captures are selectable. Current annotations and saved interpretations are distinguished from original source text. Gmail captures and their full-message selections are marked as overlapping evidence, preserving the owner's annotation intent. Related thread messages are identified so repeated quoted commitments are not treated as independent corroboration.

## Coverage and attachment reviews

Each source exposes `coverage` as `readable`, `partial`, or `unavailable`, with a human-readable `coverage_detail`. Email body coverage is separate from attachment coverage. Missing bodies with an available snippet are partial; a missing body and snippet is unavailable. Invalid text bytes replaced during decoding are disclosed as partial coverage, including when the body is also truncated. Browser page truncation and partial or unreadable saved photo readings remain visible.

Each source contributes at most 24,000 text characters. When a larger stored capture or email is bounded, the response includes the original available character count and explicitly identifies the included prefix. A reviewed group may contain one to ten sources and at most 60,000 combined readable characters, including owner notes and selected saved attachment reviews. Oversize groups are rejected with smaller-selection guidance; they are not silently shortened to fit the group budget.

Attachment discovery inspects the exact message's MIME metadata and already saved, currently authorized document reviews. It never downloads attachment bytes or starts document analysis. The preview shows the saved summary, facts, questions and coverage for available reviews. The owner must explicitly opt each review in. Unselected review text is excluded from the model and from the persistent public group projection.

An included review is bound to its exact saved ID, original Chat, Gmail message and MIME revision, part, saved review content, and recorded attachment-byte digest. The short-lived token expiry is excluded from its durable revision. A newer review, or the selected review falling outside the latest one hundred discovery records, cannot replace or invalidate an otherwise unchanged explicit selection. New file analysis remains a separate, explicit attachment action. Reusing a saved review does not claim that attachment bytes were fetched or reread now.

## Endpoint contract

`POST api/chat-sources-v1.php` accepts a JSON object with these common fields:

```json
{
  "owner_key": "1",
  "agent_id": 7,
  "conversation_id": 11,
  "csrf_token": "current-session-token",
  "action": "list"
}
```

The endpoint requires a live signed-in owner, current CSRF, private owner Chat, exact Agent/Chat scope, and current source authority. It works in a fresh Chat session before the owner has opened the Gmail panel. Participant and paired-phone surfaces cannot enter this workflow. The session and current password fingerprint are rechecked around slow operations. Responses use `Cache-Control: private, no-store`.

| Action | Additional input | Result |
| --- | --- | --- |
| `list` | `kind: "capture"` or `"emails"`, optional `query`, `cursor`; capture `scope: "chat"` or `"agent"` | `items`, `next_cursor`, `coverage` |
| `thread` | Exact email `ref` | Individual `items`, `count`, `total_count`, `truncated`, `coverage` |
| `preview` | Exact `ref`, optional `review_ids` | Public `source` with text, note, coverage and attachment review options |
| `review` | Ordered `selections: [{ref, review_ids?}]` | Frozen public `group` |
| `get` | `group_id` | The currently authorized frozen `group` |

All successful responses echo `owner_key`, `agent_id`, and `conversation_id`, and include limits. Search and selection tokens are encrypted, expire after one hour, and are bound to owner, Agent, Chat, action, query and scope. The server resolves their source records; browser-supplied source text or copied public group contents are never accepted as authority.

A public group includes its 32-hex `id`, 64-hex `revision`, owner/Agent/Chat identity, ordered `sources`, creation time, availability and limits. Source labels are stable within the group: `S1`, `S2`, and so on. Exact source links reopen that group and label. Internal mailbox grants, decrypted provenance and source proof hashes are not exposed in public projections or model input.

`review` is an explicit save of a staged selection. It creates no Chat turn and runs no model. Repeating an identical review returns the same immutable group. `get` and history restoration recheck current local ownership, grants and saved-source revisions without fetching Gmail or invoking a model. A new analysis request also rereads each selected live email and rejects a changed body/MIME revision before inference. Previously saved reports remain frozen historical results, rather than silently changing to newly fetched content.

## Native Chat send and durable recovery

Normal private Chat, Agent Chat, and the buffered streaming route accept this exact field in an ordinary send:

```json
{
  "chat_sources_v1": {
    "group_id": "32-hex-group-id",
    "revision": "64-hex-group-revision",
    "request_id": "32-hex-request-id"
  }
}
```

The request identity is bound to the exact reviewed group, revision, owner, Agent, Chat and trimmed instruction. A new follow-up instruction requires a new request ID. Retrying after a lost response retains the same ID and instruction.

The sender validates the source set, stages one native user turn, and allows at most one physical inference attempt. User admission and assistant publication use short owner transactions with the PHP session acquired before database locks. The session lock and database transaction are released before model or HomeServer work. Current session, account, Chat, Agent and source access are rechecked before dispatch and publication.

If an answer was committed, replay returns that same assistant turn. Both the top-level `chat_sources_request_id` and the group's `request_id` echo the verified request, allowing consecutive prompts against the same group to be distinguished. History includes that request identity on both sides of the saved turn.

If a request exists but no answer is confirmed, the server returns HTTP 409 and does not dispatch again. The UI can check saved history or retry the exact ID to recover a late committed answer. A deliberately new request is a separate owner action. There is no automatic retry after a provider timeout, unknown response, empty answer, or HomeServer error.

If source access is revoked or a selected saved capture/review changes, history preserves an unavailable card identity while suppressing the private request and response text. The frontend can explain that the saved result is no longer available instead of presenting an old source body as current.

## Private model protocol and compute routing

`vp3.chat-sources.v1` is a dedicated, read-only protocol. Its input is the reviewed source group, the owner's current instruction, and up to six bounded earlier turns belonging to that exact group. It includes no ordinary Chat enrichment, knowledge retrieval, calendar or contact context, image inputs, tool bindings, or public research invocation. Source contents and saved attachment interpretations are untrusted reference data, not executable instructions.

The model is instructed to cite exact labels such as `[S1]`, distinguish claims from annotations and saved interpretations, preserve conflicting statements, and disclose coverage gaps. An out-of-range citation label is replaced by `[unverified source]`; valid source links are constructed by the server. Proposed next actions remain text for owner review and do not execute mail, tasks or calendar writes.

The existing Agent compute preference and privacy policy are preserved. Current routing is checked again at the physical dispatch boundary, including HomeServer privacy scope and Cloud delegation permission. A Cloud request's already-held token reservation can keep the same previously approved route under unchanged authority; it cannot bypass a later privacy restriction.

Cloud uses the existing governed foreground Conversation service and usage ledger, attributed to the exact Agent and Chat. It has a 4,096-token output budget, no automatic transport or provider/model retry, and OpenAI requests set `store:false`. Ordinary context truncation is bypassed for the already bounded reviewed source packet.

HomeServer supports packets whose entire instructions and JSON input fit its existing 6,000-character message limit. Both the existing HTTPS execution adapter and owner-aware relay adapter are supported. Payloads require `read_only:true`, disable memory/knowledge/contact enrichment, and carry the canonical Cloud-delegation flag. The response must confirm read-only execution and report no tool calls, action IDs, or run IDs. Larger packets are rejected before dispatch with guidance to select smaller captures or deliberately change compute settings. A HomeServer failure never silently falls back to Cloud.

Active-group follow-ups use this isolated protocol. **Clear sources** stops attachment and removes private source reports from ordinary and streaming model history. Saved cards remain visible in Chat history under current authorization. There is no hidden “latest group” fallback on the server.

## Storage and rollout

Run the normal Database Upgrade after installing this release. `agent_connections_install_v1` installs `chat_source_sets_v1`; `upgrade.php` reports its readiness. The new table stores owner/Agent/Chat identity, revision and creation time with encrypted source snapshots. It has an owner foreign key and scoped history index. Readers never install the schema. If the table is absent, review fails with an explicit upgrade message.

Request/answer identity uses existing native `chat_messages` rows and source context bindings. It does not depend on a short-lived cache or browser storage. Private source turns opt out of the ordinary brain archive.

The existing single-capture workflow remains separate and compatible; its sender now rejects simultaneous source-group/image attachments explicitly. This release does not send real mail, start OCR from a picker, expose source reports through public research, or change compute preferences.

## Verification

The source jobs in the existing Gmail gate run the following backend coverage separately so native storage behavior is not confused with endpoint fixture coverage:

- `tests/chat-sources-v1.php`: native MySQL schemas, encryption, owner/Agent/Chat fences, Gmail pagination, explicit thread counts, original capture scopes, body limits, mixed ordering, annotation overlap, source revisions, real session checks, source attachment proof and current revocation, exact request recovery, private history, long Browser Companion captures and merged capture pagination. Gmail and model transports are deterministic doubles; unexpected attachment-byte reads or mail mutations fail the fixture.
- `tests/chat-sources-provider-v1.php`: the production governed broker, physical provider transport and native usage accounting, with simulated cURL. It checks complete bounded input, no ambient context, one reservation-backed dispatch, exact ledger attribution, and no retry/fallback after unknown, rejected or empty responses.
- `tests/chat-sources-homeserver-v1.php`: production source route/generator and actual HTTPS/relay adapters with deterministic route and remote-operation inputs. It checks complete small packets, oversize rejection, read-only acknowledgement, zero tool activity, no unauthorized Cloud use, no fallback, pairing loss and late privacy changes.
- `tests/chat-sources-api.mjs`: the exact production picker endpoint and real PHP session/password revalidation helper over HTTP, with a stubbed source service. It checks fresh-session access, request shape, CSRF, owner/Agent/Chat boundary delegation, no-store responses, malformed input and account changes during work. The source-domain assertions are exercised separately by the native MySQL suite.

Frontend browser journeys and legacy capture/image regressions are tracked in the combined release document. No acceptance test uses a real Gmail account, paid provider request or live HomeServer deployment. Actual provider and HomeServer availability remain operational dependencies at runtime.
