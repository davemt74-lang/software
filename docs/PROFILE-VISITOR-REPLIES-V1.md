# Profile visitor replies: notifications, verified contacts and return

## Purpose

An owner can answer a submitted Profile question after the visitor has left.
This release lets the visitor explicitly request a notification, return to the
same conversation in another browser, see the original answer and images, and
continue chatting. The owner can distinguish a saved answer, a notification
attempt, a reply actually viewed in chat, and a later visitor response.

The visitor may optionally supply an email address. After verification, the
address is saved to the owner's existing human CRM with the originating Profile
conversation and the visitor's consent. Email notifications contain the exact
saved owner answer and a secure link back to the conversation. Image files remain
behind the conversation's authenticated media routes.

## Existing systems used

- Profile conversations, messages, durable owner replies and responder fencing.
- Existing VP3 `replies` notification preference and both canonical and Browser
  Companion notification carriers.
- Existing configured site email sender and PHP mail transport. No SMS channel
  or new phone number is provisioned by this release.
- Existing owner-scoped `crm_contacts`, `crm_contact_emails` and
  `crm_contact_events_v1`. Agent Radar's automated-agent contacts are separate.
- Existing Profile/cloud worker, specialist reports, Inbox, Main Chat cards,
  Contacts page, and database setup/upgrade path.
- Existing Knowledge folders, Allow controls and audience rules. A notification
  subscription never adds Knowledge access or approves an answer for learning.

## Visitor experience

1. The visitor starts or continues a normal Profile conversation.
2. **Notify me when there's a reply** opens the conversation's notification
   controls. Nothing is enabled automatically.
3. Signed-in visitors can choose their VP3 notifications, subject to the existing
   replies preference. Guests and members can choose email when site email and
   the CRM schema are ready.
4. The optional email form states that the owner will receive the verified
   address in Contacts and that email will contain the owner's answer.
5. Verification email contains a generic confirmation link, without conversation
   content. An explicit action on the return page confirms the address.
6. Future owner replies are queued against the exact committed message. The
   email includes that answer and a link to its conversation and message.
7. **Stop notifications** cancels unsent work and unused return tickets for that
   subscription. The saved CRM contact and already-authorized conversation
   history remain available.

The email field uses the existing CRM address limit of 190 characters. Changing
the notification destination requires a new verification when appropriate; it
does not promote another CRM email to primary or rewrite existing contact fields.

## CRM capture

Verification, contact capture, consent evidence and browser authorization commit
together. A CRM failure leaves verification pending and the same link can be
retried after the problem is repaired.

Contact matching is scoped to the Profile owner. A matching primary email reuses
that owner's contact. A unique alternate email in `crm_contact_emails` also reuses
its contact while preserving the selected primary address. Ambiguous alternate
matches receive a separate Profile contact rather than silently merging existing
people. No contact is selected by a public `contact_id` parameter.

Existing names, phone numbers, companies, stages, archive status and marketing
preferences are preserved. New contacts have source `profile_reply` and the
existing unknown marketing status. Email verification for a conversation does not
enroll the contact in marketing campaigns or grant account membership.

The contact activity records the exact conversation, original Profile visit,
verification time and consent version. A narrow association table connects this
evidence to the existing contact. The Contacts page shows the verified address,
the conversation's email-notification status and **Open CRM contact**. A changed
visitor principal on a reused visit row cannot inherit the old email label.
Optional association read failures leave the ordinary Contacts list usable.

## Conversation access

A conversation ID, CRM contact, email address or account ID does not itself grant
conversation access. The original hidden native binding remains unchanged.

Verification and reply-return links use a random one-use token in the URL fragment.
The server stores a token hash and encrypted pending delivery material. The generic
landing page has no conversation content, clears the fragment from subsequent
history, disables referrers/shared caching/framing, and posts only after the visitor
chooses **Open conversation**. GET, HEAD and link previews do not consume a token.
The POST requires the current Profile token and native browser namespace.

Successful redemption creates a grant for one exact conversation, original
Profile owner/Agent/visit, visitor principal and current browser credential.
Member links require the original signed-in member; guest links require a guest
context. A consumed link can recover a lost acknowledgement only in the browser
that already redeemed it. It cannot be replayed in another browser.

The grant is revalidated on public reads, messages, private image/attachment
reads and calling operations. Current account, Profile, Agent and other existing
authority checks continue to apply. Expired/revoked grants fail closed. The
original browser's valid binding is not replaced by a return.

Notification preference changes do not erase a previously redeemed browser's
authorization. Unused tickets are cancelled separately from durable browser
access. Historical evidence verifies the saved authorization at the event's
admission time while retaining each surface's existing current-owner and source
checks; it does not use a CRM association as proof.

Return selectors contain only conversation/message IDs. The widget adopts them
only after the ordinary server state read succeeds. A bounded history window
around the exact reply keeps older links useful after hundreds of later messages.

## Delivery and viewing evidence

| Evidence | Meaning |
| --- | --- |
| Reply saved | Exact owner message and canonical operation were committed. |
| Notification queued | A deduplicated notification is awaiting eligible delivery. |
| Notification sent | The VP3 carriers exist, or the configured mail transport accepted the email. This is not proof of email receipt or reading. |
| Failed | The transport reported failure. |
| Unconfirmed | Execution was interrupted during an external send; automatic replay would risk a duplicate. |
| Viewed in chat | The exact owner message was visibly displayed in the active visitor conversation and acknowledged. |
| Visitor replied | A later canonical visitor message continued that conversation. |

Polling, a hidden tab, an off-screen reply, opening a notification, or mail
acceptance never creates a viewed acknowledgement. The widget preserves scroll
position when the visitor is reading older messages. Late responses are fenced
against account, conversation and visibility changes.

