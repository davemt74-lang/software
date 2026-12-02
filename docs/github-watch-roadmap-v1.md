# GitHub watches and owner escalation

## Approved sequence

The owner authorized implementation, GitHub publication, checks and guarded merges of each section, followed by the next section and one complete Cloud deployment package. This extends VP3's own read-only GitHub integration. It does not add repository write permission or live phone acceptance calls to development qualification.

1. **Persistent watches and health.** Explicit owner watches, fresh current-head observations, signed webhook wake hints, a bounded server worker, recovery after interruption, private milestones, pause/resume/stop, and truthful monitoring health.
2. **Priority and owner calls.** Explainable priority, explicit GitHub owner escalation settings, requested completion calls, one durable incident/call request, current-source and route revalidation, existing Operator transport/outcomes, and no blind retry after an uncertain carrier submission.
3. **Chat watches and release completion.** `/github` repository/PR search and multi-select, persistent conversation watch cards, watch controls, and exact-source evidence for a complete deployment artifact containing the required PRs.

Each section receives an independent review, relevant service/database/controller/browser qualification, a separate PR and a guarded merge after its current-head checks pass. The final package is built from the actual combined merged commit.

## Implementation status

| Section | Status | Evidence and next gate |
| --- | --- | --- |
| Persistent watches and health | Merged in PR #1031 at `a40d4aa542a555973515e778247b4f8d7484dc91` | Current-head checks passed before merge; installed cron/App health remains host-specific |
| Priority and owner calls | Merged in PR #1032 at `479a2f790dc3763b4974061842ccd5721d41d704` | All 22 current-head workflows passed before merge; owner-call enrollment remains explicit after deployment |
| Chat watches and release completion | Implemented in this change | Reviewed `/github` sources, ordered original-conversation watch cards, durable save recovery and shared-watch controls; hosted checks for the published commit gate merge and the final full ZIP must prove the combined merged source |

Section 2 architecture and qualification are documented in [github-owner-calls-v1.md](github-owner-calls-v1.md), with host instructions in [GITHUB-OWNER-CALLS-DEPLOY.txt](GITHUB-OWNER-CALLS-DEPLOY.txt). Development qualification uses isolated providers and does not include live owner calls.

Section 3 installation and usage are documented in [GITHUB-CHAT-DEPLOY.txt](GITHUB-CHAT-DEPLOY.txt). Native qualification covers reviewed-source admission, interrupted request recovery, cancellation, capacity races, current authorization, frozen analysis evidence and bounded updates to existing cards. The browser qualification covers overlapping cards with different member sets, delayed history responses, private-data withdrawal and phone layouts. The existing GitHub worker delivers card updates; no separate card worker is needed. PR #1033's watch recovery fixture correction is retained.

## Scoring criteria

A section is complete when every applicable criterion has evidence. A numeric score is a checklist result, not a claim of untested production reliability.

| Criterion | Required evidence |
| --- | --- |
| Closed-browser operation | Worker changes watched state without an active page/session |
| Durable recovery | Restart/expired lease resumes; stale lease cannot publish |
| Duplicate prevention | Repeated deliveries and overlapping workers preserve one meaningful event/attempt |
| Current evidence | New head/base invalidates older success; unavailable reads remain unverified |
| Owner authority | Account, repository grant, pause/stop and policy changes fence late work |
| Understandable outcomes | State, priority reason, last check, next action and delivery outcome are explicit |
| Operational health | Missing/stopped/delayed worker cannot appear healthy |
| Release proof | Required PR inclusion, exact commit and available complete artifact are verified |
| Usable interface | Desktop/phone/keyboard controls preserve the existing Chat and workspace layout |
| Release quality | Relevant regressions and hosted checks pass before guarded merge and full ZIP |

## Boundaries

- GitHub webhook payloads are wake hints. API evidence establishes the current PR state.
- “Checks passed” describes discovered check evidence; it does not certify all branch rules or authorize a merge.
- Quiet first observation is distinct from an explicitly requested completion milestone.
- Owner GitHub alerts use their own escalation settings. Phone Tracking recipient preferences are not implicitly applied to unrelated outgoing calls.
- A saved owner number alone does not authorize execution. The GitHub adapter must establish the selected owner, route, Agent/conversation and current policy.
- Failed/delayed notifications remain visible. An uncertain carrier response is retained for reconciliation and is never blindly redialed automatically.
- Shared hosting needs a real scheduled CLI worker. The browser does not provide the execution clock.

## Deployment evidence

Feature-specific deploy notes record migrations, worker commands, App setup and installed acceptance. Test providers are isolated fixtures. Live GitHub App registration, installed cron health and an explicitly authorized owner call remain separate installed acceptance facts.
