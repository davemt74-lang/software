# Camera startup acceptance

Score is one point per completed automated criterion below. Passing all ten
is **10/10 for this scoped startup/recovery implementation**, not a claim of
10/10 physical-camera accuracy, host connectivity or GPU performance.

| Point | Completion criterion | Evidence |
| --- | --- | --- |
| 1 | Initial and retried loads explicitly validate every required participant model before requesting a camera. | Rejected and silently failed model cases. |
| 2 | Blocked imports and unexpected runtime versions recover by explicit Retry on the pinned release. | Human runtime/version cases plus optional Pinch root/dependency/timeout browser journeys. |
| 3 | Backend failures and unexpected backends prevent camera acquisition and can recover. | Initialization and wrong-backend cases. |
| 4 | Deadlines restore usable controls and serialize outstanding work before reset/retry. | Model timeout with immediate Retry; max concurrent loads is one. |
| 5 | Stalled owned model requests abort, and recovery preserves pinned configuration while bypassing the failed model cache. | Fetch timeout and fresh-network constructor assertions. |
| 6 | Stop and Chat changes prevent late model completion from opening a camera; an initial Chat restore consumes a fresh detection after binding. | Stop, navigation event, changed saved Chat without an event, and restoration during first inference. |
| 7 | Permission errors, late grants and playback timeouts release stale tracks; Retry leaves one active stream. | Camera denial, delayed permission, permission timeout and preview timeout. |
| 8 | Optional hand-model failures recover on the existing Eyes camera; detector error results cannot count as working inference. | Hand failure/retry and error-result cases; retained Pinch browser suite. |
| 9 | Readiness is visible in the panel and ddd; safe last-failure metadata survives recovery, with explicit retrying/failed/stopped/recovered results. Copy/Download respect owner/Agent/Chat fences. | Startup recovery-result fixture plus ddd allowlist, identity and export assertions. |
| 10 | Existing participant, shared-camera and Pinch behavior stays functional; desktop/mobile diagnostics fit. | Retained camera/sensory/motion browser suites and ddd responsive assertions. |

Primary command: `node tests/agent-eyes-startup-browser-v1.mjs`.
Companion commands are listed in the README and app-control workflow. Every
fixture intercepts the external detector and uses synthetic camera input.

## Target-device trial (pending deployment)

Use a physical camera on the deployment PC. Verify cold and warm startup,
denied permission followed by approval, an interrupted model download followed
by manual Retry, Stop during loading, participant tracking with Pinch, and a
Chat change during startup. Confirm the browser camera indicator goes off on
Stop, only one camera is active, and ddd reports the observed stage. Record
device/browser details and readiness/inference timings. These results remain
unverified until the target-device trial is actually performed.
