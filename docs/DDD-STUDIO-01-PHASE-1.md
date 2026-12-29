# Studio 01 · room integration, Phase 1

The DDD room trial uses the existing Studio 01 asset. It works independently of HomeServer pairing, Agent Eyes, MediaPipe, Tracky, Unsplat and VP3 World. It makes no physical measurements. No installation, migration, storage grant or production configuration is needed.

## Frozen plan

The owner authorized Phase 1 under VP3–Unsplat Revision 5 on December 28, 2026. Preserve the two original documents privately. These SHA-256 values identify the approved files without distributing the documents or any grading answers in the web root.

| Baseline | SHA-256 |
| --- | --- |
| VP3-Unsplat-Integration-Plan-R5.pdf | `e2673f978c5c1e6717deb5b485150173cc91ad35f0a2c0041b236e8dcb996ab8` |
| VP3-Unsplat-Integration-Plan-R5.html | `f406a27ddc26d329b9529832743b492049a318ed4fba8bec20a709aecda99591` |
| assets/ddd-room-v1/studio.glb | `26b343a0e908e335884b8e28eec8f0bc798daf6942aabd84f8c9e295c1f722e7` |

Cloud base `789f8521b02fcb1fcca13acf19d0fd134755f291`. A change to the sample requires explicit reference review, including the independently pinned tests. Never update the digest automatically from the asset under test.

## Try it

1. In live DDD choose **Studio 01** beside **Pose Studio**. No camera start is needed. The viewer requires HTTPS or localhost for verification.
2. Choose **Move desk**. Compare the desk position before and after **Apply to draft**. Use **Show original** and **Show draft**. The six supported items follow exactly once. The chair stays in place.
3. Choose **Bump camera**. The observation moves the fixed landmarks together. Alignment pauses in the simulation. No furniture change is offered.
4. Choose **Cover monitor**. The right display remains in the sample, with its current visibility unresolved.
5. **Reset trial** drops the change. **Close** or Escape disposes of the trial. Changing scenarios starts a fresh copy. The avatar and camera reset in the viewer is separate from the trial reset.

The trial accepts no custom room uploads. Its temporary draft has no room registry key and never enters the storage, export, capture, notification or automation paths. Existing Map room and its legacy sample remain available under their own controls. A person already running a separate camera session should not expect Studio 01 to stop that session.

## Phase boundaries and evidence

| R5 item | What to verify |
| --- | --- |
| 01, 16 · Camera separation | No sample startup work, media prompt, countdown, worker or frame access. Absent, denied, active, busy, pose, mirror and pairing fixtures. R7 preview and pose-only sources cannot authorize a map request. |
| 17 · Base integrity | Verify the 1,795,420 bytes before display. Isolate per-open drafts, reject substituted layouts, drop stale proposals, and close on chat, owner or profile changes. |
| 18 · Geometry | Right-handed meters, Y up, floor center, north −Z. Positive yaw rotates +Z toward +X. The design is 6 × 4.5 × 2.8 m. Floor geometry spans 6.010 × 4.510 m. The 5.88 × 4.38 m placement area precedes body margins and six collision footprints. |
| 26 · Evidence separation | Each test prepares a one-use sealed synthetic layout, targets, visibility metadata and expected outcomes. A separate restricted child reads the pinned replay module. The grader checks all cases, identities, digests and forbidden-read results. No missing evidence can pass. |
| C2, C3, C4 · Sample boundary | No writes, live effects or camera handoff in the simulation. This covers only the sample side of these conflicts. |
| 23 · Later reconstruction | The three owner demonstrations are public examples. Never score a reconstruction using these examples as blind inputs. Require independent operating-system isolation, new private scenes, reserved imagery and visibility grading before a real solver test. |

The replay compares **synthetic, labeled coordinates**. It is intentionally limited to two or more consistent time-ordered readings and a 2–25 cm lateral demonstration. Three reference points determine whether alignment is still trustworthy. A gap over 500 ms or more than 4,096 input records makes this trial inconclusive. These values belong to this fixture alone. The observer has no model, live sensor, recognition or tracking code. The permission checks and isolated VM exercise the reviewed replay module. They do not qualify third-party solver code.

## Regression checks

Use Node 22 or later. For browser integration use the Playwright and Chromium versions from the existing DDD Cloud job. The standalone browser test honors `VP3_PLAYWRIGHT_MODULE` and `PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH`.

```sh
node --test tests/ddd-studio-{reference,replay,isolation}-v1.mjs tests/ddd-room-{mesh,motion}-v1.mjs
node tests/ddd-studio-browser-v1.mjs
STUDIO_CPU=1 node tests/ddd-studio-browser-v1.mjs
node tests/ddd-cloud-install-v1.mjs
node tests/chat-ddd-live-browser-v1.mjs
```

The Cloud installation suite includes the four new Studio checks. The full DDD suite also opens the trial from a running dashboard before checking Map room. Test desktop and mobile, both renderer paths, close during an in-flight load, refresh after a rejected sample, chat teardown and physical capture controls. Re-run on an isolated three-way combination with the current R7 Cloud branch and its matching HomeServer sources. Keep the existing pairing, recovery and authenticated worker fixtures.

Phase 2 owns durable room saves, authorization, deletions and restore. Phase 3 owns general editing. All remaining R5 findings and conflicts stay assigned to their original phases. No room is published, no sensor is enabled and no World rights are created by this phase.
