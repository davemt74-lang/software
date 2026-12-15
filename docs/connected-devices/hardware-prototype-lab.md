# Hardware Prototype Lab

The lab is a private planning workspace for the account owner. It can be used before an order exists. A prototype does not provision a device, claim a serial, write an SDK report, reserve inventory or create a notification. The registered-device simulator and purchase checks remain separate.

## Install and open

1. Back up the Cloud site and database. Extract the full Cloud deployment ZIP at the site root.
2. Run **Admin → Database Upgrade**. The existing Hardware Builds installer adds `vp3_hardware_prototypes_v1` and `vp3_hardware_lab_records_v1`. No manual SQL, device pairing or provider configuration is needed.
3. Open **Agent Chat → Hardware Builds → Prototype Lab**. The Hardware Specialist dashboard also opens the lab and up to five recent active projects. The existing Hardware Builds setting and owner access rules apply.
4. Start with **Smart Welcome Mat**, or select **VP3 Audio Assistant** or **VP3 Camera Assistant** and press **New project**. On a narrow screen the selector is under **Projects**.

## First experiment

- Save the default mat. Choose **Simulate → Run scenario**. The nine samples cross the 60% threshold twice, including a held step, release, low battery, sensor fault, offline sample and recovery. Expect two visitor previews and one unavailable reading. Choose **Save test**.
- In **Design**, raise the trigger to 90% and change the controller cost from $17.00 to $19.25. Save a revision. In **History**, compare it with the earlier test. The estimate increases by $2.25. **Replay on this design** produces one event from the same readings. Save that test to keep both results.
- Use **Restore** to make an earlier design the latest revision. Existing test records stay attached to the design they exercised. **Make a copy** starts an independent draft. Archive and reopen from **History**.
- **Review** shows design checks, tradeoffs and suggestions tied to the current simulation. **Draft Agent review** appends the project name, components, estimates, findings and selected test summary to the current chat composer. Design notes and individual readings are omitted. Review the draft before sending.

## Scope of the model

Drag to rotate and tilt, use the arrow keys on the viewer, zoom with plus or minus and reset with Home. **Explode** separates modules. Select a component on the model or use the named buttons to inspect it. The drawing represents the design concept. Dimensions and placement are illustrative.

Costs are editable assumptions in US dollars. The controller input must match its supply. Each interface has an example connection count. The check compares module demand to the controller rail and total demand to the supply. Runtime divides example capacity in mAh by continuous modeled current in mA. This simplified model omits conversion losses, duty cycles, peaks, physical fit, real pin mappings and firmware support. A compatible result is a prompt for further validation.

Samples use normalized percentages. A reading at or above the trigger creates one event. A reading at least five points below the trigger rearms the model. An empty battery or failed controller, supply or sensor suppresses readings and preserves the prior latch. Offline events may still have a local response. They create no preview and do not replay on reconnect. A local output fault suppresses that response independently. No microphone, camera, real notifications or external services are used by virtual tests.

A test accepts up to 32 samples. Each owner can keep up to 200 projects including archived projects. Save edits and tests explicitly. After an interrupted save, retry the unchanged operation. On a revision conflict, copy unsaved edits or open the latest project before changing it.

## Verification

- `php tests/hardware-builds-v1.php` includes validation, model, access, retry, revision and history checks on SQLite or the configured MySQL test database.
- `php tests/hardware-builds-specialist-v1.php` covers dashboard links and private field boundaries.
- `node tests/hardware-builds-browser-v1.mjs` covers the editor, simulator, comparison, draft handoff and narrow layouts using isolated fixtures.
- `php tests/upgrade-database-connection.php` includes both missing-table cases.
