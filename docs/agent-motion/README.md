# Pinch and initial motion training connection

1. Deploy the complete Cloud build and run the existing `upgrade.php` flow.
2. In a ready, saved Chat, open Agent Eyes and start its camera explicitly.
3. Enable **Pinch hand controls**. Show one hand with the thumb and index open
   before pinching. Point toward a motion button, pinch and release to select.
4. Open **Personal motion training connection**, enter a name and check the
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
