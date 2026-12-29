# Studio 01 · Local reconstruction review

The Phase 4 comparison uses the same Studio 01 room as the Phase 3 editor. It runs from the matching HomeServer laboratory checkout. See `docs/ROOM-RECONSTRUCTION-PHASE-4.md` there for the worker requirements and scoring protocol. The viewer assets in this repository are included by hash in a standalone HTML file. No new route, camera request, chat dependency, service worker or upload is required.

Open the generated **review.html** locally. Start with **B2** and **VP3 + Unsplat**. Compare the original layout, the moved furniture and the obscured screen. Switch to **B1** to see what changes when the exact camera poses are supplied. **Inspect results** compares the methods. The image pair illustrates one reserved direction. The minimum overlap and verdict use all scored directions. A passing layout can appear within a failed group.

The display compares a synthetic reference with a fitted overlay. The accepted room stays in the Phase 3 editor. **Keep reference**, **Accept preview** and **Request another view** affect this window only. Accept requires a passed trial and an improvement eligible for review. A tie keeps the simpler method. No action writes a baseline, contacts a device or issues an owner permission. Close the file to discard the selection.

## Verification

From the Cloud checkout with Node, Playwright and Chromium available, run both commands.

```sh
node tests/ddd-studio-review-v1.mjs
node tests/ddd-studio-review-v1.mjs /absolute/path/to/review.html
```

The first test covers example outcomes including unavailable evidence, unsafe image sources, a failed comparison and an eligible preview. The second exercises all 18 actual selections offline, including touch and narrow screens. Set `PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH` if Chromium lives outside Playwright's cache.

## Compatibility

Keep the matching HomeServer editor asset manifest. It pins the editor script that distinguishes a protected receipt from local storage. An interrupted or pending protected write cannot produce a successful save indication. The ordinary local editor still uses the existing single-member rehearsal. No change to pairing, Agent Eyes ingestion, Tracky storage, World publication or production activation is included.
