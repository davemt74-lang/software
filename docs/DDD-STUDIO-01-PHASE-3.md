# Studio 01 · Phase 3 room editor

In DDD, choose **Studio 01** beside **Pose Studio**, then **Edit room**. Use HTTPS or localhost to verify the [original sample](DDD-STUDIO-01-PHASE-1.md). Leave the camera denied and Tracky off. **Map room** and **Track motion** remain separate.

The **Preview** badge means the draft lives in this window. Closing, reloading or changing accounts loses it. **Save GLB** downloads room geometry and materials only. It does not save a private revision or clear the undo history.

## Check the 20 cm move

1. If you moved the desk in the trial, choose **Reset trial** before editing. Otherwise the displayed draft carries over.
2. In **Arrange**, select **Work desk** and press **→** once at **20 cm**. Alternatively, choose **Review 20 cm suggestion** and **Apply to draft**.
3. Check each X reading in metres. Try **Undo** and **Redo**.

| Object | Original X | After move X |
| --- | ---: | ---: |
| Work desk | 0.323 | 0.523 |
| Left monitor | −0.063 | 0.137 |
| Right monitor | 0.622 | 0.822 |
| Desk chair | 0.174 | 0.174 |

The screens stay 0.685 m apart. Drawers, keyboard and mouse, task light and desktop plant also follow the desk. Try turning the chair left 90° here. Its corner would cross the desk during the turn, so the chair should stay put.

## Controls

- Click or tap an object, or choose it in **Selected object**. Drag empty space to orbit. Scroll or pinch to zoom. On a phone, scroll the inspector for more controls. Rotate to portrait for the full avatar toolbar.
- Focus the canvas and use arrow keys to walk, or choose **Move avatar** and tap the floor. **Reset view** restores the camera. **Recenter avatar** restores X 0.520 m, Z 1.390 m, yaw 7°. Outside form fields, Ctrl+Z or Command+Z undoes an edit. Add Shift to redo.
- **Show route** marks the protected aisle. **Hide** affects visibility only. Hidden furniture still blocks movement and stays in exports. The entrance stays closed. Placement uses six footprints and a 5.88 × 4.38 m boundary. Only the sample sofa has a 15 mm allowance on the west side.
- In **Details**, apply names and notes before switching items. Locking an attached screen locks movement of the desk group. Support confirmation keeps the original attachment. **Zones** uses centimetres. Adjust overlapping zones until the warning clears. These labels cannot trigger devices.

## Files and limits

Export the moved desk, undo the move and use **Files → Import room GLB** to review `Studio-01-room.glb`. A malformed file should leave the draft intact. Only the pinned 21-object geometry and materials are supported, up to 512 KiB. The original texture belongs to the avatar. Exports omit the avatar, animation, images, custom names, notes, locks and zones. Use the original viewer for pose export.

Inventory JSON is limited to 64 KiB, the current room's known IDs and supports, and 16 floor zones. Only labels and floor zones transfer. Imported approvals or skills grant no access. The preview has no live Canvas link, physical observations or World effects. Undo to free space at 64 pending field changes.

For private revisions use only the paired local HomeServer launcher `scripts/studio01_editor.py`. Follow `docs/ROOM-EDITOR-PHASE-3.md` in the HomeServer checkout for setup, receipts and recovery. Compare the same move on a fresh copy with [Phase 2](DDD-STUDIO-01-PHASE-2.md). Creating the copy and saving its changes are separate steps.

## Regression checks

Use Node 22 or later and the DDD Playwright setup from Phase 1. The viewport test needs Chromium with WebGL2 available and also exercises CPU fallback. Phone checks emulate touch in Chromium.

```sh
node --test tests/ddd-studio-{motion,edits,roomfile}-v1.mjs
node tests/ddd-studio-viewport-v1.mjs
node tests/ddd-studio-editor-v1.mjs
node tests/ddd-studio-browser-v1.mjs
```
