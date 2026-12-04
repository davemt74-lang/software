# Owner-controlled production email

The production owner's connected Gmail inbox supplies received email. The owner
can search and preview individual messages, assign an already-open email, or
explicitly enable a saved From-address rule. Production membership never grants
access to the owner's inbox, connection chooser, search, sender rules or private
results. Team access is limited to individual messages explicitly shared.

## Acceptance sections

Scores qualify as 10/10 only when native SQLite, real SQL, actual Chrome/native
HTTP, retained integrations and all applicable final-head hosted checks pass.

| Section | Software-verifiable completion criteria |
| --- | --- |
| Owner authority | Only the current production owner selects incoming email and changes or executes sender rules. Producer, Editor, Contributor and Viewer are denied before provider access. Real session, page binding, CSRF, active account and production are required. |
| Incoming email picker | Connected-owner inbox, explicit bounded metadata search, exact opaque pagination, subject/sender/date/snippet, individual full-text Preview and an explicit Add. No message-ID field, message body reads during search, send, reply, attachment download or remote-image request. Sent, draft, spam and trash are checked against native labels after search. |
| Add to production | The shipped Gmail formatted/plain reader offers one action for its current exact reader proof. Only owned active productions and their canonical stories are offered. The source proof pins owner, inbox authorization/client, message/thread and the displayed text. Destination selection never scans email and leaves Chat drafts intact. |
| Sharing and organization | Sharing defaults off and is an explicit per-email choice. Team reads expose only the selected shared message, using the live source grant. Native story grouping is atomic, preserves original contributors and creates a story reference only when needed. Original mailbox records are never changed. |
| Recovery and concurrency | Stable per-production message identity, actor-bound nonce receipts, lost-response retry, concurrent writers, tombstones, expired/mismatched selections and revalidation after provider I/O. Existing assignments retain sharing/story on duplicate Add. Owner, account, grant, source text, production revision or archive changes cannot publish stale work. |
| Lifecycle and release | Earlier contributor rules cannot run; their original contributors retain private history and Stop. Earlier recipient rules require owner review as From rules. Controls dispose on Chat/account changes, errors contain fixed safe reasons, desktop/phone layouts fit without nested result scrollers, native Phone/Gmail/Desk regressions pass and the complete merged-source package is verified. |

## User flows

- Production Desk > Add item > Add incoming email: choose the connected inbox,
  Search emails, Preview one message, optionally choose a story, explicitly
  choose sharing and Add email to production. Opening the picker or choosing a
  destination performs no Gmail search. Search reads at most ten metadata
  candidates. More emails uses a query-, production- and inbox-bound cursor.
- Gmail message > Add to production: choose an owned production and optional
  story, explicitly choose sharing and Add. The existing exact private reader
  supplies the email; no provider message identifier is typed or trusted from a
  form. The original message is checked again before assignment.
- Production Desk > Add item > Create email filter: only the production owner
  manages these sender rules, using exact From addresses in their connected
  inbox. Manual checks and automatic checks remain separate from sharing.
  Automatic checks default off and use the existing Cloud agent worker.

## Data and authority

The native Gmail connection, access-token refresh, exact message endpoint,
message decoder and exact-reader source proof are reused. No Gmail account,
mailbox, player or inbox-review subsystem is duplicated. Picker selection and
continuation tokens use installation encryption, expire after fifteen minutes
and bind the owner, production revision and current inbox grant/client/account.
Preview pins the displayed text. The incoming-label check is repeated on the
full message before it can become a contribution.

Provider message work happens outside the desk transaction. The production row
serializes final assignments; MySQL uses transaction-local READ COMMITTED and
native grant row locks. Finalization rechecks the live session/owner, active
production and revision, inbox authorization/client, story and message snapshot.
Read-only search and Preview do not create a contribution or a model job.

Manual cards retain encrypted metadata and a live reference, not another stored
email body. Team reads use the existing read-only email route. Only the original
contributor can remove/restore the contribution, and removal never deletes mail.
A newly linked canonical story card stays private: sharing an email never
publishes another native source's title, brief or progress. Existing story-card
sharing is preserved. The owner can explicitly share its card from the desk.
An already-present email returns its existing visibility and story unchanged;
the owner can edit that contribution separately. Retried receipts report current
visibility and story without overwriting later edits. Removed references require
explicit Restore; Add and sender watches never recreate them. A sender rule also
preserves an earlier private individual assignment instead of exposing it.

Earlier contributor-owned filters retain private history and Stop but cannot
run or be edited into new routing authority. Their source grants are never
transferred to the production owner. Earlier owner filters matching recipients
are effectively stopped and must be reviewed and saved as From-address rules.
No new tables, cron, background scan or provider consent is introduced.

## Evidence and limits

`tests/production-email-v1.php` uses real SQLite and `--mysql` uses real SQL plus
concurrent independent processes. `tests/production-email-browser-v1.mjs` uses
the shipped JS/PHP, actual Chrome, signed-in cookies, native endpoints and SQL;
only Gmail HTTP is a deterministic fixture. Native reader proofs are minted by
the existing exact-reader code, and lost responses are dropped only after the
real server committed the assignment. Retained Desk, capture, Gmail, formatted
reader and release tests remain required. Screenshots cover desktop and phone.

No actual mailbox was scanned, email sent or live installation deployed during
software qualification. Real-provider and uploaded-host acceptance remain for
David's test after deployment.
