# Canvas automatic images — release acceptance

Scope: private tested and applied Canvas apps can request images from code at
startup, on app events, or on a timer. Each trigger requires an explicit owner
grant for that source version. This extends the canonical Image Specialist;
it does not add a second queue or a closed-browser app scheduler.

Score the phase against these ten acceptance checks, one point each:

| Check | Required evidence |
| --- | --- |
| Existing apps stay manual until opted in | Legacy migration preserves enabled/phone grants, old request/asset identity and empty automatic permissions |
| Code can generate without a click | Approved startup and event calls cross the trusted runtime and secure controller; healthy app readiness precedes startup admission |
| Only allowed triggers run | Worker, iframe, trusted owner/phone host and server reject unapproved triggers; generated code cannot edit permissions |
| Timer cadence is enforced | The server owner lock enforces the saved 1–1440 minute interval across new keys, reloads and permission changes |
| Costs remain bounded | Manual and automatic calls share the existing 1–20 rolling daily cap, canonical active slot and account AI/service policy |
| Logical events do not create repeat charges | Concurrent native MySQL calls, fresh request UUIDs, reloads and permission toggles recover the original event; a changed prompt conflicts |
| Revocation remains effective | Source, trigger, pairing and account authority are rechecked before dispatch and publication; in-flight paid usage is recorded without stale publication |
| Results stay private | The worker receives status and display acknowledgement, not private pixels, URLs or credentials; anonymous public apps cannot generate |
| Approved connected phones work without login | Real native paired authority accepts automatic event code and restores its saved result; a phone cannot widen trigger or settings authority |
| Upgrade and review remain usable | The real upgrade page rejects each partial schema without writes; desktop/390px controls, samples, recovery and existing Canvas/Image regressions pass |

Evidence lives in `tests/coding-canvas-images-automatic-v1.php`,
`tests/coding-canvas-images-v1.php`, `tests/phone-canvas-images-v1.php`,
`tests/coding-canvas-images-http-v1.mjs`,
`tests/coding-canvas-images-browser.mjs` and
`tests/upgrade-database-connection.php`. Existing Authority and Recovery
workflows run the new cases; the production manifest records
`canvas_image_automation: owner-trigger-grants-v1`.

Provider execution in these checks is controlled and does not spend live AI
credits. A real provider call and real phone suspend/resume behavior are
installation checks. App timers depend on the browser running; resuming does
not promise exact-time delivery or automatically catch up missed periods.
