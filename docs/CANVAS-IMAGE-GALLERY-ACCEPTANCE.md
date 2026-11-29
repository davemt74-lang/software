# Canvas image gallery and reviewed reuse

The release score is the number of gates below verified, out of ten. A completed
repository score requires green CI and an exact merged-source package. Live
provider and phone-device validation remains an installation check; repository
tests use controlled providers and browser fixtures.

| Gate | Required evidence |
| --- | --- |
| 1. Shared owner gallery | Actual editor mounts the gallery without disrupting source/workflow controls |
| 2. Saved results and lineage | Originals, variants, originating revision and source preview use canonical identities |
| 3. Recoverable history | Paged results have no duplicates; lost edit responses recover the original request |
| 4. Phone review | Actual native host opens a full-screen gallery/viewer, returns to app and keeps owner-only controls hidden |
| 5. Explicit paid edits | Real click, existing edit consent, limits, funding and one canonical provider execution |
| 6. Reviewed version continuity | New versions inherit nothing; owner can preview and approve at most 20 verified same-app earlier outputs without charge or file copies |
| 7. Stale review safety | Collection version and unchanged per-source grants survive concurrent tabs; native MySQL admits one competing save and rejects the stale one |
| 8. Revocation | Removed sources block reads and queued work; revoke/reapprove cannot revive old work; paid in-flight usage remains accounted without publishing unapproved output |
| 9. Authority and teardown | Owner/Agent/Chat/app/version isolation, paired no-login reads/edits, no phone/public approval management, stale pixels discarded after account changes, bounded previews and schema upgrade |
| 10. Release integrity | Existing canonical Image/Canvas/Gmail/calling checks remain green; directly extractable full Cloud ZIP matches merged source and release metadata |

Run Database Upgrade after deploying. Test on the owner page and one approved
phone: generate, preview, vary, reopen history, update the app, approve one old
image, edit it on the phone, remove the approval and verify later use is blocked.
Confirm the original and completed variants remain in private Media Library.
