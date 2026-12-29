# Phase 2 · VP3M 1.0 format

The two stores use the same implementation of the Revision 15 profile, sections 2–12, 14 and 16. The independent checks are against the two frozen R7 readers. This is the offline format layer for controlled development. Sales, production credentials, real activation, paid manufacturing and public exports stay disabled. The existing 64 MiB VP3P studio reads the header first and keeps its practice key separate.

## Issuer and publisher boundaries

- The trusted publisher worker in each checkout calls `tools/vp3m/prepare-audio.mjs` with an immutable Blob and an approval function. It removes external tags, checks compatibility, keeps suitable MP3 frames and creates a single 256 kb/s MP3 rendition for eligible PCM WAV. The callback receives the preview, trim, digest and quality. Require an authenticated artist decision on those exact bytes. Never approve automatically in an application. Originals remain private. Production FFmpeg must be installed, pinned and isolated by the host.
- Use the exact approved digest and detail in the manifest. Changes in audio, order or promised content require new approval, origins and edition identity. The publisher signs the inventory through `tools/vp3m/publish.mjs`. A single has no children. Every EP or album occurrence has its own logical file ID and ordered child. Repeated recordings can share bytes. The index must identify the origin of each recording revision. Preserve an explicit unknown mix when no history exists. Treat findings as dated, scoped statements. No human performance verdict follows from a recording.
- Only VP3 contains `tools/vp3m/pack.mjs`. Its input is a test reservation, signed edition, immutable source Blobs by asset ID and independently trusted role keys. It builds and checks the complete inventory, zlib-compresses eligible text or cues, seals a deterministic CBOR index and authenticates separate 256 KiB blocks. Maximum personal size is 268,435,456 bytes including the 65,536-byte owner envelope. Every encryption attempt gets a new content key. Stage on a private filesystem with atomic hard links, outside the served tree. A failed or conflicting write leaves existing files in place.
- The test assignment object binds a recipient public key and credential version once. It appends one encrypted purchase-authority record to an exact factory copy. A retry in that assignment returns the same bytes. An independent digest check catches a changed factory source. Keep the first file for repeat delivery. The object is process-local. A live issuer requires durable idempotency, authorization, key custody, settlement and per-unit recovery before exposure. Never pass user-supplied trust or signing callbacks to this tool.

## Reader contract

Both repositories ship `assets/vp3m/reader.mjs`. Use `readAlbum(file, options)` in a trusted host with an immutable Blob, a pinned 32-byte root, a signed trust snapshot and the highest retained snapshot. The host persists the accepted generation separately. None of these keys are selected by album contents. Accept retired keys for historical verification. Reject rollbacks, missing history and conflicting generations. Suppress untrusted optional statements. Escalate compromised core signers for trusted recovery. Never erase a prior verified copy.

For first local restore supply the encrypted backup and its separately retained secret. To establish a local grant also supply an installation key from `newDeviceKey()` and a private player ID. Store the returned local record with the correct profile and nonextractable key in private storage. A subsequent open may pass the device, listener ID, version and grant without the backup. It remains tied to that player, credential and envelope. A missing device key requires the portable materials. Reopening has no account, clock, catalog, store or pairing dependency. The nonextractable browser key alone does not establish hardware-backed storage.

| Reader status | Application action |
| --- | --- |
| usable | The container, media structure and bindings passed. A decoder must separately accept every frame before the host promises complete playback. |
| incomplete | Identify damaged assets. Stop their dependents. Use only separately verified content. Keep the original and request a clean copy. |
| locked | Select the matching credential, local installation or complete backup. |
| claim_needed | Preserve the sealed factory file. A first claim needs the issuer. |
| trust_required or trust history error | Keep the retained trust set. Request approved reader material outside the album. |
| unsupported, invalid or capacity | Preserve the bytes. Do not pass them to an ordinary audio decoder or another product reader. |

`audioFrom(occurrenceHex, sample)` is for a trusted decoder. Carry discard across chunks and stop at the specified audible sample count. Do not apply a second trim. Each new range is authenticated again. `readTab(assetHex)` returns verified text, cue data or an image Blob. Render text with textContent. Never treat a lyric, field or caption as code or a URL. No raw download route is supplied.

## Repeat the paired tests

Use Node 24, PHP 8.4 with PDO SQLite and cURL, Python with Playwright and the HomeServer R7 dependencies, Chromium, WebKit, FFmpeg with libmp3lame and libmpg123. Run from the VP3 working tree. Use trusted local R7 checkouts at Cloud `b497ae022683da68e62594a6f1e2e8c921bfbedf` and HomeServer `2fda24eb9b1f920dee70c85b7adb26aa966ae44d`.

```sh
python3 -B tests/vp3m-regression.py /path/to/stoneward --phase1 --r7 /path/to/cloud-r7 /path/to/home-r7 --limits
node --max-old-space-size=128 tests/vp3m-pair.mjs /path/to/stoneward --writer-limits
node tests/vp3m-pair.mjs /path/to/stoneward --demo /private/empty-directory/check.html
```

The first command builds disposable known examples and checks both publishers, both store readers, both R7 readers and both browser engines. The Cloud R7 comparison path handles small files only. Real full-size reference files use the native R7 reader and the two product copies in separate processes. The second command repeats only the writer boundaries. Both products check new personal files with artwork, origins and a signed statement at the exact limit and one byte below. The writer must reject one byte over before staging. The third command archives the exact common reader with two synthetic silent test albums and their disposable owner materials. Do not use real owner data in the demo.

The test folder adapter trusts generated fixtures only. It must never be a production import route. Ship no test keys, sample credentials or issuer code in a public web bundle. Keep the last working reader, its trust history and original personal files through upgrades. Roll back the two integration points together. No migration, connection change, customer order mutation or live worker is required.

## Remaining release work

The user-facing Builder, purchased library, correction history, permanent protected storage, service fulfillment, physical USB and QR operations, paid signing infrastructure and device qualification belong to later work. Independent security review, codec licensing and real device recovery remain mandatory before sales. No production trust snapshot is shipped.
