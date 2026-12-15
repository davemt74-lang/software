# VP3 Cloud · Recursive learning, Phase 11

Open the private Main Feed in Agent Chat, then **Specialists → Improvements → Project planner**. Tasks & Lists must be enabled. The planner uses the existing personal settings and task tables. Run **Admin → Database Upgrade** on an older installation.

## Owner workflow

1. Enter a goal and local deadline, optionally a USD tracking limit and up to three separate milestones. Check the inferred project type. A reusable dependency graph covers launches, repairs, events, research, creative production and general projects.
2. Preview the workflow, prerequisite numbers, effort allowances, recommendations and alternatives. Changing a specialist requires another preview. The server recomputes the plan before approval, inside the existing private discovery transaction.
3. Approve to create a private list with real tasks. Open a ready step and optionally prepare a named Chat draft. A draft never sends itself. There is no background specialist execution, account change, messaging permission or purchase authorization.
4. Accept each result separately. Record actual costs, whether you used the proposed specialist’s advice, and whether the result needed revision. These are owner observations. Completion requires a matching native task. A completed task still awaits owner review.
5. Flag a delay or missing information. Review proposed changes before applying. One undo restores the previous assignments and dates until the next step change, subject to current permissions. A replacement never reopens the cancelled task. Resolve blockers explicitly. Restore missing or changed evidence in Tasks & Lists or end the project early.
6. Pause, resume or end a project. Forgetting history retains current tasks and projects. The planner holds up to three open projects and the latest 18 closed or stopped outcomes per private agent binding.

## Decisions and limits

The schedule uses elapsed hours, one lane per specialist within a plan and a backwards pass from the deadline. Availability uses current specialist permissions, learning pauses, trials and unfinished workload. It does not check external calendars. Forecasts update at review and eligible report time. They are planning estimates. Monetary inputs record amounts only.

The planner groups work by project type, familiarity and a digest of ordered custom milestones. The initial workflow and original deadline remain the baseline. Clean finishes meet the target and budget and have no late or revised steps. Time and cost averages cover finishes. Rates and intervention averages include stopped starts. Active plans retain separate status. Two setbacks on a step add 50% to its allowance, rounded up. Specialist ranking uses only contributions the owner confirms, with smoothing and workload penalties.

With at least three comparable starts per workflow, the planner prefers a higher clean finish rate without a worse completion rate or higher average time, cost or interventions. These are observational comparisons. A workflow with two consecutive setbacks loses automatic reuse. Both struggling, or missing completion evidence, require a manual choice. Explicit owner choices still require review. Removing a completed task suppresses the related result. Stopped starts stay in the denominator.

**Main Feed reports** use the existing owner opt-in, proactive settings and shared one-per-day allowance. Only fixed categories, progress counts, risks and next steps can be reported. Goals, task labels, messages, actual dollar amounts and drafts remain out of reports. No additional conversation is created.

## Verification

Run the following from the repository root. The PHP fixture also supports the existing isolated MariaDB test environment. The browser fixture exercises the planner with the real PHP state machine and a local test shell at 320, 390 and 1100 pixels.

```sh
php tests/phone-work-v1.php --learning --decisions --strategies --plans --samples
node tests/phone-project-decisions-browser-v1.mjs --plans
VP3_REPLY_WEBKIT=1 node tests/phone-project-decisions-browser-v1.mjs --plans
```

Each of the six groups has ten individually reported acceptance checks. The MariaDB fixture additionally verifies a real worker post, privacy marker and duplicate suppression. Browser emulation and isolated databases cannot establish physical device or production reliability.
