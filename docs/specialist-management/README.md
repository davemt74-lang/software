# Specialist Management (SM1)

## Approved product direction

The account owner chooses a specialist team from **Chat rail settings → Specialists**. Only effectively activated specialists appear in the desktop rail and mobile specialist drawer. An idle, waiting, reconnecting, or budget-paused specialist remains part of that team. User-disabled, administrator-disabled, and no-longer-entitled specialists leave the rail while their saved work remains available.

New accounts receive five enabled operating specialists: Tasks & Lists, Planning & Scheduling, Research, Brainstorming, and Curiosity. Profile and Media & Entertainment are also included and initially off. Research and Brainstorming start on request; management permits restrained proactive Tasks, Planning, and Curiosity activity only within existing native schedules and permissions. Existing accounts are migrated from their current access and saved preferences, never reset to the new-user team.

OB1, Brain/Knowledge, Top of Mind, reminders, permissions, accounting, and shared workers remain infrastructure. They consume no optional specialist selection. App Suggestions shares the Coding selection. Other optional workflows are selected through the existing package and add-on entitlement system.

## Package and account policy

Each package can set `specialists.extra_slots` and eligible `specialist.<id>.access` product capabilities. Zero adds no package slots; active finite add-on grants can add capacity. An empty amount must not accidentally grant unlimited specialist access. Existing internal administrator authority is distinct from a customer package. Existing product access, roles, action approvals, model routes, and service usage limits remain independent ceilings.

The slot limit counts simultaneously selected extra specialist groups; monthly AI usage is separately metered. Changing a name, Soul, selection, or package does not reset usage or restore spent credits. Increasing slots does not activate specialists. Reductions retain a deterministic permitted subset, explain blocked surplus selections, and preserve preferences and history. Existing grants compose through the current entitlement system.

Global and per-account administrator deny controls override user selection. Enabling is an owner choice and does not connect accounts or authorize external actions. Reads and background polling must not create schema, initial preference files, new grants, or model work.

## Stable identity and private personalization

One stable specialist ID is used across packages, administration, runtime, history, rail, and reports. The user's optional display name changes presentation only. A nickname never changes a role, permission, slot group, or historical ownership.

Each owner has an independent, versioned Soul for each specialist. The existing Main Agent and Email Soul files, revisions, reset/restore behavior, and original content are retained. Gmail maps to the existing `email` Soul role. Additional default templates extend the same immutable Markdown version store. Souls express personality, priorities, working preferences, and reporting style. Structured application policy remains authoritative for capabilities, schedules, approvals, and spending. Public Profile turns must not receive private owner Soul contents.

The current specialist Soul is loaded when its work executes. Durable work records the exact revision used. Running work keeps a coherent snapshot; current access and revocation checks still apply. Editing an inactive specialist does not activate it. Re-enabling never replays expired jobs or old external actions automatically.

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
