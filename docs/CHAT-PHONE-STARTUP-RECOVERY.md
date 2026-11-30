# Chat startup and cross-page phone recovery

## Reproduced failure

The standalone `api/agent-phone-shell-v1.php` request loaded the normal
production bootstrap and `includes/agent-phone-shell-v1.php`, then called
`vp3_phone_chat_page_v1()` without loading its defining module. After loading
that module, the same request also lacked `vp3_participant_scope_v1()`.
The endpoint converted these PHP errors to a generic HTTP 503 suggesting a
database upgrade, even after the phone tables had been installed successfully.

The shell now loads its phone Chat and private authorization dependencies
explicitly. This preserves the existing owner, Agent, conversation, participant
and page-binding checks. No read installs tables or creates a conversation.
Unexpected server failures log their class, source filename and line without
copying exception messages or private content into the client response.

## Chat recovery

A failed initial history load previously left Chat unready with a generic
warning and no direct retry. Voice then reported that the user needed to open
a conversation, while Canvas tools waited for the ready state.

History failures now show a bounded, plain-language category and the HTTP
status when one is available. The user can retry the original history request
or refresh an expired session. Retry remains a read and does not resubmit an
AI request, change an existing conversation or clear drafts. A detached retry
control cannot reopen history after New Chat, an account change or a participant
change. Existing remembered-conversation fallback and source authorization
remain in place.

Typing or attempting a blocked send keeps the retry control available. A draft
typed while disconnected can carry into the recovered conversation when that
conversation has no saved draft. When both drafts exist, the saved conversation
draft stays in place and the disconnected draft remains in New Chat. Session
refresh also keeps the disconnected draft in New Chat.

Voice reports the connection problem, keeps capture closed until Chat is ready,
and clears its stale connection warning when history recovers. Background phone
activity failures back off from 20 seconds to a maximum of 5 minutes; successful
reads restore the normal 10-second polling cadence. Session/access failures
stop that poller.

## In-app connection report

Press `ddd` outside the composer (the existing `zzz` shortcut also works) to
open the debugger. Local connection diagnostics remain available while Chat is
loading, after history fails, and when the main Chat script fails to initialize.
The report distinguishes browser/runtime readiness, history timeout or HTTP
failure, pending/cancelled/network requests, script/stylesheet load errors, and
phone polling backoff. Copy report and Download report both include these fields.
An unready Chat produces only browser observations; it does not query a saved
conversation's specialist diagnostics without an authorized current context.

The bounded, page-local transport observer preserves native request/response
behavior and does not consume response bodies. It retains only fixed endpoint
or asset filenames, recognized actions, HTTP status, timestamps, elapsed time,
and bounded numeric history identifiers. Query strings, credentials, request
bodies, response text and exception messages are omitted. Account, session and
participant changes fence the snapshot and exports.

## Validation and limits

- `tests/chat-phone-http-v1.mjs`: actual production bootstrap, authentication,
  permissions and unmodified controllers on native MySQL-compatible storage;
  system and named Chat history, private phone message hydration, durable
  content-free notifications, owner isolation, stale binding and expired CSRF.
- `tests/chat-startup-recovery-browser-v1.mjs`: production Chat, voice and phone
  scripts; server/network/session/timeouts and malformed history responses;
  draft retention, readiness, no model replay, stale retry fencing and backoff.
- `tests/chat-connection-diagnostics-browser-v1.mjs`: actual debugger, transport
  observer, `ddd` shortcut, Copy/Download, failed and missing Chat runtime,
  timeout/recovery, private-data exclusion and changed-account fencing.
- Existing cross-page phone, Chat continuity, send recovery and speech recovery
  suites cover their respective established paths.

The original live Chat-history failure is not yet diagnosed from the supplied
activity response (`conversation_id: 0`); that response is the separate poller.
The user's failed-request/Console report is still needed to distinguish a
history endpoint error, blocked asset, deployment mismatch or timeout. The
reproduced phone dependency failure and the Chat recovery defect are verified
separately; this change does not claim to repair an unobserved live backend error.
