# VP3 gesture-action acceptance

One point per completed criterion. The automated implementation can reach
10/10 after final CI and integration; physical recognition quality remains
separate until David's camera/browser trial.

| Point | Criterion | Evidence |
| --- | --- | --- |
| 1 | Off by default; configuration never starts a sensor. | Browser preferences/activation journey. |
| 2 | Preview names the selected action and produces no control effect. | Real camera-fixture double pinch; draft retained. |
| 3 | Active mappings use the current native controls exactly once. | Real double pinch, hold and targeted selection; one-second cooldown. |
| 4 | Fixed trigger/action names; arbitrary page events cannot dispatch. | Router allowlist and public-event browser test. |
| 5 | Current focused Chat and exact camera session are rechecked at activation. | Scope predicate tests and navigation during delayed inference. |
| 6 | Stop, blur, hidden page and navigation revoke activation. | Motion lifecycle regressions; explicit rearming required. |
| 7 | Recording/saving and captured targets exclude global mappings. | Real recording/double-pinch and held training-target checks. |
| 8 | Per-owner/Agent preferences and blocked imports recover safely. | Separate owner, invalid/blocked storage and Reset; blocked module/dependency and timed-out import recovery without refresh. |
| 9 | Visible results and ddd exports expose bounded action metadata. | UI and Copy/Download diagnostics with private canaries. |
| 10 | Existing startup, camera, training and responsive controls remain functional. | Startup/motion/sensory suites; desktop, 360px, 320px previews; final CI. |

Commands: `node tests/agent-gesture-actions-v1.mjs`,
`node tests/agent-gesture-actions-browser-v1.mjs`,
`node tests/agent-eyes-startup-browser-v1.mjs`,
`node tests/agent-motion-browser-v1.mjs`,
`node tests/agent-live-sensory-producers-browser.mjs` and
`node tests/chat-connection-diagnostics-browser-v1.mjs`.
The existing app-control/Recovery gates run the new checks; no workflow is added.

The Pinch v1.7.0 recognition sources and hand21 training contract stay pinned.
VP3 adds local action routing only. Body tracking and training development stay
in the standalone Pinch project. Neither stored mappings nor coarse motion
observations confer identity, instruction or remote-action authority.

## Target-device trial

On the deployment PC, try every chosen gesture in Preview first, then Active.
Check empty-space double pinch and hold, all four swipes, a button selection,
camera Stop, focus loss, a Chat change and an unfinished recording. Confirm
the actual control and ddd receipt agree, the Chat draft survives and only one
camera remains active. Capture device/browser and performance observations.
These results remain unverified until tested with the physical webcam.
