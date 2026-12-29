# Studio 01 · Room answers

Revision 5 Phase 7 adds an isolated recording viewer and a CLI-only roster check. Existing Chat, DDD, Main Feed, notifications and pairing keep their current entry points. No migration, new endpoint or worker is needed. The matching HomeServer branch contains the actual decision logic, protected Chromium display, storage rehearsal and recording generator.

## Try the offline recording

Open the generated `answers.html` in a browser. The recording uses fictional identities and the Studio 01 fixture. It contains no account access, camera, transcript, device controls or ability to grant permission.

- **Questions** presents 12 examples. Compare the two monitors in the original sample with the separate observation of a screen. The latter cannot establish an exact count. The displacement comes from the actual synthetic R0 and R1 coordinates. It describes the saved design only.
- **Role access** lets you choose OB1 or one of 28 specialists and inspect the outcome with Chat open or closed under a minimal grant, default denial or revocation before reply. Switching roles resets to denial. With Chat closed the permitted computation returns no private display. A fresh request is needed after reopening.
- **Shared task** shows how two specialists can disagree about a single event. Both candidate identities remain visible under one receipt. There is no vote, automatic correction or duplicate action.

Use the paired HomeServer `docs/ROOM-ANSWERS-PHASE-7.md` for generation. PHP CLI reads the actual DDD role names. Use Node 22+, Playwright and Chromium for the display check.

```sh
php tests/ddd-studio-roles-v1.php
node tests/ddd-studio-answers-v1.mjs /absolute/new-output/answers.html
```

The browser checks the recorded role outcomes and questions, seven viewport widths, the shared receipt, page hiding, stale clicks, markup-like text and three inconsistent recordings. The file uses inline assets and a restrictive content security policy. It is a replay of intentionally shareable synthetic data. Hiding the view clears the visible panel but cannot revoke a copy of the file.

The live protected display stays in the HomeServer trial. No owner data should enter this bundle. Production integration requires a trusted permission issuer, fresh physical source verification, real user testing and a separate release decision. No public or private VP3 World import is enabled here.
