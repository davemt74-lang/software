# Call image collaboration

This is the authorized continuation of PR #1000. PR #1002 merged the qualified in-Chat calling, one-minute scheduling and recovery source at 40962a419008c58847d7cbee3f09772408dbb2be. Section 3 integrates that source before combined qualification.

## Delivery order

1. Voice revisions, exact version selection, phone feedback and reference photos.
2. Confirmed viewing receipts, saved call image summaries and reviewed follow-through.
3. Optional Agent visual suggestions and private call-created Canvas app previews.

Each section uses the canonical image queue, private Media, original Chat,
current call/Agent permission and the exact approved phone enrollment. Selection,
comparison and reading spend no image credits. Paid revisions share the existing
two-request call cap and normal account budget. Ambiguous references require an
explicit choice. A completed revision never deletes an earlier image.

## Scoring

Each feature earns one point for each independently verified gate: native user
journey, exact source binding, current permissions, durable retry behavior,
revocation during work, original Chat integration, phone behavior, desktop/mobile
controls, retained provider/calling regressions, and green final-source CI plus
merged-source deployment verification. Do not score an unverified gate as passed.
Physical handset, live image/speech provider and carrier timing remain installation
checks and must not be described as repository-tested behavior.

## Status

Section 1 is merged in [PR #1003](https://github.com/davemt74-lang/software/pull/1003). All 16 applicable final-head workflows passed on 865185df8329f2a8a707d896500498841e237f4d; the merge is 054d886b901142ff5c4416ce7c5e27c355ebd81f. The final combined deployment gate remains pending.

The checkpoint `9341579cf17abcbd4a2342c1ba55f2ac47ee3c96` passed 35 new native cases on SQLite and MariaDB, 38 retained call-image cases, 20 app-image cases, 97 composer assertions and 167 upgrade cases. Its Chromium/WebKit journeys pass at 1280, 390 and 320 pixels; all six captures in artifact `15410091093` were reviewed. The strengthened working revision adds interrupted-post recovery, protected selection speech, photo admission limits and 178 upgrade cases, and requires its own final CI. Deployment instructions are in `CALL-IMAGE-COLLABORATION-DEPLOY.txt`.
Subsequent sections remain authorized and pending; continue after each reviewed
section is merged. Persist exact commits, checks and remaining work here.

Section 2 implements foreground phone display receipts and historical summaries,
with zero-provider voice/phone proposals and explicit owner Knowledge/project or
one-time reminder review. Canonical writers keep durable result receipts and
rollback if final authority changes. Local qualification is in progress; no
unverified release score is claimed. See CALL-IMAGE-FOLLOWTHROUGH-DEPLOY.txt.

Section 2 is in PR #1005. Its native follow-ups pass 32 checks on SQLite and
MariaDB and 182 upgrade cases. Browser qualification found and fixed selector
accessible names; final-head CI remains required.

Section 3 implements optional bounded visual proposals and private call-created
Coding drafts. Exact addressed acceptance, expiry, one-proposal/one-app caps,
current call source proofs, canonical provider/lease execution, private untested
preview delivery and protected spoken notices are covered by the new native
suite. See CALL-VISUAL-APPS-DEPLOY.txt. Final CI and combined release verification
are pending; do not mark those gates complete prematurely.
