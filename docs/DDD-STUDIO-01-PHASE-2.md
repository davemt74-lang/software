# Studio 01 · Phase 2 private storage qualification

The Revision 5 baseline is recorded in [Phase 1](DDD-STUDIO-01-PHASE-1.md). The frozen Phase 1 head is `85aa0da79c20cf146276f6afa41bbc82f5d5e785` on `codex/ddd-studio01-phase1-r5-frozen`. Both development checkouts use `codex/ddd-studio01-phase2-r5`. The HomeServer parent is `davemt74-lang/otro@6eb3c79d17b226d071efddd7f0ac52743dbbb001`.

## Owner experience

DDD still opens the same camera-free sample trial. The Phase 1 controls only change an in-memory draft. Phase 2 exercises a prepared owner edit directly against a disposable private HomeServer store. No production room endpoint, browser persistence, editor Save button or pairing change is part of this step.

## Contract

- `prepareStudio01(bytes)` verifies Studio 01, runs the Phase 1 replay, and compares its approved 20 cm move with the generated positions and obstacles. It returns the original R0 and edited R1. HomeServer stores the original 1,795,420 bytes with the complete bounded history.
- `studioLayout(reference, edit)` derives a fresh layout from the verified sample. All distances are integer micrometres. Store each object's ID, local and world transforms, surface, bounds, attachment, source and digital uncertainty. The six desk children inherit the translation and rotation exactly once. The chair is independent. Phase 2 limits desk translation to ±25 cm along X and yaw to 0° or 180°. The fixed internal route is a fixture. General collision and walking checks belong to the editor.
- The wire representation is UTF-8 `JSON.stringify(layout)` in the returned canonical order. The paired test verifies exact agreement with HomeServer. The owner identity, device, site, permission, parent and operation come from a separate trusted context. No scene or pairing record can supply a grant.
- `reviewStudioConflict` takes a verified reference, a callback that returns a current authorized snapshot and three candidates. The owner can compare approved, mine and synthetic scan values with their reported device, editor and time. Times never select the winner. `resolveStudioConflict` consumes an explicit decision per changed field. Unresolved or unchanged output cannot produce a save. HomeServer validates the parent, origins, scope, fields and the recomputed result again before publication.
- Keep candidates and review objects in memory. Invalidate on account change, logout, expiry, revocation, deletion or authority change. Never route private room fields to Tracky observation history, scene sync, diagnostic metadata, Chat, ordinary media, Agent Eyes or World. History controls in those products cannot enforce this isolation.

## Verification

Run `node tests/ddd-cloud-install-v1.mjs` with the normal browser prerequisites. For the paired release gate, in the HomeServer checkout run `python -B scripts/check_room_r7.py --cloud /path/to/software`. See `docs/ROOM-STORAGE-PHASE-2.md` there for recovery, privacy and capacity limits.

Phase 3 must repeat the exact R0 → R1 move through the editor on an independent copy with cameras denied and Tracky disabled. Compare canonical layout bytes and attachment IDs with this direct-storage test. Use fresh operation IDs, parents and receipts for the new copy. Never upgrade an in-memory draft to durable storage automatically.
