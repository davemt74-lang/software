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
