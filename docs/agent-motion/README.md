# Pinch and initial motion training connection

1. Deploy the complete Cloud build and run the existing `upgrade.php` flow.
2. In a ready, saved Chat, open Agent Eyes and start its camera explicitly.
3. Enable **Pinch hand controls**. Show one hand with the thumb and index open
   before pinching. Point toward a motion button, pinch and release to select.
4. Open **Personal motion examples**, enter a name and check the
   recording consent box. Record at least two seconds, then Stop & review.
5. Replay the skeleton and use **Save reviewed example** only if correct.
6. Open the personal inbox to review or delete saved examples for this Agent.

Controls start off. No camera starts on page load or from enabling Pinch alone.
Use the normal camera Stop control to release its one camera stream. Pinch
pauses on hidden pages or focus loss and must be enabled again. Native buttons
remain usable with mouse, touch and keyboard. Recording examples does not yet
train a model, offer a public contribution or award usage credits.

The original Pinch Canvas drawing/selection interface remains standalone.
VP3 imports four immutable gesture modules with checked source hashes; it does
not duplicate or embed that canvas application. See the
[connection contract](../../contracts/motion-training-v1/README.md) for the
source version, data boundary and future training extension points.

## Verification

Run `node tests/agent-motion-v1.mjs`, `php tests/agent-motion-training-v1.php`
and `node tests/agent-motion-browser-v1.mjs`. The last check requires Playwright
and Chromium. Existing Agent Eyes and live-context checks accompany the new
workflow. Source checks, actual service/database checks, fake-camera browser
integration and responsive previews are separate from physical-camera
recognition quality. A real webcam trial is still required on the target PC;
the browser fixture supplies deterministic detector keypoints and cannot
measure recognition accuracy, GPU latency or the installed host's CDN access.

Rollback: disable Pinch to stop this module while retaining Agent Eyes. To roll
back code, use the prior complete Cloud build; the additive private inbox table
can remain. No token or shared-model records are changed.

## Motion runtime and performance diagnostics

`pacing-metrics-v1` uses one outstanding motion inference on the existing Eyes
queue. A frame period includes time already spent waiting/inferencing; it no
longer adds 70 ms after every result. The target is capped at 30 FPS and reduced
to a slower frame rate reported by the camera. This is a scheduling ceiling,
not a performance guarantee. Duplicate video timestamps skip inference and do
not become false missing-hand observations. A 600 ms camera stall or an
inference taking over 600 ms disables Pinch while retaining the Eyes camera.
Existing recognition ownership and capture freshness checks still apply.

Open `ddd` in owner Chat and inspect Agent Eyes. Copy/Download includes motion
runtime, Pinch/extractor versions, model loading state, pause reason, counters,
effective FPS and p95 detector/queue timings. Telemetry is local, numeric and
bounded to 180 result rows; no skeletons, labels, images or account references
are retained in its metrics. Metrics reset when enabling and on Chat changes.
Effective FPS uses recent accepted result intervals within five seconds and
reports zero when the last result is over 600 ms old. Warm-up timing is separate
from inference. Diagnostic redraw events are throttled to at most once a second
during tracking, with immediate updates for enable/stop/error transitions.

Run `node tests/agent-motion-runtime-v1.mjs` for pacing and telemetry acceptance.
Run `node tools/benchmark-agent-motion-runtime-v1.mjs --output /tmp/vp3-motion-qa/runtime-benchmark.json`
for the reproducible baseline comparison. It models a fixed camera, detector
cost and participant-scan workload, and executes the real pinned recognizers
and recorder on synthetic landmark inputs. The baseline includes the old 70 ms
delay; the new run uses the production pacer. Both must preserve the gesture
sequence and valid examples. Its modeled FPS is not physical webcam/GPU
performance. The existing app-control gate saves this result with UI previews.

