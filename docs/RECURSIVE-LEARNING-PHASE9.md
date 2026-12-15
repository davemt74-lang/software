# Adaptive decisions for private phone projects

Open **Agent Chat → Main Feed → Specialists → Improvements**. Use **Save priority** to choose a goal for projects with the same steps, prerequisites, evidence requirements, holds and deadlines. The default suggestion uses recurring corrections, questions or missed deadlines. First-pass quality is the fallback when no problem dominates.

## Running a comparison

1. Review a proposed method and choose **Approve A/B test**. The priority is fixed for that comparison. Approval does not send anything.
2. Choose routine or unfamiliar work before drafting. The server selects the original A or approved change B in randomized pairs within that context. Choose the phones, edit the instructions, review the steps and explicitly start the project. Opening a preview never advances the pair.
3. Choose **Review evidence** to compare starts, completions, corrections, interruptions, first-pass results and time. **Continue testing** opens a fresh draft. **Approve strategy** applies only to matching work in that context. A later draft still requires owner review. **Stop test and undo** ends both contexts.
4. Main Feed reports use the existing opt-in, proactive Tasks setting, privacy checks, deduplication and daily limit. No extra chat is created. Use the project learning controls to pause or forget.

## Reading results

- A completed project needs approved evidence. Unfinished work is classified as pending, overdue, rejected, unsuccessful or abandoned. A stopped project is abandoned. A decline or failed delivery may recover and is reevaluated on the next read. Unavailable evidence blocks promotion. Skipped target steps do not count as successful treatments.
- Accuracy measures correction rounds. Interruptions count questions and blockers. Speed measures elapsed time through approval. First-pass quality requires on-time completion without corrections, questions or blockers. A longer deadline cannot improve the quality measure by itself.
- Within each context, lower costs win a pair. A completed project outranks an abandoned one. Ties count in the denominator. The 95% Wilson range describes observed pair wins. It is not a guarantee or a probability that a strategy will work. Owners select projects, recipients and contexts. These choices and repeated reviews can affect results.
- Approval requires at least six balanced, settled pairs, a lower bound above 50% for B, no lost completions or clean finishes and no worse average on the chosen measure. Tests are capped at twelve pairs per context. Post-approval use is monitored separately for the latest eight starts. Two consecutive B setbacks disable reuse in that context. Stop the comparison to review alternatives.
- The review uses up to 48 recent projects plus active evidence under existing retention and grant checks. Settings retain bounded identifiers, hashes, decisions and method codes. They contain no copied replies, contacts or attachments. The existing learning table is reused.

## Checks

Run from the repository root with the standard test environment. Use the disposable MySQL configuration for a second database pass.

```sh
php tests/phone-work-v1.php --learning --decisions
php tests/phone-work-v1.php --learning
php tests/agent-education-order-v1.php
node tests/phone-project-decisions-browser-v1.mjs
node tests/phone-project-learning-browser-v1.mjs
```
