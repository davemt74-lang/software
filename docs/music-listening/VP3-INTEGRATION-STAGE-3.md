# Stage 3 · Seller continuity and private fulfillment

The isolated test environment uses simulated payments. Keep public offers, production signing, checkout and the public Windows download disabled. No listener has to renew an owned file. Preserve the last working reader, original owner files and independent recovery materials before changing versions.

## Prepare the two storefronts

1. Stop writers for a consistent backup. Keep the site database, Builder vault, register, frozen media, issuer settings and origins together. Use a single writable register. On an existing Stoneward installation, follow `docs/VP3-SELLER-MOVE.md` **before opening the upgraded Builder or changing the installation path**. Compare the seller, operator, draft inventory, orders, numbered positions and a prior delivery after a move. Reverse the assignment if any differ. Revert code only against a consistent data set that still contains the latest fulfilled units.
2. Follow [Private distribution](VP3-DISTRIBUTION-PHASE-4.md). Use the same reviewed VP3 worker revision for both hosts, with `VP3_BUILDER_WORKER` and `VP3_DISPATCH_WORKER` pointing to the real entry files outside **both** document roots. Keep their dependencies with them. Give the trusted worker read access to the selected private inputs and write access to the private job volume. Keep unrelated users, public routes and client filenames out of these locations. Use separate site names, scopes and operator allowlists. This rehearsal assumes local private storage and trusted PHP processes on a single host.
3. Test using the actual PHP service account. Check PHP 8.4, fileinfo, PDO SQLite, subprocess support, Node 24 and FFmpeg with libmp3lame. Confirm free space for a full album and simultaneous copies, atomic rename, hard links and private cleanup. `VP3_WORKER_TIMEOUT_SECONDS` accepts 5–180 seconds, defaults to 180 and leaves at least three seconds under a configured PHP limit. A configured PHP limit under ten seconds fails the check. Readiness probes have a ten-second ceiling. Confirm server and proxy timeouts independently.
4. Builder tests a silent encode and decode. The order desk checks the retained dispatch digest, signed edition and authenticated profile. These checks sample availability. If the issuer stops, preserve the reservation or pending unit. Restore the original inputs and retry that operation. Check for one payment event, one entitlement and one personal file before proceeding. Do not recreate stock as a repair. An already downloaded personal file stays playable offline.

## Verify the artist and buyer flows

- Import a release that uses a song twice. Compare the saved sequence and cue edits before building. Re-import a changed source and review it again. Confirm that the frozen edition retains distinct positions.
- When a catalog switches to hosted playback, the publisher can reconfirm distribution rights for an eligible, previously frozen edition. The desk checks the retained original, source receipt, current account, hosting evidence and exact new request. Cancel to inspect existing orders. A stream never becomes an approved master. Editions frozen without that receipt remain retrievable. If their original source no longer resolves, obtain the authorized originals and freeze a new edition before creating further stock.
- Rehearse a digital gift and a physical handoff. Retain the order, position and unit IDs. Follow the [returned-card procedure](VP3-DISTRIBUTION-PHASE-4.md#replace-a-returned-usb-or-qr-card) for damaged standard USB and QR items. Recipient identity and custody need independent confirmation. Stop on missing retained bytes or uncertain proof. Sealed collector kits stay in exception handling. A replaced insert cannot erase media already downloaded by the owner.

## Preserve one Windows reader

From the parent of the two checkouts, run the following with disposable **public test history** and a fresh private destination outside both sites.

```sh
python3 -B software/tools/vp3-reader/stage.py stoneward "$QA_PUBLIC" "$PRIVATE_DIR"
python3 -B software/tests/vp3-reader-release.py stoneward "$PRIVATE_DIR/VP3-Reader-Windows-x64.zip" "$REVIEWED_TEST_SHA256"
```

Compare the SHA-256 independently before testing. Keep one verified archive for the pair. Reader 10 identifies the application. VP3M 1.0 and 1.1 identify the open edition. The staged archive contains development material and is rejected by both public routes. Retain Reader 8 separately for rollback. Never trust a development certificate system-wide.

Leave `VP3_PUBLIC_READER_ZIP` and `VP3_PUBLIC_READER_SHA256` unset. A future public release needs separate approval, trusted signing and authenticated distribution of one identical digest on both sites. Both hosts require PHP ZipArchive, an operator-controlled file named `VP3-Reader-Windows-x64.zip` outside all web roots, at most 32 MiB, with exactly `VP3-Reader-Setup-x64.exe` and `Release.json`. The manifest must declare `{"audience":"public","reader":10,"profiles":["VP3M 1.0","VP3M 1.1"]}`. Older ZIPs without this manifest no longer appear. Manifest validation does not establish publisher trust. Existing installations and offline HTML recovery remain independent.

## Repeat the development checks

Run from the common parent with PHP, Node, FFmpeg and Python Playwright for Chromium and WebKit. The Windows job builds a separate disposable installer and exercises offline Edge. These are software checks. Physical phones, paper scans, removable drives, the target host and a clean offline Windows machine remain qualification work.

```sh
python3 -B stoneward/tests/vp3-builder-move.py
for site in software stoneward; do
  php software/tests/vp3-worker-host.php "$site"
  php software/tests/vp3-card-service.php "$site"
done
python3 -B software/tests/vp3-issuer-readiness.py stoneward
python3 -B software/tests/vp3-master-order.py stoneward
python3 -B software/tests/vp3-builder-pair.py stoneward --desk
python3 -B software/tests/vp3-builder-pair.py stoneward --desk --extras
python3 -B software/tests/vp3-production-ui.py stoneward
python3 -B software/tests/vp3-dispatch-pair.py stoneward
node software/tests/vp3-fulfillment-races.mjs "$PWD/stoneward"
python3 -B software/tests/vp3-ownership-regression.py stoneward
```