For a physical comparison, use the same PC, browser, camera resolution, lighting
and recognizer release for both builds. Warm models, then record 60 seconds of
`ddd` diagnostics with Pinch enabled and the same participant scan settings.
Compare effective FPS, queue/inference p95, interruptions and actual gesture
success; report the device details. Keep raw camera media out of debug reports.

## Camera startup and recovery

`eyes-startup-v1` reports software import, WebGL backend initialization,
participant models, permission, preview and the first successful inference.
It validates Human 3.3.6 model download stats as well as logical model entries;
a resolved loader promise alone does not establish readiness. Hand models load
only after Pinch is enabled. A failed hand load keeps the same camera stream.

The software, backend and first inference stages allow 15 seconds each; model
loads and camera permission allow 30 seconds, and preview playback allows 10.
Stop and Chat changes cancel the attempt immediately. Owned model fetches are
aborted where supported. A late permission grant releases its tracks. Actual
detector/model operations remain serialized after a UI deadline; Retry waits
for their settlement before resetting models, so operations cannot overlap.
An unresponsive browser/GPU operation may require closing the page; a deadline
cannot force the browser to finish it.

Recovery is manual: **Retry camera**, or enable Pinch again after a hand-model
failure. There is no automatic camera restart. Recovery disposes only this
engine's graph models, resets the provider's model state and reconstructs it
with the full pinned configuration. Recovery bypasses Human's model cache for
this page session; it does not clear unrelated browser caches or stored
participant samples. The pinned runtime receives a retry query only after a
failed import. Startup readiness finishes after the first valid detector
result; participant account requests continue independently.

`ddd` has a visible **Camera readiness** section and includes the same fields
in Copy/Download: stage, attempt, pinned version, model/cache state and a safe
failure code, known asset basename and HTTP status when available. No model
response body, provider exception text, camera content or URL is exported.
Diagnostics belong to the current owner, Agent and Chat.

The latest sanitized failure survives a successful retry in this Chat. The
report identifies its stage/asset alongside an explicit recovery result:
No retry attempted, Retry in progress, Retry failed, Retry stopped or Recovered.
Chat/account changes clear the previous scope's failure and recovery receipt.

Run `node tests/agent-eyes-startup-browser-v1.mjs` and
`node tests/chat-connection-diagnostics-browser-v1.mjs`. See
[startup acceptance](STARTUP-ACCEPTANCE.md) for the scored completion criteria
and the separate physical-device trial.

## VP3 gesture actions

Open **VP3 gesture actions** in the Eyes panel. With the camera and Pinch
enabled, choose **Preview only** to inspect recognitions, then **Active
controls** to use the selected mappings. Double pinch, a three-second hold
and four directional swipes can map to Focus Chat, Open motion examples,
Stop Agent, Pause Pinch, Stop camera or No action. The same fixed controls
also support point/pinch/release and normal mouse, touch and keyboard input.

Settings are saved per owner and Agent in this browser. Activation starts
Off and resets on camera stop, focus loss, page hiding and Chat navigation.
Changing a mapping resets recognition, requiring a fresh open hand. Global
mappings pause during recording/saving; the recording controls retain their
existing point-and-select behavior. Gestures captured by a marked button do
not also run an empty-space mapping. Actions have a one-second cooldown.

The router consumes the private camera recognizer callback, never the public
motion observation event or an Agent command. It checks the current saved
Chat and exact camera session again immediately before activation. It cannot
send a message, alter the Chat draft, save/delete samples, start sensors or
dispatch arbitrary selectors/commands. The existing Stop Agent control keeps
its normal behavior, including stopping ongoing voice and screen sharing.

`ddd` shows the activation mode and last allowlisted action/result, including
Preview only and Control unavailable. Copy/Download use the same bounded
fields without landmarks, mapping labels or provider exception text.
The optional Pinch module has a 15-second import deadline. Reopen the controls
or enable Pinch to retry after a blocked download. Retry refreshes both the
adapter and its unchanged pinned dependency URLs; late imports start no sensor.
See [gesture acceptance](GESTURE-ACTIONS.md) for verification and device trials.
