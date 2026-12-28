# VP3 Cloud specialist remediation, Phase 1

Base revision `8dfd7319389e95fe22ad1699a5848c76cef0790b`. This change covers the access, review and writer baseline for A16, A01 and N10. It adds no schema migration, device enrollment, outbound channel or scheduled job. Existing user choices and notification duties remain in place.

## What a completed assignment means

A completed job can produce a private result, a pending handoff, a verified post or a withheld result. Only a verified message in the intended conversation proves a Chat post. Push acceptance, phone receipt, display, opening and a user reply each need separate evidence.

The integrated fixture reproduces a task preparation with `report=true` that ends as `private` with reason `specialist_report`. The current `vp3_initiative_proactive_specialist_v1` path intentionally defers this class of work to specialist routing. In the same account, a separate eligible Curiosity question posts in the authorized conversation and produces a safe push caption. This explains how the system can record useful activity while Chat stays quiet. It does not establish the reason for every production omission.

The next routing work needs to follow each useful result from preparation through a decision, saved handoff, exact message and notification. Keep the current protection against independently announcing every task or reminder.

## What changed

| Finding | Production behavior | Evidence and remaining limits |
| --- | --- | --- |
| A16 | Compare actual management state, mode, shared routing choices and private scope. Recheck the role grant on actionable opens. Recheck the destination, current role and instructions on Initiative delivery, push and voice claims. A rename during push preparation leaves the cursor unclaimed. | Fresh defaults have five proactive roles with three also eligible for default Ask or Report triggers. Migrated and explicit configurations are evaluated independently. A role selecting Watch before dispatch invalidates the old Ask. The fixture checks matching names, a rename, separate agents, a system agent, a second owner and revoked grants. Native notices retain their own policies. |
| A01 | The existing OB1 request carries an optional compact review for roles with current input or work due. Private preferences, scope, assignment state, relevant evidence and tools stay attached to their role. Exact source holds and contradictions narrow discretionary admissions. Unrelated tasks continue. | One role change at a time across all 29 identities. An offline responder applies a relevant instruction and ignores an unrelated one. A real queue admission then holds the named task while queuing independent calendar work. These checks prove plumbing and enforcement. Provider interpretation still needs live evaluation. |
| N10 | Immediate and deferred Initiative posting use a shared writer. With the owner decision ledger installed, re-entry for an identical saved run resolves to its original message. A mismatched replay fails. Different runs can retain distinct promises on a common source. Specialist tests are excluded from ordinary push. | The static register maps 93 SQL sites across 75 files and 187 caller groups. It records intended routing, including explicit exceptions. This count does not certify end-to-end behavior on every route. Cross-producer event identity, native obligations and delivery retries require further acceptance tests. |

## Review and privacy

The planner can return seven compact fields per role, in order. They describe depth, basis, preference relevance, an alternative, the next step, the current source and a contributing role. The server checks the role and source against the exact request. It accepts only predefined decision codes. An invented tool or unauthorized job still fails the existing job validator. A changed rule revision prevents the old assessment from committing.

The per-role receipt records bounded counts, codes and whether a peer or source was cited. The browser receives no source references, free-form reasons, private instructions, authorization digests or raw prompts from this projection. The latest assessment must match the owner, agent, Chat, policy, completed workflow action and corresponding Cloud receipt. The current role and rule revisions must still match. DDD labels planner statements separately from successful queue admission and delivery.

A legacy response without a decision stays unverified. The optional extension can be omitted at the existing prompt size limit. Private instructions remain intact. No extra model call is created for each role. Actual token consumption and latency depend on the provider.

## Reproduce offline

Run the focused checks from the repository root.

```sh
php tests/specialist-remediation-v8.php
php tests/specialist-chat-writers-v8.php
node --check chat-cognitive-presentation-v510.js
node tests/specialist-diagnostics-v8.cjs
```

The SQL inventory test scans shipped PHP entry points and application directories. It identifies each writer by path, enclosing named function and ordinal. It also checks named callers of writers and the specialist event helper. Inspect `php tests/specialist-chat-writers-v8.php --list` before updating the checked-in registry. Dynamic SQL and indirect runtime dispatch need separate review.

### Local verification

The local run used PHP 8.4 with SQLite and Node 24. All 29 selected PHP suites passed. They cover Initiative, coordination, Canvas, Brainstorm, scope isolation, specialist management, voice, follow-through, OB1, push, the writer inventory and the new remediation cases. The JavaScript syntax check and isolated DDD formatter test passed.

The all-role workflow fixture completed 29 receipts with an empty queue. A separate native source pass reported 6 ready, 1 limited, 17 unconfigured and 4 unavailable in the isolated dataset. Missing integrations received no fabricated success. Those numbers describe the fixture only.

No live mailbox, real AI provider, production database, physical phone, push service or hosted scheduler was used. Browser rendering, MySQL-compatible storage, real open and closed Chat operation under load, notification display and tap-through still need release validation.
