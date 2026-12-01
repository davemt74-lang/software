# Specialist Management (SM1)

## Approved product direction

The account owner chooses a specialist team from **Chat rail settings → Specialists**. Only effectively activated specialists appear in the desktop rail and mobile specialist drawer. An idle, waiting, reconnecting, or budget-paused specialist remains part of that team. User-disabled, administrator-disabled, and no-longer-entitled specialists leave the rail while their saved work remains available.

New accounts receive five enabled operating specialists: Tasks & Lists, Planning & Scheduling, Research, Brainstorming, and Curiosity. Profile and Media & Entertainment are also included and initially off. New selections default to bounded proactive work discovery within native schedules and permissions. Existing saved on-request/disabled choices and native opt-outs remain unchanged. Existing accounts are migrated from their current access and saved preferences, never reset to the new-user team.

OB1, Brain/Knowledge, Top of Mind, reminders, permissions, accounting, and shared workers remain infrastructure. They consume no optional specialist selection. App Suggestions shares the Coding selection. Other optional workflows are selected through the existing package and add-on entitlement system.

## Package and account policy

Each package can set `specialists.extra_slots` and eligible `specialist.<id>.access` product capabilities. Zero adds no package slots; active finite add-on grants can add capacity. An empty amount must not accidentally grant unlimited specialist access. Existing internal administrator authority is distinct from a customer package. Existing product access, roles, action approvals, model routes, and service usage limits remain independent ceilings.

The slot limit counts simultaneously selected extra specialist groups; monthly AI usage is separately metered. Changing a name, Soul, selection, or package does not reset usage or restore spent credits. Increasing slots does not activate specialists. Reductions retain a deterministic permitted subset, explain blocked surplus selections, and preserve preferences and history. Existing grants compose through the current entitlement system.

Global and per-account administrator deny controls override user selection. Enabling is an owner choice and does not connect accounts or authorize external actions. Reads and background polling must not create schema, initial preference files, new grants, or model work.

## Stable identity and private personalization

One stable specialist ID is used across packages, administration, runtime, history, rail, and reports. The user's optional display name changes presentation only. A nickname never changes a role, permission, slot group, or historical ownership.

Each owner has an independent, versioned Soul for each specialist. The existing Main Agent and Email Soul files, revisions, reset/restore behavior, and original content are retained. Gmail maps to the existing `email` Soul role. Additional default templates extend the same immutable Markdown version store. Souls express personality, priorities, working preferences, and reporting style. Structured application policy remains authoritative for capabilities, schedules, approvals, and spending. Public Profile turns must not receive private owner Soul contents.

The current specialist Soul is loaded when its work executes. Durable work records the exact revision used. Running work keeps a coherent snapshot; current access and revocation checks still apply. Editing an inactive specialist does not activate it. Re-enabling never replays expired jobs or old external actions automatically.

## Resting, work discovery and recent tasks

Idle is a legitimate resting state. The existing server worker owns a separate five-minute checkpoint for each admitted owner/Agent specialist. Unrelated Chat turns, activity heartbeats, navigation, status reads and opening Top of Mind do not reset it. Actual native specialist work and policy generation changes do. Existing pending work prevents a duplicate idle assignment; expired leases appear Interrupted rather than Working.

At a due check, current native work and management access are reviewed. The existing OB1 assessment receives the due specialists’ structured outlines, current source references, admitted tools and current assignments. It can assign at most one new task per due specialist within the normal total job, route, token and usage limits. No second executor, provider loop, sensor start, call or send is created by the timer. An empty assessment is a valid result, with another check due in five minutes. Worker outages or failed assessments remain visible as such. This is an earliest review interval, not a promise that every specialist will run a model or speak every five minutes.

All 23 specialists have a substantive packaged operating outline: purpose, onboarding approach, a three-step work discovery sequence, permitted evidence/tool boundaries, cross-specialist cooperation, bounded work and follow-through rules. The first rewrite extends the existing immutable Soul store. Saved user Souls are not overwritten. Explicit on-request choices remain on-request. One-time onboarding invitations use the existing native invitation lane, pacing and Chat rules; a new opted-in account can start after its worker-owned resting interval without first typing a command.

Each Top of Mind specialist has a Recent tasks accordion. It shows up to five newest canonical assignments for the exact private owner/Agent/Chat, including native Coding and Image queues and direct specialist analysis steps from the existing execution ledger. Retries of one direct analysis are grouped; ledger entries already linked to a workflow do not duplicate that task. A completed analysis step is labelled as a step, and a pending admission is not shown as completion or live work. Verified feed objectives may be shown; historical jobs without current source proof retain generic task-kind metadata. Actual replies and explicit task actions use canonical owner/user workflow events for the last-engagement timestamp. Worker events, automatic scheduler approvals, read receipts and unrelated Chat activity do not count. A task with no linked engagement says so and shows its creation age separately. UI clocks advance locally from observed server time. Reading history does not schedule work, invoke a model or write state.

Active states and phases require a live native job/action lease. Unobserved roster entries say Status not observed; enabling a specialist is not proof it is Idle or Working. Idle/Checked decorative tracks are removed. Only active measured/indeterminate work and an explicitly recorded completed 100% measurement retain a progress indicator.

## Activation and execution

Availability combines current platform/account controls and commercial eligibility. Activation adds the owner's saved selection and selection limit. Action readiness additionally requires current native permission, connection, target scope, approved compute route, and available usage.

Every actual specialist entry point must enforce the same management policy: direct requests, Initiative assignment/dispatch, scheduled scans, provider work, HomeServer delivery, retries, and delegation. Generic product operations and existing scheduled reminder delivery keep their native ownership and lifecycle. A shared primitive included in an allowed workflow does not activate a separately disabled specialist workflow.

Disable changes a generation used to fence queued work. New starts stop immediately; queued work and old retries cannot resume under a later activation. After installation, a queued job requires a persisted management assignment. Older unstamped jobs need a fresh request; completed results and history remain available. Already completed actions and incurred usage remain recorded. Long-running operations stop at the next supported safe boundary. The UI must state observed state and must not claim that an already accepted provider request was undone.

## Delivery sections

1. Shared catalog, account state, explicit rollout, and migration.
2. Package selection limits and administrator controls.
3. Names, Soul defaults, private editors, and immutable history.
4. Runtime admission, generation fences, and Soul use.
5. Chat settings and activated desktop/mobile rail.
6. Native integration verification, current-base CI, merge, and source-verified deployment package.

The acceptance rubric and evidence are in [ACCEPTANCE.md](ACCEPTANCE.md). A section receives 10/10 only after every applicable criterion has concrete evidence. Source inspection, controlled provider fixtures, hosted CI, and live installation checks are reported distinctly.

## Release qualification

SM1 is tracked on `codex/specialist-management-sm1`. The acceptance rubric, runtime entry coverage and dedicated workflow define release qualification. The PR, main workflow results and deployment archive manifest identify the exact verified source. Building and merging this change does not deploy a production installation or run its Database Upgrade.

Deferred work includes measured retail pricing, automated template-update proposals, natural-language nickname routing beyond the existing coordinator, additional specialist instances, and expanded preference-learning workflows. These do not weaken the first release's activation, ownership, budget, or existing Soul requirements.
