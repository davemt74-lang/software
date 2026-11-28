# Profile voice continuity and owner follow-through

## Scope

This phase extends the shipped Profile browser calling, owner request, Knowledge
Access, native owner card and reporting systems. It covers voice continuity in
the visitor's existing Profile conversation, optional owner response targets,
exact-question reminders, and evidence-based reporting. It does not create a
second knowledge store or grant visitor access to private Phone recordings.

The same pending release also includes
[Profile image-use notices in owner Chat](PROFILE-IMAGE-OWNER-NOTICES-V1.md),
with exact reference/result previews and the existing visitor reply controls.

## Acceptance score

Engineering acceptance is scored against ten independent requirements. A point
is earned only after implementation, focused verification and review. The
maximum means this release meets this defined scope; it is not a claim that an
uninstalled site or an untested real carrier account has been verified.

| Point | Acceptance requirement | Required evidence |
| --- | --- | --- |
| 1 | Text and browser voice share the exact Profile visitor conversation and Profile identity. | Signed callback and canonical conversation tests. |
| 2 | Knowledge and history retain current visitor permissions before dispatch and publication. | Revocation, foreign visitor, changed Agent and source dependency tests. |
| 3 | User responses and unsupported automatic answers create exact durable owner requests. | Real SQL receipts, retries, failed persistence and owner takeover tests. |
| 4 | Voice is bounded, metered and idempotent. | Production broker transport fixture, duplicate callback and lease tests. |
| 5 | Call reports distinguish verified connected, owner answer, Agent route and terminal outcomes. | Immutable event tests, separate metrics and missing-evidence coverage. |
| 6 | Owners can review authorized voice context through the existing conversation and Phone reporting paths. | Owner-only projection and cross-owner denial tests. |
| 7 | Optional response targets and reminders use the existing exact owner requests and cards. | Settings, input, revision, reminder delivery and lifecycle tests. |
| 8 | Overdue questions remain discoverable and settled work stops reminding. | Old conversation, duplicate wake, reply, resolve, delegate and reopen tests. |
| 9 | Reports preserve completed evidence and existing Images-first/21+10 metrics. | Fixed-period, current-backlog, SQL and browser regression tests. |
| 10 | Installation, upgrade and release integration preserve adjacent Profile/Phone/Chat behavior. | Upgrade checks, SQLite/MariaDB, HTTP, browser and exact-head CI. |

## Decisions

### Voice

Only a carrier call already bound by the server to an exact Profile browser
visitor may enter the Profile voice adapter. Ordinary telephone callers retain
the separate Phone Agent route. A caller's phone number is not owner identity.

Voice uses the existing Profile structured answer contract. Only server
persistence may produce a submitted/waiting receipt. Each signed call/step is a
durable operation, so transport retries cannot cause a second model request,
second charge or second owner question. Current source, response mode and owner
takeover checks remain authoritative before a response becomes visible/spoken.

The bounded Cloud adapter has a ten-second inference budget, a maximum of 320
output tokens and one provider/model attempt. It uses the existing foreground
conversation service meter under the Profile Agent. Its durable job key includes
the call, public conversation and carrier step; the ledger's private Chat
conversation field is left empty instead of confusing the two ID namespaces.

Voice retrieval uses the existing local Profile and Knowledge permission rules.
It does not wait for a remote HomeServer exchange. The canonical observe-only
compute plan must currently permit Cloud execution. HomeServer-only, or an
Automatic route that needs a paired HomeServer scope check, safely requires
owner input. Explicit Cloud selection retains its established routing meaning.
Text continues to use its existing permitted retrieval and routing paths.

Twilio documents a fifteen-second hard upper timeout on call-processing HTTP
requests. Its call and child-call status receipts describe separate legs. These
boundaries explain the shorter inference budget and separate connected versus
owner-answered report measures:

- [Webhook connection overrides](https://www.twilio.com/docs/usage/webhooks/webhooks-connection-overrides)
- [TwiML Client callback events](https://www.twilio.com/docs/voice/twiml/client)

### Response targets and reminders

Targets are optional and default to off. A submission cycle records its target
and deadline when it is created. Changing the default affects future cycles;
changing a reminder does not rewrite that target. A reminder is an owner action
on an exact request with its own revision and current authority checks.

Reminder delivery belongs to the existing native Profile owner presentation.
It must not create a second generic coordination reminder. Reply, resolution
and delegation settle/pause the existing cycle. A later owner resubmission is a
new cycle with fresh evidence. The owner UI names the browser timezone and
stores an unambiguous UTC instant.

### Reports

The existing 21 base period metrics and 10 response metrics remain unchanged.
Separate versioned blocks describe browser voice and response targets. Current
overdue/reminder state is separate from completed-period response attainment.
Legacy calls with no immutable event evidence remain uncovered rather than
being reconstructed into invented historical outcomes. Private Phone report
links are owner-only and subject to their existing authorization.

## Verification status

The implementation has passed focused SQL, actual HTTP endpoint, production
inference-broker and Chromium checks. SQLite and native MariaDB cover the new
voice, artifact authorization, response target/reminder and reporting contracts.
The production broker uses a simulated transport; browser acceptance exercises
the actual owner API and SQL-backed reporting at desktop and 390-pixel widths.

Verification also covers the retained Profile response/Knowledge/handoff,
attention, Phone transport, specialist report and upgrade contracts. Database
Upgrade has 95 passing cases, including missing and partial new schema,
preservation of existing settings, defaults off and no invented historical
call events. Independent reviews covered voice authority, provider dispatch,
owner follow-through and release integration. Discovered replay, asynchronous
UI and mixed-briefing regressions were corrected with focused cases; existing
owner-answer, timing and recurring-question findings remain in bounded reports.

The pull request records the exact tested commit and final CI results. The tenth
acceptance point requires those exact-head checks, including the native MySQL
workflow; a local passing subset alone does not earn that point. Production
packaging asserts every new runtime helper and owner UI asset, and includes the
[deployment and installed-site acceptance notes](PROFILE-VOICE-FOLLOWTHROUGH-DEPLOY.txt).

No real provider request or telephone call is part of deterministic verification.
The installed-site microphone, carrier, approved destination and optional private
recording/report checks remain a separate deployment acceptance step.
