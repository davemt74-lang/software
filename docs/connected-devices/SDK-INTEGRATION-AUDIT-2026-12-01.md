# Audio Starter and Screen + Camera: integration audit

Review dates: 2026-12-01–2026-12-02, America/Phoenix. This is a living engineering audit;
the code repairs below are merged. Exact source, check and archive evidence is recorded below.

## Verdict and scope

**The two local benches do not implement authenticated production devices.**
Audio Starter has a substantial defensive local test/flash implementation. The
S31 bench had independently reproduced correctness and lifecycle defects; the
repair merged in Otro PR [#389](https://github.com/davemt74-lang/otro/pull/389).
Production kit enrollment, credentials, kit media transport, effective remote
sensor permissions and authenticated per-kit Tracky events remain missing.
Neither a compilation nor a HomeServer heartbeat closes those gaps.

Completed repairs: Cloud [#1039](https://github.com/davemt74-lang/software/pull/1039),
Otro [#388](https://github.com/davemt74-lang/otro/pull/388),
[#389](https://github.com/davemt74-lang/otro/pull/389),
[#390](https://github.com/davemt74-lang/otro/pull/390),
[#391](https://github.com/davemt74-lang/otro/pull/391),
[#392](https://github.com/davemt74-lang/otro/pull/392),
[#393](https://github.com/davemt74-lang/otro/pull/393) and
[#394](https://github.com/davemt74-lang/otro/pull/394) are merged. The recovered
Cloud commit was published with its exact source tree before further repairs.
The independent continuation also reproduced and fixed S31 startup allocation,
cancel-before-worker, native privacy typing and stale health-count defects.
The final continuation also qualifies cancellation before/during the host
handshake and fences stale STATUS responses against later cancellation writes.
The final Audio Starter Close review also reproduced three failures before a
host-only repair. #394 passed all 11 hosted jobs and independent extracted
Windows archive qualification before merge.

**The requested full-production software 10/10 is not achieved.** The local bench
repair gates are complete; authenticated enrollment, media transport, signing and
per-kit telemetry are missing software, not physical tests deferred to a kit.
The scores below retain those gaps. A full-system 10/10 or customer-shipping claim
would contradict the code. The original audit workflow requires larger missing
features to be recorded in dependency order, separately from verified repairs.

This audit does not approve shipping customer kits. Local pilot testing can
proceed only with the matching reviewed bench firmware/tools and the physical
checklist below. Software readiness and physical acceptance have separate gates.
No physical device, microphone, camera, live VP3 account or production database was exercised.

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

The two starter benches each connect only to their own USB diagnostic host.
Audio clips and S31 previews remain on the board. Neither path enters this
existing production graph:

```mermaid
flowchart TD
  A["Legacy vp3-hw-v1 controller"] --> B["HomeServer hardware adapter"]
  B --> C["Canonical physical Agent"]
  D["Computer audio via PortAudio"] <--> C
  B --> E["HomeServer observations"]
  E --> F["Authenticated Cloud Tracky mirror"]
  G["Verified purchase records"] --> H["My hardware and Builder"]
  F -->|"Owner-selected source association"| H
```

The required production topology is still an implementation plan:

```mermaid
flowchart TD
  A["Purchased unit"] --> B["Owner-approved enrollment"]
  B --> C["Credential and session binding"]
  D["Current sensor and upload policy"] --> E["HomeServer kit gateway"]
  C --> E
  F["Authenticated kit transport"] <--> E
  E <--> G["Existing canonical Agent"]
  E --> H["Authenticated per-kit events"]
  H --> I["Cloud installation and Tracky"]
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
| Updates → trusted firmware | Manifest/file/image integrity; no production signing root | Structural image/partition checks, reviewed digest, private staging and source-bound package | Trusted signing key, signed exact board/version/artifact manifest, anti-downgrade/recovery and secure-storage provisioning model |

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
| F08 | High privacy / validation | Cloud fleet normalizer used PHP !empty on diagnostic/recovery/visibility flags; string "false" became true | Fixed/merged in Cloud #1039; requires JSON booleans and adds 28 negative cases to the actual mirror/projection suite |
| F09 | Production release blocker | Neither bench has owner-bound credentials, production kit media transport or per-kit authenticated telemetry | Missing implementation; do not score as integrated from manual records or legacy HomeServer tests |
| F10 | Production release blocker | Neither firmware distribution establishes a production signing/provisioning trust root | Define signing/storage/generation policy; implement verified artifact and rollback path; no secure-boot/flash-encryption hardware provisioning is asserted |
| F11 | High distribution | S31 prebuilt verifier accepted image magic plus resealable hashes, and flashed original paths after checking them | Fixed/merged in Otro #390; structural chip/application/partition validation, reviewed digest and private staging; 11 hosted jobs passed |
| F12 | Medium reproducibility | Actual S31 app descriptor reported version 1 while the bench claimed 0.2.0; transitive components were unlocked | #389 binds compiled PROJECT_VER to S31_VERSION; #391 commits the exact dependency lock and builds source-bound packages with actual config, vendor notices and pinned S31 esptool 5.6.0 |
| F13 | High privacy/freshness | Main fleet-health API returned raw stored snapshots without current owner/plugin/native-session/freshness guards and attempted DDL on GET | Fixed/merged in Cloud #1039; owner/session fences, read-time qualification, read-only queries and clearing denied/failed browser results; late responses cannot overwrite new authority |
| F14 | High startup reliability | S31 screen_init passed a null failed LVGL label allocation to lv_label_set_text; the compiled pre-fix regression aborted | Fixed/merged in #391; missing screen and both label failures tested against actual main.c under ASan/UBSan |
| F15 | High privacy / cancellation | CANCEL accepted before the queued audio/camera worker started still allowed codec opening or video STREAMON | Fixed/merged in #391; compiled tests require zero codec opens, captures, reads and writes when cancellation wins before worker execution |
| F16 | High privacy / evidence | Native adapter and driver hook converted physical_disconnect: "false" to true; malformed state could partially become trusted observation | Fixed/merged in #392; shared strict boolean validation, unknown microphone power preserved, complete frame validated before application; 48 malformed-boolean subcases |
| F17 | High privacy / wire validity | Missing declared privacy-switch state left microphone readiness enabled; actual serial reader accepted duplicate fields and NaN/Infinity | Fixed/merged in #392; unavailable declared privacy state blocks microphone readiness; duplicate, malformed and non-JSON wire values rejected before application |
| F18 | Medium evidence / privacy | Read-time stale-device qualification retained cached healthy site/count claims; withdrawn diagnostics retained health counts | Fixed/merged in Cloud #1039; site status and all visible counts are recomputed from qualified, privacy-filtered rows; real database regressions reproduce and verify both cases |
| F19 | High privacy / cancellation | S31 host Cancel before/during HELLO or before GUI port opening could be lost, allowing the pending media command to dispatch | Fixed/merged in Otro #393; intent remains latched, compatible handshake precedes one CANCEL, later media/direct mutations are rejected, uncertain writes never retry |
| F20 | High reconciliation / evidence | STATUS started before a later partial CANCEL write could clear uncertainty and roll the command sequence backward | Fixed/merged in Otro #393; mutation revision is captured at dispatch and reconciled under the write lock only when unchanged; historical cancellation receipts remain historical evidence |
| F21 | High privacy / queued media | Audio Starter GUI Close only set a Tk flag; `tools/audio-starter/bench.py` (`close`, `BenchWorker.execute`) and `bench_protocol.py` (`BenchSession.command`) could still open a queued port or write prepared media before the later shutdown job | Fixed/merged in Otro #394 after three reproduced failures; Close is latched immediately, port opening and media dispatch are fenced, single-worker cancellation/terminal cleanup and shutdown intent under queue pressure are preserved; all 11 hosted jobs and independent Windows archive qualification pass |

## Scores and evidence-based completion gates

Scores measure current software against the complete requested section, including
missing integration. They are engineering estimates, not a certification. A
passing focused regression suite does not assign that entire section 10/10.
Pending hosted/physical results are not counted as passes.

| Section | Initial /10 | Current software score /10 | Evidence and remaining software gate | Physical acceptance |
|---|---:|---:|---|---|
| Audio Starter firmware | 8.5 | 10, local bench scope | Actual pinned ESP32 build; 125 controller/parser assertions and 41 strict cross-language envelopes; bounded local record/play/tone, session fences, clear/cancel | Microphone channel/quality, speaker, clocks and cancellation latency unverified |
| Audio Starter Windows tools | 9 | 10, local bench scope | 29 host +20 package +6 distribution tests; Close-before-port/queued/prepared media and active cleanup covered; current Windows frozen executable/GUI checks pass; all 214 indexed release files, images and source content independently verified | Real Windows driver/COM/PCB/cable/flash experience unverified |
| Screen + Camera firmware | 4.5 | 10, local bench scope | Actual S31 IDF 6.1.1 compile; 67 local Python tests, hosted Windows/Linux checks and sanitizer-tested actual initialization/operation paths; v0.3.1 host/firmware match; host cancellation remains latched before dispatch | All board functions and electrical behavior unverified |
| Display and touch | 6 | 10, implemented local test scope | Safe screen/label allocation and LVGL ownership; explicit touch arm/cancel; compiled actual-code failure checks. This tests local display/touch diagnostics, not a new production device UI | Real GT1151 coordinates, rotation, visible output and responsiveness unverified |
| Camera | 4 | 10, local still-preview scope | Bounds/stride/pixel-pair checks, retained ownership on cleanup failure, explicit capture, cancel-before-worker rejection and actual target compilation | Both sensor lots, preview image quality, vendor-call bounds and repeated hardware operation unverified |
| Audio | 7 | 10, local RAM bench scope | Audio Starter and S31 local recording/play/tone with bounded formats, failure cleanup and cancellation; desktop audio tests are separately identified | Acoustics, mute behavior, codec contention and vendor-call latency unverified |
| Flashing and firmware updates | 6 | 8 | Local integrity/staging gates complete; exact board/offset/partition/image checks and extracted packages verified. Production signing, anti-downgrade and protected provisioning/rollback remain missing | Interrupted flash, recovery and controller replacement unverified |
| Shared SDK architecture | 3 | 3 | Board-specific benches are sound independent tools; shared production capability, enrollment, media, session and event contracts remain unimplemented | Future cross-board pilot required |
| HomeServer adapters | 5 | 6 | Existing serial/desktop audio authority retained; malformed privacy/wire cases fixed and hosted cross-platform tests pass. No starter-kit PCM/image gateway exists | Real kit transport performance unverified |
| VP3 Cloud integration | 6 | 7 | Purchase units, owner records and source associations verified; current owner/plugin/source read guards repaired. Purchased-kit credential/enrollment/session lifecycle missing | Physical unit-to-installation acceptance unverified |
| Tracky integration | 5 | 6 | 102 real projection/read checks, native MySQL and browser gate; stale/withdrawn health counts repaired. No authenticated per-kit reporter exists | Live two-kit disconnect/reconnect and attribution unverified |
| Agent integration | 2 | 2 | Canonical desktop Agent exists and remains authoritative; kit voice/image/touch/display input/output adapters are missing | Real end-to-end interaction unverified |
| Security | 4 | 5 | Verified local replay, typed privacy, owner isolation, read-revocation and firmware-integrity fixes. Device credentials, protected keys, effective production sensor policy and signed firmware remain missing | Key provisioning/storage and physical recovery unverified |
| Testing and distribution | 7 | 8 | Both actual board builds, exact-revision hosted checks, native sanitizer/wire tests and independently verified packages. Genuine production lifecycle coverage is blocked by missing implementations | Physical acceptance entirely outstanding |

A 10 in a named **local bench scope** means its software acceptance gates below
passed; it does not promote that bench to a production implementation. The full
requested integration sections retain scores below 10. Physical observations
are excluded from software scores and remain unverified throughout.

## Reproduction and evidence ledger

Run from the respective repository roots with isolated dependencies. Record
actual versions and failures, rather than replacing a failing check.

- Otro: `python -B tests/audio_starter_bench.py` — 24/24 at the initial review; **29/29** after the Audio Starter Close repair, with pinned pyserial 3.5/esptool 4.8.1.
- Otro: `python -B tests/audio_starter_package.py` — 20/20 pass, including the vendor runtime version check; no hardware writes.
- Otro: `python -B tests/audio_starter_distribution.py` — 6/6 pass.
- Otro #389: `python -m unittest discover -s tests/s31-screen-camera -v` — 35 pass locally, including real pyserial PTY against compiled actual main.c/core with hardware doubles.
- Otro #389: native `test_core.c` and `test_firmware.c` compiled with `-Wall -Wextra -Werror -fsanitize=address,undefined` — pass. Local LeakSanitizer cannot operate under executor ptrace, so local runs use `ASAN_OPTIONS=detect_leaks=0`; hosted sanitizer coverage is retained.
- Otro #393: the same full Python discovery command passes **67/67** on final head `e412f87bc5f8830ec08bb095b2920dc0b9142084`; seven handshake/cancellation regressions and the real pyserial/PTY-to-compiled-firmware test are included. Both actual C harnesses pass again under ASan/UBSan with the documented local leak-check limitation. Pinned esptool 5.6.0 independently exposes S31 chip ID 32.
- Otro #394: final head `87b2d3518d571ce665babab4d2f596b442db4332` passes 29 host, 20 package and six distribution tests, both safe CLI entrypoints and the retained CI policy check locally. The actual C controller rerun passes 125 assertions; 41 C-generated messages pass strict validation in the repaired Python host. Retained S31 discovery still passes all 67 tests. Three Close regressions failed before correction; the final suite adds five cases covering pre-open/queued/prepared Close, active cancellation cleanup and full request queues.
- Cloud: `php tests/hardware-builds-v1.php` — 55 SQLite checks pass.
- Cloud: `php tests/hardware-owned-v1.php` — 99 SQLite checks pass.
- Cloud: `php tests/hardware-tracky-v1.php` — 57 baseline; 102 after typed-flag, fleet-read and qualified-count repair, all pass on SQLite.
- Cloud: `php tests/hardware-store-v1.php` and `php tests/hardware-store-payments-v1.php` — 155/153 SQLite checks pass.
- Cloud: fleet-health PHP unit, Node contract and behavioral UI refresh/revocation/stale-response tests pass with the typed-boolean/read-authority repair.
- Audio Starter: independently checked original hosted run 46794420167; actual firmware, Windows/Linux host tests and standalone Windows packaging jobs all succeeded on unchanged SDK source.
- HomeServer migration upgrade, hardware adapter v0.20, Section 15 authority/receipts/silent-controller and room-device automation tests pass locally.
- Audio Starter native C controller/parser: **125 assertions pass** against pinned IDF cJSON `acc76239bee01d8e9c858ae2cab296704e52d916`, under ASan/UBSan with the stated local ptrace limitation.
- HomeServer desktop `device_audio_v030.py` and `device_audio_v040.py` pass with fake PortAudio devices; this is not kit microphone/speaker evidence.

Current merged S31 lifecycle evidence is recorded above. Hosted results for the
artifact-integrity, continuation and Cloud read-boundary repairs are recorded in the release ledger below. Actual final-revision firmware compilation, Windows checks and release ZIP verification are independently recorded below; no deployment or physical acceptance is inferred.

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

1. **Completed:** bench repair, matched host/firmware versions and artifact verification; all cited repair PRs are merged. Keep those regression gates in subsequent builds.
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

## Verified continuation and release ledger

| Change | Final checked head | Merge | Observed qualification |
|---|---|---|---|
| Cloud #1039 | `aef046096dcf16a91982697413cdcdf23dc3f846` | `24d4b9065ed569c9a751ba5bf3307b586fececba` | 16 workflows; 49 successful checks and 9 existing conditional scope skips; no failed/pending head checks |
| Otro #390 | `68bb4cf4779879f33f7ffdaf4506b1479688b2a4` | `626a8eb96fe10c74b0f2ddc0447dbe423a40d48c` | 6 workflows, 11 successful jobs; all 12 changed files independently matched |
| Otro #391 | `fd3d3c0c9fe34a7e4850dfd56b8bc07378869627` | `ac675b546d17a6f88abc2d988fe46fd4504b8c6b` | 6 workflows, 11 successful jobs including actual S31 compile, Windows/Linux checks and complete package generation/verification |
| Otro #392 | `afa97e916d616e1fd9f23298b33242638ae9ae2f` | `3dac99b68907831284b790da402b74a1026f3241` | 8 workflows, 13 successful jobs including both OS hardware/authority checks and the real native privacy regression |
| Otro #393 | `e412f87bc5f8830ec08bb095b2920dc0b9142084` | `6dd0713a96634d691275dc4add68238c9f1c980a` | 5 workflows, 10 successful jobs; actual S31 compilation/package, Windows/Linux protocol checks, Core, release acceptance, data continuity and Knowledge compatibility; no failed or pending jobs |
| Otro #394 | `87b2d3518d571ce665babab4d2f596b442db4332` | `1ae9eee48a2102395ce3c1536eeadcf8062cd369` | 5 workflows, 11 successful jobs; actual pinned ESP32 firmware, Windows/Linux host checks, standalone Windows executables and GUI smoke tests, package round trip, retained Core/release/data/Knowledge checks; independent archive qualification before merge |

The saved Cloud commit `2e063143344c075ac1b1eba6f9544fb4d236a248` was first
published as `322a6b9cec31c8f93413fde8444fea16dc1a0ebc`, preserving exact tree
`ef53592ab39dab632dee91fc2dd7dbed8012df64`. The later qualified-count correction
then produced the final checked Cloud head above.

Merged Cloud tree `45a1e3a144621368481151c723a6b552bde0557c` also preserves the
concurrent Profile/Operator release. Its exact tree was independently reconstructed
from GitHub and verified before rerunning 102 Tracky, 99 owned-hardware and UI
revocation checks. The combined native tree
`1102cf7d03ecb712caa64079e6c066d2c9f2d6c6` was locally qualified with both #391
and #392 before merge, then matched to the actual merged Git tree. Its combined
60 S31 tests, native privacy/authority/audio tests and retained migration check
pass. No unrelated source changes were discarded.

The #393 merged snapshot `6dd0713a96634d691275dc4add68238c9f1c980a` has tree
`5ab951d50b3aedec9f19d1fc782971f29a87505d`, identical to the #393 hosted test
merge and verified package source tree. Its S31 source paths match the locally
tested PR head exactly. Every archived source file and all five distributed
host-tool files were independently compared with that reviewed head. The
67-test run supersedes the earlier 60-test continuation count. Firmware version
remains v0.3.1; this last repair changes the host, not firmware behavior.

Final native main `1ae9eee48a2102395ce3c1536eeadcf8062cd369` has tree
`451ca04a152d0f08416f2706945c6a45e3efd7fe`, identical to the tested #394 head
and its Audio Starter package's recorded source tree. The four changed Audio
Starter paths match the tested head, and all S31 source/build/test paths remain
identical to the qualified #393 release. This final repair adds no firmware or
production device enrollment/media behavior. Its package verification below
distinguishes Windows checkout line endings from canonical Git blob bytes.

Cloud conditional skips are the unchanged path gates `ordered-status-mysql`,
`connection-mysql`, `transfer-mysql`, `transfer-browser`, `image-chat`,
`chat-history-native`, `chat-history-progress-browser`, `meeting-browser` and
`meeting-presence`. Their existing scope outputs were false. Hardware native
MySQL/browser tests and current authority checks ran successfully. The reviewed
26-workflow inventory remains intact; no failing gate was removed or weakened.

Primary hosted evidence: [Cloud hardware gate](https://github.com/davemt74-lang/software/actions/runs/46827081343),
[Cloud final head checks](https://github.com/davemt74-lang/software/pull/1039/checks),
[S31 final compile/package](https://github.com/davemt74-lang/otro/actions/runs/46828762454),
[S31 final host-cancellation compile/package](https://github.com/davemt74-lang/otro/actions/runs/46832958653),
[native privacy core](https://github.com/davemt74-lang/otro/actions/runs/46828167064),
[unchanged Audio Starter build/package](https://github.com/davemt74-lang/otro/actions/runs/46794420167).
[Final Audio Starter Close build/package](https://github.com/davemt74-lang/otro/actions/runs/46904798978)
qualifies the replacement Windows archive and the repaired host.
Merged-main requalification runs separately; its observed results and source-bound
artifacts govern any subsequent release. No live deployment was performed.

## Independently verified release archives

| Package | Source / scope | Exact bytes | SHA256 |
|---|---|---:|---|
| Original Audio Starter Windows inner ZIP | `4d4698398357b2724876d792bf6a74ebdbdb6f62`; 214 indexed files; superseded by #394 | 39753093 | `b1a86f7350dae88479785382c01d7c2f3b04d90e3b891122e5d9036ca13eca50` |
| Audio Starter outer Actions artifact | Artifact `15563222354`; original vendor/build evidence | 39694879 | `9ee728ccceb8b5ae3ac842c550a7a19aa08b111f6288f0504507979b1af621b8` |
| S31 v0.3.1 complete bench inner ZIP | PR-qualified test merge `44560005e1582a931dca5a26c8cd4c51add0b46b`, tree `48fb135fdc5c507810a94b0ebbae78ae1cfa9391`; 133 total files | 799149 | `18caaf23b8ca1ce64b01cd88fcb18dc0367ba02ca8ca54479253e2e7535ae4da` |
| S31 outer Actions artifact | Artifact `15579417948`; same PR-qualified package | 683110 | `c8d40220f03ec3b77b3da95456ca3779c8146e00d7410e9fb9cca2237490852f` |
| S31 v0.3.1 final host-cancellation inner ZIP | #393 test merge `04981999bb3ab1f0016e955d992ed863b73bd61c`, tree `5ab951d50b3aedec9f19d1fc782971f29a87505d`; 134 total files; supersedes the earlier S31 package | 802438 | `45dde8cce919dd5665698fe7d71cbd2ec741a7dbac0a58c16660763c61aac58a` |
| S31 final host-cancellation outer Actions artifact | Artifact `15581280932`; run `46832958653` | 685715 | `4020c74152c235c9269ef21c86a4b22d5da92f339c615f5f4f3f7d7d5e2f53d0` |
| Audio Starter final Close-repair Windows inner ZIP | #394 head `87b2d3518d571ce665babab4d2f596b442db4332`, tree `451ca04a152d0f08416f2706945c6a45e3efd7fe`; 214 indexed files | 39755717 | `6451817575d840bbe8f5abc9c1cf85e3ad8ecd16353276bb2b64cbac99940eda` |
| Audio Starter final Close-repair outer Actions artifact | Artifact `15615984759`; run `46904798978` | 39697655 | `7cd99a1c1c8bab4776bb1691ae6ed1c1fd0a3b93f2fbfff20e5e582e920de619` |

The listed outer ZIPs were checked against GitHub artifact size/digest, CRC-tested and
safely extracted; the inner ZIPs were CRC-tested and extracted again. The actual
package verifiers checked every indexed file, source identity, board/version,
ESP image/partition structure and fixed offsets. Audio Starter contains its
Windows tools; S31 contains matching Python tools and pinned pyserial 3.5 /
esptool 5.6.0 requirements, source, notices and build/config/dependency evidence.
The S31 index and extracted archive were checked without device I/O. The
production signing trust root remains absent; hashes are integrity evidence.

The final #393 package was independently checked again: outer size/digest, both
ZIP CRCs and safe extraction, complete package inventory, actual image/partition
validation and source/tool byte comparisons all pass. Its reviewed firmware
manifest SHA256 is
`51e82a62afb03f27f28f86e65eb917f74a428d4c3b88fb00ce4ddcbe01e37e51`.
The original Audio Starter artifact is retained as historical evidence and is
superseded by the #394 Windows package. No physical flash or sensor operation
was performed during archive qualification.

The #394 Audio Starter outer and inner ZIPs passed CRC/safe extraction and exact
outer size/digest checks. The actual package validator verified all 214 indexed
files, the complete checksum list, ESP32 image/checksum/application/partition
structure and all three flash offsets. Its manifest SHA256 is
`47b1a20f485552cdbf8f35a120d23b9b94efcfed47a03ebd645c3b3d1ef33d37`.
Firmware and Windows build receipts both bind the exact head, tree and run.
All 37 tracked source files match the reviewed Git blobs after CRLF-to-LF
normalization: the Windows checkout copied CRLF text into the package. Every
distributed host-tool file matches its archived source bytes exactly. This is
source-content equivalence under Windows newline conversion, not an assertion
that CRLF source bytes equal the canonical LF Git blobs. The frozen executables,
Tk GUI startup and extracted flasher/vendor runtime were exercised on Windows
by the qualified job; local verification did not execute Windows binaries.

## Transport decision and production build gates

| Option | Code/throughput finding | Decision |
|---|---|---|
| Current 115200-baud USB/UART bench | 11520 bytes/s theoretical per direction versus 32000 bytes/s for raw 16kHz/16-bit mono, before framing; neither bench exports PCM | Keep for local diagnostics; it is not a production speech link |
| Faster framed USB/UART pilot | 460800-baud 8N1 has 46080 bytes/s theoretical per direction, before framing, buffering and scheduling; actual full-duplex performance is unmeasured | First gateway pilot candidate with authenticated session framing, bounded buffers/backpressure and cancellation; measure before enabling live speech |
| Wi-Fi with authenticated TLS transport | Feasible proposed production architecture; enrollment, trust bootstrap, reconnect, permissions, memory budgets and firmware implementation remain absent | Prefer HTTPS control/enrollment first; evaluate a separate bounded binary media channel after the credential/session foundation |
| Native USB audio / other radios | Board/toolchain capabilities differ; there is no common implemented path in either SDK | Do not silently substitute these for a tested transport or mix incompatible board drivers |

The production order is explicit: strict shared contracts and purchase-bound
credential/session/policy storage; actual enrollment/revocation/rotation; one
HomeServer gateway; board-specific credential/media framing; canonical Agent
input/output; authenticated per-kit events; signed update/recovery qualification.
A real backend/device harness must exercise actual storage and adapters with
hardware/provider doubles only at unavailable external layers. An interface
mock or a heartbeat does not satisfy these gates. The six end-to-end scenarios
and physical checklist above remain the acceptance contract.
