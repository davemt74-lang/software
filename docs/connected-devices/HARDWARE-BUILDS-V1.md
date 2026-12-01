# Hardware Builds HB1

The owner opens Hardware Builds in the existing Agent Chat shell. Its own 3D canvas sits beside the conversation on desktop and above the conversation on narrow screens. The same transcript, composer, orb and Agent remain available. The workspace has one scroll area; it does not embed another scrolling application or create a second Agent.

## Delivered scope

- One versioned catalog supplies the renderer and server validation: two starter kits, interchangeable board/battery selections, speaker/display/camera options and three service preferences (kit + SDK, assisted SDK installation, custom SDK work). Product pricing, orders and released SDK binaries are separate later work.
- Account-owned builds have revision checks, retry-safe writes, archive/restore and JSON export. Unknown owner IDs and writable device identity/verified state are rejected. Participant contexts cannot inspect owner builds.
- Connections document plug type, cables, power requirements, connector/polarity checks, tooling and firmware work. Physical fit and port positions remain schematic. A raw LiPo with the S31 board requires an additional regulated 5 V power/charging module.
- Up to twelve additional components record dimensions, connector/specification notes and possible SDK changes. Their geometry and compatibility remain unverified.
- SDK install/update/rollback reports have stable request IDs, immutable history, reported version and configuration fingerprints. Failed updates preserve the previous reported version. Hardware changes clear the current installation claim while preserving history. Device-verified version remains unknown.
- Custom SDK requirements and HomeServer integration needs are saved with each build. “Discuss with Agent” stages a summary in the current composer and preserves the existing draft.

Catalog profiles initially mark VP3 board adapters as in development, with no version or installer artifact. The workspace cannot flash firmware, grant microphone/camera access, certify hardware or provision a device credential. Its record format is distinct from the proposed `vp3.device.v1` wire protocol.

## Integration and migration

Entry points: the canonical sidebar and the built-in card in Canvases, both opening `/chat.php?hardware_builds=1` with the selected Agent. Optional `hardware_build_id` selects an owner-checked saved record. The API is `/api/hardware-builds-v1.php`, authenticated owner session + CSRF + page binding; it never accepts a caller-supplied owner.

`setup.php` and Database Upgrade explicitly install `vp3_hardware_builds_v1` and `vp3_hardware_sdk_events_v1`. Reads and ordinary saves never perform DDL. Existing users and device systems are preserved. The setting `vp3_hardware_builds_enabled_v1=0` disables the new UI/API without dropping saved records. Restoring the setting reopens the stored builds.

The shared catalog is `assets/hardware-builds/catalog-v1.json`; bump its version when changing profiles. Browser and server use that same catalog. Production packaging verifies all required runtime, catalog, view and API files.

## HomeServer review

Reviewed Otro main `ed3249d111f36ea1d7a7b4a4a57535930b4f0983`:

- `app/services/hardware_adapters.py`: native `vp3-hw-v1` serial adapter, controller handshake/reconnect, normalized component state and events.
- `app/services/room_device_automation.py`: room/provider/device registry, driver registration, command validation and approval-bound execution. Current safe-control categories do not make arbitrary custom hardware executable.
- `app/services/device_rollout.py`: package staging, validation, approval, apply requests, reconciliation and hardware assessments. Package format `vp3-os-release-v1` targets the Windows HomeServer executable/installer; it is not an embedded board firmware format.

HB1 needs no HomeServer execution change. A later adapter must map the owner build to a native controller/device identity, preserve native credentials and approvals, and project observed status back through authenticated device/session contracts. Firmware packages need board/revision/profile binding, integrity/signature checks and recovery evidence. Use the existing native rollout/action mechanisms when applicable; do not send a Windows update package to an ESP32 or treat a cloud build preference as authorization to run physical commands.

## Evidence and limits

The production Upgrade fixture exercises both missing Hardware Builds tables, complete read-only readiness and upgrade POST without creating build or SDK event records. Readiness also fails closed with silent PDO errors. The full production Upgrade suite passes all 194 cases locally.

Initial base: software `857fc4eb3d89f001739e0102867b4c58c1801239`; integration base: `849af882a465eb29e15df34cd250b18325221d5c` (includes the Gmail capture Chat cards). Local checks: `php tests/hardware-builds-v1.php` (55 SQLite checks), `node tests/hardware-builds-browser-v1.mjs` (23 browser checks with the real Chat runtime, including 1440/768/360 px layouts). The existing Section 15 hardware workflow also checks MySQL and canonical navigation contracts, retaining the reviewed 26-workflow inventory. Browser setup invokes the installer through Bash; screenshots are required artifacts. The first hosted candidate exposed an unregistered extra workflow and a non-executable installer invocation; both are corrected without removing database or browser coverage. Final-head hosted MySQL and browser results remain required. Screenshot evidence is emitted under `artifacts/hardware-builds/`.

No physical hardware, SDK firmware or HomeServer gateway execution is certified by these checks. CD1 protocol/identity/pairing/simulator work and subsequent runtime phases remain planned. This is an additive build-planning and installation-record milestone brought forward from the Device Studio scope.

Baseline check note: `member-shell-v1320-contract.mjs` contains an obsolete primary-sidebar-order assertion and fails at the same assertion on unchanged base `857fc4eb3d89f001739e0102867b4c58c1801239`. The current canonical navigation, sidebar and header contracts pass. HB1 preserves their established primary order and inserts its feature-gated link after Canvases.
