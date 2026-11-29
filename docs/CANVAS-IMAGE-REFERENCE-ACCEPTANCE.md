# Canvas image reference editing acceptance

This extends the existing canonical Image Specialist queue. It adds no second
execution path or provider credentials to app code. Release acceptance requires
all ten criteria below; a live paid provider/device run remains a deployment
check, separate from the controlled repository fixtures.

| Criterion | Evidence |
| --- | --- |
| 1. Owner opts into editing separately | Default-off strict permission, legacy migration and owner settings tests |
| 2. Source authority stays private and exact | Same owner/Agent/Chat/app/version binding; approved attachment manifest or completed canonical output; URL, asset-ID and cross-scope rejection |
| 3. Prompt edits use the exact approved source | Controlled transport asserts the source content hash and fixed image-edit endpoint |
| 4. Originals survive every variation | Immutable new output, original SHA unchanged, chained and branched source lineage |
| 5. Manual actions require a real click | Trusted host/browser genuine-click checks; generated synthetic click rejected |
| 6. Automatic edits retain existing limits | Startup/event/timer consent, stable source/prompt identity, shared caps and canonical account lock; native MySQL concurrent admission |
| 7. Lost results do not create another paid request | Reload recovery, duplicate admission, unchanged event identity across permission toggles, uncertain outcome fence |
| 8. Revocation takes effect before execution/publication | Edit/phone grants, source digest and canonical completion rechecked; paid in-flight usage retained without publishing revoked output |
| 9. Saved results remain usable on owner and phone | Scoped cursor history with no duplicates; choosing originals/variants; paired phone needs no main-user login; active attachment changes use a tested private draft |
| 10. Release remains compatible | Desktop/phone browser checks, 25 MiB verified generated-reference transport under 128 MiB, existing Canvas/Image Specialist/upgrade checks and release CI |

## Installation check

Deploy the complete merged Cloud ZIP, run Database Upgrade, then open a tested
and applied Canvas app. Attach the intended photo through App image before
testing/applying a new version. Enable generation and the separate edit choice.
Choose phone and automatic permissions only when wanted.

On the owner page, edit a generated result, choose the original again, and edit
the attached photo. Confirm both originals and new variants remain available
after reopening. If automatic execution is enabled, reload the same logical
event and confirm it recovers the saved result. Repeat on an approved paired
phone with no main-user login. Revoke edits and confirm new edits are blocked.

App code and timers run while the app is open; this release does not add a
closed-browser image scheduler. Public anonymous Canvas apps remain ineligible.
