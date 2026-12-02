# Audio Starter and Screen + Camera: integration audit

Review date: 2026-12-01, America/Phoenix. This is a living engineering audit;
check the evidence ledger and PR heads before treating a repair as released.

## Verdict and scope

**The two local benches do not implement authenticated production devices.**
Audio Starter has a substantial defensive local test/flash implementation. The
S31 bench had independently reproduced correctness and lifecycle defects; the
repair merged in Otro PR [#389](https://github.com/davemt74-lang/otro/pull/389).
Production kit enrollment, credentials, kit media transport, effective remote
sensor permissions and authenticated per-kit Tracky events remain missing.
Neither a compilation nor a HomeServer heartbeat closes those gaps.

This audit does not approve shipping customer kits. Local pilot testing can
proceed only with the matching reviewed bench firmware/tools and the physical
checklist below. Software readiness and physical acceptance have separate gates.
No device, microphone, camera, live account or production database was exercised.

Baselines: Cloud `306fb84a` and Otro `df795898f6769e75b06c57800d59fbb0f3d11ab2`.
The latter includes the independently reviewed/merged flash-offset PR #388,
reviewed head `636eabb1cdbaa08fba6175aeb0f253bb318b0510`, 10 successful hosted
jobs. PR #389 merged at `790b2eac4480b216c8e38ccebd29288e44c117e5` after all
11 hosted jobs passed on `764fe941c9f66a3ed4b3b5b9cf6e80da4ccd4f4e`, including
actual ESP32-S31 compilation and Windows/Linux host checks. Its first revision
published source-equivalent tree
`c9be86bcfcf9c13369ecb86737e0fce2e88d4036` at
`480b1c5d38a414ffb6176e5ac8916650e942bea3`.

## Actual architecture

```mermaid
flowchart TD
  A["Audio Starter bench firmware"] -->|"USB diagnostics; media stays in RAM"| B["Audio bench host tool"]
  C["S31 bench firmware"] -->|"USB diagnostics; local preview and audio"| D["S31 bench host tool"]
  E["Legacy vp3-hw-v1 controller"] --> F["HomeServer hardware adapter"]
  F --> G["Existing physical Agent runtime"]
  H["Computer audio via PortAudio"] <--> G
  I["HomeServer fleet and Tracky observations"] -->|"Authenticated HomeServer sync"| J["Cloud Tracky mirrors"]
  K["Verified purchase and owner records"] --> L["My hardware and Builder"]
  J -->|"Owner-selected context association"| L
```

There is no implemented connection from either bench host/firmware to the native
Agent media pipeline or authenticated kit enrollment. `hardware_adapters.py`
expects JSON `vp3-hw-v1`; Audio Starter uses `vp3.audio-bench.v1`; S31 uses its
own bench wire protocol. `device_audio.py` opens desktop `sounddevice` devices.
`physical_agent.py` routes that audio through existing transcription, canonical
conversation and speech handling; it does not read MCU audio. `device_rollout.py`
updates HomeServer release packages, not these MCU applications.

Cloud `hardware-owned-v1.php` creates separate purchase-backed units using
order/line/ordinal identities and retains the frozen component snapshot.
`hardware-builds-v1.php` saves owner-reported install/update history. Its reported
version is not a device-verified version. `hardware-tracky-v1.php` reads existing
owner-scoped mirrors, checks current HomeServer authorization and reconciliation,
and keeps `paired=false`, `verified_sdk_version=null` and
`identity_verified_for_kit=false`. This distinction is correct and preserved.

## Bench-to-production boundary matrix

| Boundary | Audio Starter | Screen + Camera | Production acceptance gate |
|---|---|---|---|
| Discovery → identity | Persistent random NVS correlation ID plus per-boot nonce; no credential | Per-boot nonce; no persistent authenticated device identity | Prove an enrolled credential; bind device, owner, purchased unit and installation independently |
| Enrollment → ownership | Missing | Missing | Authorized expiring enrollment; proof of verifier; atomic one-time exchange; per-installation credentials; revoke/rotate/reset and cross-owner tests |
| Commands → media | RAM recording/playback only; no off-board PCM transport | Local PCM and still preview only; no off-board media transport | Real bytes reach the intended HomeServer consumer and return to the correct device; bounded flow control, formats, cancellation and reconnect |
| Permission → action | Explicit local bench commands; boot/sequence fence | Explicit local commands; v3 adds enforced boot/sequence fence | Current owner policy at dispatch, execution, media acceptance and reconnect; visible capture; local-only policy; withdrawal stops queued/active work |
| Observation → Tracky | No kit reporter | No kit reporter | Source/session-bound, authenticated kit events with freshness, receipt time, duplicate/replay handling and per-kit separation |
| Updates → trusted firmware | Manifest/file/image integrity; no production signing root | Basic manifest hashes/offset checks; stronger verification still required | Trusted signing key, signed exact board/version/artifact manifest, anti-downgrade/recovery and secure-storage provisioning model |

Local request IDs, random boot IDs, USB port names, firmware strings and
self-reported serial/MAC values are not credentials. A HomeServer-authenticated
observation establishes its reporting source, not independent embedded identity.

## Findings, reproduction and corrective work

| ID | Severity / type | Evidence and reproduction | Status / required correction |
|---|---|---|---|
| F01 | High correctness | S31 `build_and_flash.py` expected ESP32 offset 0x1000; generated S31 bootloader is 0x2000 | Fixed/merged in #388; native/hosted tests verified; additional integrity review remains |
| F02 | High local safety | Original `SerialBench.execute` sent AUDIO_RECORD without HELLO; incompatible serial endpoint received media command | Reproduced failing regression; #389 requires compatible firmware/board and fresh boot before mutation |
| F03 | High reliability | v2 core parsed only request ID/command; advertised boot nonce never entered request validation | #389 adds enforced 128-bit boot and monotonic command fence; exact replay, wrong boot and skipped sequences rejected |
| F04 | Medium evidence | Error-containing reports, arbitrary STATUS and incomplete/unaligned PCM counts could pass | Four pre-fix behavioral regressions recorded; #389 tightens exact software verdicts and preserves physical-unverified status |
| F05 | High memory/privacy | S31 camera copied using mapped allocation size rather than dequeued bytesused; ignored stride and odd UYVY pairs | #389 validates actual payload/stride/dimensions, bounds and byte order with sanitizer tests |
| F06 | High lifecycle | Failed display lock in release_frame was ignored before replacing global frame/canvas pointers; CAMERA_OFF could claim removal without cleanup | #389 replaces under one lock, retains live ownership on failure, reports failure and requires reset |
| F07 | High lifecycle | S31 ignored codec close results and Cancel had only a non-quiescent acknowledgement | #389 checks close/idle data-interface shutdown and amplifier-off, zeros RAM, emits terminal shutdown results; hardware/vendor call latency still requires acceptance |
| F08 | High privacy / validation | Cloud fleet normalizer used PHP !empty on diagnostic/recovery/visibility flags; string "false" became true | Reproduced; current Cloud repair requires JSON booleans and adds 28 negative cases to the actual mirror/projection suite |
| F09 | Production release blocker | Neither bench has owner-bound credentials, production kit media transport or per-kit authenticated telemetry | Missing implementation; do not score as integrated from manual records or legacy HomeServer tests |
| F10 | Production release blocker | Neither firmware distribution establishes a production signing/provisioning trust root | Define signing/storage/generation policy; implement verified artifact and rollback path; no secure-boot/flash-encryption hardware provisioning is asserted |
| F11 | High distribution | S31 prebuilt verifier accepted image magic plus resealable hashes, and flashed original paths after checking them | Otro PR #390 adds structural chip/application/partition validation, reviewed digest and private staging; 49 local tests pass, hosted checks pending |
| F12 | Medium reproducibility | Actual S31 app descriptor reported version 1 while the bench claimed 0.2.0; transitive components were unlocked | #389 binds compiled PROJECT_VER to S31_VERSION and checks it in the actual build; dependency lock/config artifacts retained; pinning release dependencies remains a gate |
| F13 | High privacy/freshness | Main fleet-health API returned raw stored snapshots without current owner/plugin/native-session/freshness guards and attempted DDL on GET | Current Cloud repair reuses owner/session fences, read-time qualification and read-only queries; UI clears unavailable/private cached results and rejects late responses |

## Scores and evidence-based completion gates

Scores measure current software against the complete requested section, including
missing integration. They are engineering estimates, not a certification. A
passing focused regression suite does not assign that entire section 10/10.
Pending hosted/physical results are not counted as passes.

| Section | Initial score /10 | Verified evidence and remaining gate to 10/10 | Physical acceptance |
|---|---:|---|---|
| Audio Starter firmware | 8.5 | Bounded single-task state machine, boot/sequence fencing, PCM limits; independently repeat native state/failure tests and actual pinned IDF compile; assess all failure paths | Microphone channel/quality, speaker, pop, clock and cancellation latency unverified |
| Audio Starter Windows tools | 9 | 24 host +20 package +6 distribution tests pass locally, including real pyserial PTY; hosted Windows packaging/build evidence and first-use physical flash still separate | COM/driver/board/cable and actual flash unverified |
| S31 firmware | 4.5 | #389 repairs verified state, session and cleanup failures; native main.c tests pass; final target compilation and fault-path coverage required | All hardware unverified |
| Display and touch | 6 | LVGL ownership/lock behavior improved; test allocation failures, cancellation and repeated arming; actual panel/touch geometry still required | Rotation, touch coordinates, visible output unverified |
| Camera | 4 | #389 adds bytesused/stride/pair validation and lifetime checks; target sensor formats, stop failure, repeated capture and allocation failure gates remain | Both sensor lots, preview quality and resource/latency measurements unverified |
| Audio | 7 | Desktop audio unit suites pass; local board clips exist; S31 close/cancel failure tests added; kit-to-Agent transport remains absent | Acoustics, codec contention and electrical mute unverified |
| Flash/update integrity | 6 | #388 fixes offsets; Audio Starter has stronger structural validation/staging; F10/F11 remain production gates | Interrupted flash, recovery and controller replacement unverified |
| Shared SDK architecture | 3 | Existing board-specific benches remain separate; implement shared capability/enrollment/media/event contracts without mixing incompatible drivers/toolchains | Cross-board pilot interoperability unverified |
| HomeServer adapters | 5 | Existing serial controller/desktop audio paths are real but different; implement source-bound kit gateway with existing Agent authority, permissions and cancellation | Real controller transport performance unverified |
| VP3 Cloud integration | 6 | Purchase/register/Builder tests pass 99/55 plus Store155/payment153; add credential/session lifecycle and genuine installation binding | Pairing physical kit to the purchased unit unverified |
| Tracky integration | 5 | Existing association projection 57 baseline checks, 100 after typed-flag and fleet-read repair; per-kit authenticated event ingestion/freshness/replay remains missing | Device disconnect/reconnect and multi-kit live evidence unverified |
| Agent integration | 2 | Existing canonical physical Agent handles desktop audio; kit input/output adapter, touch actions, permitted image turns and device display still missing | End-to-end speech/image/touch interaction unverified |
| Security | 4 | Local replay/input bounds and owner-isolation tests exist; F08 repaired; production identity, media permissions, signed updates and adversarial lifecycle still absent | Credential provisioning/storage and physical recovery unverified |
| Testing/distribution | 7 | Independent local host/core/actual-firmware-double tests; hosted final-revision evidence, reproducible S31 packages and genuine production lifecycle tests required | Full hardware checklist outstanding |

## Reproduction and evidence ledger

Run from the respective repository roots with isolated dependencies. Record
actual versions and failures, rather than replacing a failing check.

- Otro: `python -B tests/audio_starter_bench.py` — 24/24 pass after installing pinned pyserial/esptool.
- Otro: `python -B tests/audio_starter_package.py` — 20/20 pass, including the vendor runtime version check; no hardware writes.
- Otro: `python -B tests/audio_starter_distribution.py` — 6/6 pass.
- Otro #389: `python -m unittest discover -s tests/s31-screen-camera -v` — 35 pass locally, including real pyserial PTY against compiled actual main.c/core with hardware doubles.
- Otro #389: native `test_core.c` and `test_firmware.c` compiled with `-Wall -Wextra -Werror -fsanitize=address,undefined` — pass. Local LeakSanitizer cannot operate under executor ptrace, so local runs use `ASAN_OPTIONS=detect_leaks=0`; hosted sanitizer coverage is retained.
- Cloud: `php tests/hardware-builds-v1.php` — 55 SQLite checks pass.
- Cloud: `php tests/hardware-owned-v1.php` — 99 SQLite checks pass.
- Cloud: `php tests/hardware-tracky-v1.php` — 57 baseline; 100 after typed-flag and fleet-read repair, all pass on SQLite.
- Cloud: `php tests/hardware-store-v1.php` and `php tests/hardware-store-payments-v1.php` — 155/153 SQLite checks pass.
- Cloud: fleet-health PHP unit, Node contract and behavioral UI refresh/revocation/stale-response tests pass with the typed-boolean/read-authority repair.
- Audio Starter: independently checked original hosted run 46794420167; actual firmware, Windows/Linux host tests and standalone Windows packaging jobs all succeeded on unchanged SDK source.
- HomeServer migration upgrade, hardware adapter v0.20, Section 15 authority/receipts/silent-controller and room-device automation tests pass locally.
- Audio Starter native C controller/parser: **125 assertions pass** against pinned IDF cJSON `acc76239bee01d8e9c858ae2cab296704e52d916`, under ASan/UBSan with the stated local ptrace limitation.
- HomeServer desktop `device_audio_v030.py` and `device_audio_v040.py` pass with fake PortAudio devices; this is not kit microphone/speaker evidence.

Current merged S31 lifecycle evidence is recorded above. Hosted results for the
artifact-integrity and Cloud read-boundary repairs must be appended after observed. No new final-revision firmware compilation, Windows pass, production
deployment or release ZIP is inferred from local C compilation.

## Required end-to-end production acceptance

The authorized lifecycle is currently **blocked** for both SDKs at enrollment and
kit media transport. It was not run against real production devices. Implement
and test the actual backend/gateway path; hardware and external-provider doubles
may replace only the unavailable layers, clearly identified in the evidence.

1. Owner approves enrollment for one purchased unit. Device proves its enrollment verifier; atomically bind owner, unit, device, installation and credential generation. Expire/reject replayed codes and cross-owner claims.
2. Open a session with that credential, negotiate only supported/allowed capabilities, then stream actual test PCM/image bytes through the real transport/permission/Agent adapters. Correlate request, session and conversation IDs through the response back to the same device.
3. Run two identical kits concurrently. Revoke/rotate one credential; reject its old commands, media, events and reconnect while the other kit continues. Reset/replacement retains the first kit's history without inheriting another installation.
4. Cancel/disconnect at every lifecycle stage. Stop capture/playback/upload, reject late frames and expired queued commands, and reconnect without re-execution. Offline processing must not silently fall back to Cloud.
5. Deny/withdraw camera, microphone, upload or Agent permission, including during work. Verify every enforcement point and visible owner activity; logs contain no secrets or unnecessary media.
6. Ingest authenticated lifecycle events and confirm ingestion/receipt/observed times in Tracky. Duplicate, replay, stale/future session and delayed event tests must not revive an offline kit. A live HomeServer with an absent kit cannot mark that kit online.

## Dependency-ordered next builds

1. Complete bench repair and artifact verification. Keep protocol changes matched to host/firmware releases. Merge only final checked heads.
2. Implement CD1 strict cross-language contracts, kit-bound enrollment/credential/session/policy persistence and owner controls, preserving existing HomeServer/phone/extension credentials. No schema installation on ordinary reads/heartbeats.
3. Build one shared HomeServer kit gateway and software device harness using real authentication and storage. Start with a USB pilot transport behind an explicit local endpoint boundary; choose and measure the production media link before claiming live speech.
4. Implement production firmware identity/protected key storage and media framing per board. Reuse the canonical Agent/transcription/speech pipeline, with bounded buffers and source/session cancellation. Firmware update signing and generation fencing are separate gates.
5. Add authenticated per-kit Tracky telemetry and owner-visible Agent activity, then execute the lifecycle scenarios above on both SDKs with deterministic fault injection and hosted compatibility checks.
6. Assemble reproducible signed packages, preserve manifests/checksums/dependency locks and run physical pilot acceptance. Production deployment and irreversible hardware provisioning remain separate operations.

Transport assessment: raw 16kHz/16-bit mono PCM is 32,000 bytes/s in one direction.
115,200-baud 8N1 UART carries at most 11,520 bytes/s before framing; the current
bench link therefore cannot carry uncompressed live speech at that format.
A higher-rate USB/UART pilot or authenticated Wi-Fi transport must be separately
implemented and measured for both directions, media framing, backpressure,
disconnect/cancel and credential privacy. Do not silently export bench clips or
route serial-control replies as audio. This is an architectural assessment from
the configured wire format/rates, not a measured hardware throughput result.

## Physical hardware acceptance checklist

For each printed PCB revision, use matching firmware/manifest and record board,
unit, installation, firmware SHA, cables/power and operator/time separately.

- Verify target/image/offset/partition manifest; reject wrong board and altered files before I/O. Flash a fresh and a populated bench board without erasing unrelated NVS. Interrupt flashing and recover using the documented local procedure.
- Confirm boot, repeated reset, free heap/PSRAM, stack/watchdog behavior and safe idle. Observe power-on speaker behavior and power supply stability.
- Audio Starter: record a known spoken phrase; verify correct microphone channel and complete clip; listen to playback/tone; measure noise, levels, timeout/cancel and unplug/reconnect behavior under separate power.
- S31: verify display text, rotation and touch coordinates; repeated arm/cancel; both supported sensor variants and frame formats/strides; repeat preview/off and inject allocation/lock failures; confirm no old preview survives a successful clear.
- S31 audio: record/play/tone, simultaneous display load, microphone/speaker contention, cancel mid-read/write, codec failure and repeated operations; verify idle data-path shutdown and document that it is not a physical microphone supply disconnect.
- Production gate after implementation: pair two identical purchased units, verify identity/storage/rotation/revocation, one authorized voice/image/touch/display turn, policy withdrawal, offline recovery, real Tracky freshness and exact device attribution. Revoke one while the other operates.

Capture actual acoustic/visual observations independently. A success response,
RAM sample count or image descriptor does not establish a successful physical
sensor test. No full-system 10/10 is assigned while the listed gates are missing.
