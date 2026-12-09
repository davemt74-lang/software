# How VP3 specialists contribute to Top of Mind

This review follows the catalog, coordination source adapters, routing rules and executor ownership on the PR branch. It describes software behavior. Whether any row ran for a particular account requires that account’s worker and delivery evidence.

**Thirteen of the 26 specialists have a source adapter for coordination discovery.** The other thirteen contribute through assignments, an owner request, or a domain-specific workflow. OB1 coordinates separately. Its worker checks eligible idle specialists on a five-minute review interval. A check can find no work, and one coordination admission per pass limits simultaneous posts. The default mode for Production, Advertising and Video is on request. Entitlements, specialist settings, provider grants and the bound private Chat still apply.

| Specialist | What it evaluates | What it does or reacts to | Where its work can go |
|---|---|---|---|
| Gmail | Authorized, analyzed thread findings and triage corrections | Watches, prepares, reports or asks according to the matched rule. New evidence can reopen a thread. | OB1 can use related tasks or calendar evidence in a question. Verified replies and follow-ups stay attached to the mail matter. |
| Tasks & Lists | Task status, list membership, due dates and reminders | Detects blocked, overdue or owner-dependent work. Groups a task under its verified list. | Provides existing work and deadlines to Planning and coordinated questions. |
| Planning & Scheduling | Calendar events, booking changes, timing and conflicts | Reviews the agenda and routes changes or follow-ups. | Supplies time context for Gmail and Tasks. A rescheduled event can supersede an older finding. |
| Media & Entertainment | Listening history, video activity and playable suggestions | Offers playback or a discovery when activity and pacing allow. | Can contribute a creative prompt to Images or a subject to Research. |
| Canvas Apps | Authorized saved app findings, priorities and owner decisions | Surfaces blocked, overdue or owner-dependent findings. | OB1 can bring an app finding to Chat. Coding owns the separate draft-building executor. |
| Curiosity | Unanswered questions in allowed context | Chooses a useful question and respects prior offers and timing. | Supplies questions to OB1 and the owner. A question alone does not authorize work by another specialist. |
| Connected Sites | Authorized site reports including POS tickets and sales totals | Asks about an exception or reports a completed period. | Supplies operating evidence to OB1. Stoneward media checks are attributed to Media. |
| Transcriptions | Open questions and follow-ups in saved authorized analyses | Reports a follow-up or asks about a question subject to history and pacing. | A transcript can supply evidence for a research assignment. |
| Marketing | Campaign readiness, creative progress, performance and product plans | Watches progress and surfaces measured gaps, outcomes or approval requests. | Consumes Commerce and Profile evidence. Approved creative and later results can inform the next review. |
| Profile | Visitor activity, missed calls, reviewed follow-ups and reporting periods | Routes owner decisions and respects the feature that already presented a visitor event. | Supplies visitor and promotion outcomes to OB1 and Marketing. |
| Operator | Authorized call follow-up records | Watches call findings. Callback and voicemail workflows manage their own reminders. | Supplies call follow-ups for review and the Daily Briefing. |
| Annotation | Saved page, email and note annotations | Watches or reports a reviewed annotation. | Supplies authorized source evidence for OB1. A saved annotation alone does not dispatch a research job. |
| GitHub | Recent permitted PR, check and repair observations | Watches cached evidence. A reviewed repair is a separate workflow. | Gives Coding or Agent Development a reference to the PR and observed head. |
| Production | Production decisions, stories, assignments and approved takes | On request, organizes work and identifies material ready for capture or review. | Team assignments surface in Tasks. Approved takes are inputs to Video. |
| Research | A topic, artist or knowledge question with available sources | Investigates a scoped assignment and preserves the result. | A verified result can inform OB1 or a subsequent assignment. |
| Brainstorm | A project question and available context | Explores alternatives when assigned. | Returns options for OB1 or Planning. OB1’s coordination status has its own row. |
| Coding | An approved code or interactive-app request | Builds or revises a private draft through the coding workflow. | Returns a draft to the Canvas or app proposal review. |
| App Suggestions | Repeated workflow needs and available apps | Prepares an opportunity or proposal through its own assignment lane. | A reviewed proposal can pass to Coding. It shares the Coding entitlement slot. |
| Video | Submitted media, story order and approved takes | On request, reviews footage and prepares a rough cut. | Returns work to the production story and owner review. |
| Agent Images | A creative request and authorized reference material | Prepares a concept or performs approved image generation. | Supplies creative output for review. A Media concept and a rendered image are different outcomes. |
| Missions | An objective and its saved evidence | Prepares or reviews sustained work and tracks its outcome. | Gives OB1 evidence and a next decision for the mission. |
| Advertising | Product matches, campaigns, budgets and permissions | On request, manages a campaign or eligible placement. Its native workflows record placement and balance events. | Campaign activity can feed briefings and Marketing review. |
| Commerce | Product, order and permitted business context | Reviews a product or prepares content when assigned. | Product planning evidence can feed Marketing and Profile follow-through. |
| Agent Eyes | Explicitly shared screen, camera or visit context | Reacts to a permitted observation or owner request. | Can provide approved references for Images and try-on. |
| Location | Approved check-ins, destinations and shared trips | Reacts to trip stages, arrivals or route-related requests. | Location can surface destination lists and companion updates via the trip workflow. |
| Agent Development | Agent workflow or repository maintenance evidence | Handles authorized administrative development work. | Can receive a GitHub repair handoff. It has no general coordination finding feed. |

**How to interpret a quiet row.** The registry describes what a specialist can do. A work-cycle timestamp proves a review ran. A per-finding decision proves what the scan selected for that revision. An exact destination proves a result is available to this Chat. The report keeps those observations separate. Historical scan totals cannot reconstruct individual decisions.

**Code references**

- [Specialist catalog and defaults](../includes/agent-specialist-catalog-v1.php)
- [Discovery adapters and source families](../includes/agent-coordination-source-registry-v1.php)
- [Specialist rules](../includes/agent-coordination-rules-v1.php)
- [Executor ownership and verified specialist handoffs](../includes/agent-initiative-specialist-registry-v1.php)
- [Idle review and worker checkpoints](../includes/agent-specialist-work-cycle-v1.php)
- [Finding report and delivery verification](../includes/agent-finding-report-v1.php)

## Event delivery with Chat closed

Run Database Upgrade to install the event and deferral tables. The existing cloud or all worker drains events. Production task assignments and Advertising low-balance events enter the queue during the source transaction. Account-wide events use the most recently enabled private Initiative destination. Operator records the original voicemail post in its own destination. Delivery rechecks access and current source state. Older eligible assignments and budget events share a catch-up post after a worker interruption.

Open the specialist engagement report from Top of Mind or Debug to review waiting decisions, handoffs, completed work, quiet specialists and event receipts. A delivery test exercises the real queue and Chat delivery path for that specialist. Gmail findings have an on-demand timeline for the DDD report. The rule preview reads current findings. Deferring a finding applies to its current revision, with an optional review deadline. Only eligible specialists with supporting evidence share a Chat question.
