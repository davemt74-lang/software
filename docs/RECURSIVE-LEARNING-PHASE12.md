# VP3 Cloud · Continuous personalization

In Agent Chat, open your private **Main Feed → Specialists → Improvements → What my agent has learned**. An older installation should run **Admin → Database Upgrade** first. This feature uses the existing personal settings, specialist learning and project tables. It adds no scheduled job.

## Review your choices

Choose answer length, terminology, supporting detail, how to ask questions, project priority and improvement report frequency. Open **Review evidence** to inspect counts and sources. Pick a setting, tap **Preview**, and check the effect before choosing **Approve preference**. Selecting another option invalidates the preview. You can also approve a choice with no observed history. An active choice lasts 90 days. Previewing and approving it again renews that period.

- **Dismiss** hides a suggestion based on the same evidence.
- **Undo** restores the prior choice if still valid. Otherwise the default returns.
- **Forget choice** removes its current and prior choices, decisions and existing evidence from this profile. The original Chat and project records stay in VP3.
- **Pause** stops applying these preferences. **Resume** retains unexpired approvals and starts fresh observations. Pausing or expiring a frequency preference returns reporting to the existing Improvements opt-in. Turn reports off in Improvements to stop them entirely.
- **Forget all preferences** resets this profile and pauses personalization. This leaves specialist settings, trials, project records and the separate report opt-in alone.

## What VP3 evaluates

Suggestions require at least two distinct observations and a strict majority. Eligible private specialist requests, verified feedback and corrections count at most once per question and setting. A later correction takes precedence. The default review considers recent eligible Chat evidence and saved ratings, current verified planner history, saved phone goals with matching evidence and dismissals of opt-in improvement suggestions. Disabled or paused specialists cannot supply new Chat evidence. Event counts distinguish approvals, changes, dismissals and automatic reversals. No transcript, task name or free-form instruction is copied into the preferences record. The profile is scoped to the owner, agent and current private binding.

- **Replies** use predefined presentation instructions through the existing Chat generation path. Explicit current requests, specialist styles, local activities, active trials, tool handling and approval rules take precedence. No new provider call or capability grant is introduced.
- **Plans** compare workflows for matching work with at least three starts per option. Speed uses mean completion time, cost uses recorded amounts, interruptions use recorded interventions, accuracy uses the proportion of clean steps and quality uses clean finishes per start. A faster or cheaper choice can require manual review if it conflicts with outcomes, cost or timing. The planner still requires approval. Phone comparisons keep a saved goal or a running test. Cost is excluded from phone comparisons because they have no cost metric.
- **Reports** can be limited to weekly or kept in the private dashboard. Neither choice turns on Main Feed summaries, changes urgent alerts or creates a chat.
- **Recovery** uses up to eight recent distinct feedback references per approved choice. Two consecutive negative results on separate rated specialist replies or unsuccessful planner projects restore the prior valid choice or the default. Only the choice actually used is eligible. A helpful rating breaks the streak. Replacing a rule starts a fresh observation period. A changed rating replaces its vote and withdrawal removes it while the rule remains active. Unrated general Chat does not create votes.

## Reproducible checks

Use isolated test databases. Run the first command on SQLite and again with the repository's test MariaDB configuration. The browser command uses the PHP fixture and Playwright, with WebKit selected via the existing environment variable.

```sh
php tests/phone-work-v1.php --learning --decisions --strategies --preferences --samples
node tests/phone-project-decisions-browser-v1.mjs --preferences
VP3_REPLY_WEBKIT=1 node tests/phone-project-decisions-browser-v1.mjs --preferences
```

The six groups contain ten acceptance checks each. These check the application logic, owner controls and presentation instructions. A score does not measure answer quality from a live provider or performance on a physical device.
