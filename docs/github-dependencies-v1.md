# Reviewed PR dependencies and conflicts

Section 7 adds a private merge-order plan to the original GitHub watch group.
Saving a plan does not modify GitHub. The existing source worker supplies current
PR evidence; graph reads and saves perform no provider or model calls.

The bounded acyclic graph retains exact selected watch identities and reviewed
head commits. Dependency edges, current source head/base and the previous saved
revision are bound into the review hash. A browser-authorized owner transaction
rechecks the original card, scope, grant and source before saving encrypted data.
Identical save recovery preserves the revision; competing edits must review the
new revision. Source, access and specialist changes cannot authorize late saves.

Topological projection uses fresh active observations. Required PRs must be
observed merged with their own prerequisites satisfied; closed, conflicting,
unverified and changed-source prerequisites remain blockers. Unknown GitHub
mergeability never becomes clear. Merged PRs with unmet prerequisites retain
their observed merge fact without clearing transitive dependency blockers.

Only owner-reviewed links affect the plan. Stacked-PR suggestions match exact
base branch and base SHA to another selected head in the same repository.
Neither suggestions nor passing checks imply code compatibility, code inclusion,
all branch-rule approval or merge authority. Unrelated check timestamps do not
change the material Chat revision.

## Software verification checklist

All ten rows must have passing evidence on the published head before scoring
software verification 10/10. Browser and hosted release qualification are still
required while GitHub's Actions outage prevents workflow scheduling.

| Criterion | Evidence |
| --- | --- |
| Bounded valid relationships | Native tests reject cycles, self-links, duplicates, excess links and sources outside the saved group |
| Useful ordering and progress | Native/HTTP worker checks preserve stable topological order and advance after required merges |
| Transitive dependency handling | Out-of-order merges retain unmet prerequisites as blockers |
| Truthful current conflict evidence | Unknown mergeability, stale/paused watches, failures, drafts and changed linked heads cannot appear clear |
| Reviewed exact identity | Current source head/base, original group/card, grant and saved revision bind review/save |
| Durable recovery and concurrency | Repeated identical and concurrent actual HTTP saves preserve one revision; competing plans cannot overwrite |
| Current private authority | Browser revocation, other Chat, changed grant and source drift reject late saves and withdraw details |
| No hidden side effects | Encrypted explicit migration, zero provider/model calls on read/save, no inferred merge authority and stable Chat material revision |
| Desktop/mobile/keyboard interface | Production Chat browser journey with 1180/320-pixel screenshots, review editing, progress, Escape focus and withdrawal |
| Release qualification | Supported PHP/native MySQL matrix, existing regressions, HTTP/browser gate and all applicable current-head hosted workflows |

Deployment: [GITHUB-DEPENDENCIES-DEPLOY.txt](GITHUB-DEPENDENCIES-DEPLOY.txt).