Each owner reply has independent evidence. Missing historical evidence is shown
as unavailable, not synthesized as sent or viewed. Completed-period reports count
each event in its own period, retain fixed cutoffs, and keep current backlog
separate. Existing response-time and target-attainment definitions remain intact.
Viewing delay is measured from reply saved to first viewed. A resumed conversation
requires an actual later visitor message; email opens and notifications are not
conversation outcomes.

## Execution and recovery

New notification intent is recorded in the same transaction as its owner reply.
The existing Profile/cloud worker processes bounded queued work. No public
projection read sends email or installs schema.

The worker checks current source, exact message hash, subscription and channel
eligibility. Account delivery confirms both existing carriers. For mail, the
claim is committed before calling the transport. Definite failure and interrupted
delivery remain distinct. Interrupted sends are not retried automatically because
PHP mail has no provider idempotency guarantee. Later worker cycles cannot create
another email for the same committed reply.

Verification requests have database-backed hourly budgets per address, browser,
Profile owner and installation. A serialized budget check prevents concurrent
requests from bypassing the limit. Tokens and private addresses are not written
to ordinary reports or operational logs.

## Acceptance criteria

The engineering acceptance target is all ten criteria below, with the targeted
runtime/browser suites and retained release workflows passing for the PR head.
Installing the package and exercising a real configured email service are separate
live acceptance steps; deterministic tests use injected local mail callbacks.

1. Explicit per-conversation opt-in and existing account preferences.
2. Verified optional email, exact answer content and no pre-verification history.
3. Owner-scoped CRM capture, unique alias reuse and preserved existing choices.
4. Transactional deduplication, bounded worker delivery and honest uncertainty.
5. Exact, one-use return authorization with replay and revocation protection.
6. Same conversation, older answer, images and native call continuity.
7. Per-message visible acknowledgement with stale/hidden/off-screen exclusions.
8. Canonical later visitor replies produce continuation evidence.
9. Consistent owner status, completed-period reports and current backlog.
10. Mobile layout, failure recovery, source validation and retained behavior.

Focused tests are `profile-visitor-replies-v1.php`,
`profile-visitor-replies-crm-v1.php`, `profile-visitor-replies-api-v1.mjs`,
`profile-visitor-replies-calls-v1.php`, `profile-visitor-replies-attention-v1.php`,
`profile-visitor-replies-promotions-v1.php`, `profile-visitor-replies-history-v1.php`,
`profile-visitor-replies-image-history-v1.php`, `profile-reply-analytics-v1.php`,
`profile-reply-reporting-integration-v1.php`,
`profile-visitor-replies-browser-v1.mjs`, `profile-reply-return-browser-v1.mjs`
and `profile-reply-reporting-browser-v1.mjs`. Database integrations run on SQLite
and native MySQL in CI; local native verification also uses MariaDB.

See [deployment and live acceptance](PROFILE-VISITOR-REPLIES-DEPLOY.txt).

## Integration with Specialist Management

Private owner reply preparation uses the canonical Profile specialist identity.
Its effective owner/administrator permissions are separate from the public
Profile's native response mode and Knowledge Access rules. Manual owner replies
continue to use their existing conversation authority.

The workspace reports unavailable private drafting with a specific reason and a
shortcut to the existing Profile specialist settings. These are scoped successful
reads, not account-access errors. They do not hide the conversation or its manual
reply controls. Opening the settings or receiving a settings update performs no
automatic activation, model work or reply submission.

Each preparation captures its original specialist assignment in the existing
private draft record. A resumed request validates that assignment; disabling and
re-enabling the specialist cannot grant an old request fresh authority. A new
explicit preparation supersedes the old record with its own request identity.
Queued legacy requests without a verifiable assignment require a fresh request
once Specialist Management is installed. Ordinary reads do not install schema.

Cloud and HomeServer use the same sealed owner-specific specialist context, the
existing native source/route checks, and one physical-attempt boundary. Permission
changes are checked before dispatch and before accepting a result. The private
draft record retains the exact specialist/Soul receipt; client projections omit
internal assignment and receipt metadata. The Cloud usage ledger retains its
normal attribution. Private Soul text is not added to public visitor context.

### Private draft acceptance gates

These gates qualify the integration in addition to the visitor-reply criteria
above. A final release score requires results for the integrated published head
and its merged source; the checklist alone is not a test result.

1. Read-only draft availability reflects current private specialist access.
2. Valid manual owner replies and public Profile native permissions remain usable.
3. Disabled private drafting reaches neither Cloud nor HomeServer model transport.
4. Allowed routes receive only the correct owner's sealed private preferences.
5. Saved assignments survive retries without being refreshed after an off/on cycle.
6. Dispatch and result acceptance recheck specialist and native source authority.
7. Policy failures retain specific reasons and never become false provider failures.
8. Existing settings open without automatic activation, preparation or sending.
9. Explicit fresh preparation, edited manual replies and narrow layouts work in
   the actual workspace; stale account/context responses cannot replace them.
10. Existing visitor/CRM, native database, upgrade, release and package checks pass
    on the combined source, with an exact-source full Cloud archive after merge.

Focused integration coverage is in `profile-owner-drafts-specialist-v1.php`,
`profile-owner-drafts-specialist-provider-v1.php`, and
`profile-owner-draft-specialist-browser-v1.mjs`, with the actual
`profile-owner-draft-specialist-http-v1.mjs` endpoint journey and existing workspace
HTTP, browser, provider and recovery suites. These run in the existing authority
workflow; the native database gate exercises the saved-assignment checks under
real transaction isolation. No new workflow or runtime schema is introduced.
