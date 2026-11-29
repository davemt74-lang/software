# Profile reply follow-through v1

## Scope

This phase connects an exact saved owner reply to private review controls and
the existing main Agent Chat coordination route. It builds on the visitor reply,
secure return, CRM, delivery evidence and Specialist Management release in
`1176913e7d42d9c53e709e426fbf15a57ad49009` (PR #992).
The release also integrates current main
`e02908361047d883903c9074b978a414d9e72d5d`, including the merged Canvas image
gallery and reviewed-version reuse work from PR #993, consented automatic
browser page reading from PR #994, and private specialist package pricing
preview from PR #995. Shared upgrade, CI, provider routing and package
definitions retain these existing releases. The final pricing integration
also passed its 18-case private Chat-context check and the native reply,
scheduler, actual HTTP and browser follow-through suites.

The interface reproduction found that saved reply failures were visible in the
conversation and reports, but had no per-reply review disposition or chosen
review time. The baseline completion score for this feature slice was **4/10**:
canonical evidence, truthful status reporting, private history/navigation and
the governed scheduler already existed. The remaining acceptance gates below
cover the new behavior; this is a release score for this scope, not a claim that
the entire product is perfect.

Knowledge note amendment is outside this phase. The existing Knowledge Access
and public/private specialist Soul boundaries remain authoritative.

## Owner behavior

A current failed notification, an unconfirmed notification outcome, or a due
owner-selected review may appear through ordinary main Chat coordination. The
finding opens the exact owner answer. Its private workspace retains the saved
answer, delivery/view evidence, existing manual/private draft controls, and a
verified same-owner contact link when the current association can be read.

The owner may mark the reply reviewed, schedule a later review, or reopen it.
An owner reminder can exist without visitor email consent and sends nothing.
Automatic failure/unknown-outcome findings require current matching recipient
consent. An absent viewed acknowledgement alone never creates a finding.

Newer visitor/owner messages, resolution or lost access supersede the old review.
Viewed acknowledgement removes automatic notification attention but retains an
explicit owner reminder. Unconfirmed sending stays unconfirmed and is never
automatically replayed.

## Canonical contracts

`profile:reply:<message-id>` names the exact source. The source adapter uses the
backend's current owner-bound reply evidence, disposition and source revision.
It rereads the source before projection. Its semantic revision excludes polling
time and changes once when an explicit review crosses its due boundary.

The new source uses the `reply_followthrough` rule (default Ask, with Watch and
Report alternatives) and the existing `coordination.review` route. It does not
claim a native presentation receipt. Existing scheduler bindings, specialist
policy, worker leases, duplicate proof, delivery revalidation and history
validation still apply.

The review contract is `vp3.profile-reply-followthrough.v1`. The two additive
tables retain state keyed by owner/reply and action receipts keyed by
owner/request. Reads never install schema. Actions require fresh owner, Chat,
conversation and source authority, optimistic revisions and an exact request
ID. Reusing the same ID recovers the prior result; changing its payload fails.
Final source/session checks occur before commit. Native review transactions use
read-committed isolation on each attempt, including a deadlock retry, so an
earlier snapshot cannot hide a concurrent permission revocation.

The direct portal fallback is
`/profile-agent.php?tab=inbox&conversation=<id>&reply_message_id=<id>` under the
configured installation base. Both report and workspace validators restrict
this destination. The owner API verifies the selected message belongs to that
owned conversation and is an owner reply, then loads a bounded page ending at
that answer. It never substitutes the latest page for a missing selected reply.

## Acceptance gates

Each gate is worth one point. An authority, duplicate-send or factual-status
failure blocks release regardless of the other scores.

| Gate | Required evidence |
| --- | --- |
| 1. Canonical exact evidence | Owner, conversation, reply and immutable message proof agree; foreign or changed sources fail closed. |
| 2. Honest statuses | Failed and unconfirmed remain distinct; sent is not inbox delivery; no-view alone is quiet. |
| 3. Main Chat integration | Real source, ordinary scheduler, leased worker, durable receipt and private Chat delivery. |
| 4. Exact navigation and contact | Current source opens the exact answer, including older bounded history; contact link is independently owner-verified. |
| 5. Existing reply permissions | Manual review/reply survives private specialist disablement; private drafts retain Cloud/HomeServer specialist controls. |
| 6. Durable review lifecycle | Reviewed suppresses, later stays quiet until due, reopen is explicit; opt-out/view does not erase an owner reminder. |
| 7. Current source and access | New visitor/owner work, resolution, source edits, account/session/permission changes invalidate stale actions and queued delivery. |
| 8. Stable delivery and recovery | Repeated scans do not double-post; exact lost-action/delivery receipts recover without another mutation; clock-only reads do not churn revisions. |
| 9. Real interface | Actual HTTP/browser flows, preserved unsent text, desktop and 320/390px layouts, stale response and unavailable source behavior. |
| 10. Release proof | SQLite and MariaDB checks, actual upgrade path, exact-head GitHub checks, guarded merge and complete deployment package. |

## Verification entry points

- `tests/profile-reply-followthrough-v1.php`: current source, disposition,
  idempotence, authority races and no-outbound-write boundaries on SQLite/MySQL.
- `tests/profile-reply-followthrough-pipeline-v1.php`: canonical fixtures through
  ordinary coordination, worker receipts, Chat and current history.
- `tests/profile-reply-followthrough-http.mjs`: actual owner endpoint and exact
  portal fallback, with existing CSRF/session boundaries.
- `tests/profile-reply-followthrough-browser-v1.mjs`: actual interface actions,
  recovery, navigation and narrow layouts; screenshots and source hashes under
  `artifacts/profile-reply-followthrough/`.
- `tests/profile-specialist-report-v1.php` and
  `tests/agent-profile-specialist-report-v1.mjs`: server/client exact source gates.
- `tests/upgrade-database-connection.php`: real upgrade readiness, missing/partial
  storage and installation without invented review or visitor authority.

Existing specialist sources/pipeline, owner draft settings, visitor reply/CRM,
image history, analytics and private/public runtime suites remain release gates.
Authority CI runs the new backend and pipeline suites on both database engines.
The actual HTTP and Chromium browser fixtures use isolated SQLite storage;
they verify endpoint and interface behavior rather than an additional database
engine. Generated browser evidence is excluded from the production package.

## Deployment and live acceptance

The reviewed local build passes 60 backend assertions on SQLite and 63 on
MariaDB (the latter includes actual second-connection permission revocation and
retry-isolation cases), 40 scheduler/pipeline assertions on each engine, 29
actual HTTP checks and 43 Chromium interface checks. Retained verification
includes the 143-case integrated upgrade path, Profile sources (114), existing pipeline
(94), server/client report validators (82/100), workspace API/model (41/73),
workspace HTTP (81), portal (101), reply-reporting browser (21), private draft
settings/provider routes (25/30), CRM (28) and image-history (25). Passing the
same cases on another engine is compatibility proof, not additional independent
coverage. The nine local acceptance gates pass; the final release gate is the
exact-head GitHub checks, guarded merge and verified production archive.

The production manifest identifies this feature as
`exact-private-review-reminders-v1`. The full package includes its schema,
service, workspace integration and deployment note. Follow
[the deployment and live acceptance note](PROFILE-REPLY-FOLLOWTHROUGH-DEPLOY.txt).

The user performs live vp3.me email, native calling and image/render acceptance.
Fixture and CI results do not establish production installation, mailbox
delivery, provider outcomes or live worker timing.
