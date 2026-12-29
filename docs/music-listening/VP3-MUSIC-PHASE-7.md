# Phase 7 · Independent recovery

Development only. Both stores use the same versioned reader and ownership rules. No paid release, live trust configuration, device pairing, service-account reset or merger is part of this work.

## 7.1 · Windows preservation

The [installer and recovery guide](../../tools/vp3-reader/README.md) describes a standard-user Windows x64 build with a standalone page, signed public history, offline WebAssembly decoder and side-by-side installation. The installer has a developer signature. It needs a compatible local Edge runtime. Keep independent digests, source and dependency notices with each approved kit. Use the archived reader in a network-blocked profile before retiring a working version. Keep HomeServer archive review separate.

Both websites still have a self-contained HTML download with user-supplied external trust. For a reviewed public Windows archive the host can also set VP3_PUBLIC_READER_ZIP to an operator-controlled local file called VP3-Reader-Windows-x64.zip outside uploads and VP3_PUBLIC_READER_SHA256 to its exact lowercase SHA-256. The link appears under **What to keep**. Neither setting is enabled by this change. The download checks the opened ZIP and digest and never accepts a request path. Keep synthetic demonstrations and all purchaser materials out of this public archive.

## 7.2 · Offline ownership and assisted replacement

**Test a recovery kit** opens each selected file independently, verifies its inventory and reports checked units and credential versions. Only signed public history from a manual update enters browser preferences. Selected albums, credentials and results stay in memory during the test. Partial coverage or skipping this check leaves existing access intact. A new backup secret protects the same owner material and leaves existing personal files valid.

See [signed history](VP3M-RECOVERY-TRUST.md) for rollover, incident and preserved grant rules, and [assisted recovery](VP3M-ASSISTED-RECOVERY.md) for issuer-controlled replacement. The private service receipt and a one-use operator approval are assistance proofs. They do not unlock offline media. Independent proof of exact bytes for a signer incident is a separate record. A complete copied kit remains usable. Losing a last credential or failing to claim a normal factory file before shutdown can be permanent.

## 7.3 · Profile checks

The [VP3M 1.0 reader](VP3M-PHASE-2.md) authenticates the signed inventory and declares channel and sample-rate coverage. Builder checks the actual prepared MP3 frame stream with the bundled decoder. Test all listed tracks, cue sheets, credits, images and recording statements. No new media rights or automatic conversion of prior purchases. Keep separately promised lossless files, masters, booklets, captions and video with their compatible original player. Reject incompatible bundled editions before offering them.

## 7.4 · Private playback

Retained readers connect to no hosts. Website deliveries and optional test recovery are explicit actions. No private media is submitted to an assistant. Play controls keep a generic title and no cover on the media session. **Hide details** obscures the visible page and track. Backgrounding while playing masks the screen. Closing removes art, text, references, temporary backup links and input values. A local file picker may still leave OS-level recents. The Music worker caches only a pinned public shell and public modules.

## Rehearsal

Run these from the VP3 checkout against a sibling Stoneward checkout, with the synthetic 312-second marker from tests/vp3-player-audio.py and a private working directory. The fixtures use disposable roots and a common listener for two store examples, plus an album using version 2. All three remain playable after ordinary signer retirement. The separate paired issuer tests exercise real test claims from both applications.

```sh
node tests/vp3-player-fixture.mjs /tmp/qa /tmp/marker.mp3 --recovery
node tests/vp3m-recovery-trust-fixture.mjs /tmp/incident
python3 tools/vp3-reader/build.py /tmp/qa/VP3 /tmp/reader
python3 tools/vp3-reader/check.py /tmp/reader
python3 tests/vp3-recovery-kit.py ../stoneward /tmp/qa /tmp/incident /tmp/reader/Reader.html
python3 tests/vp3-reader-compat.py /path/to/frozen-Otro-R7 /tmp/qa
node tests/vp3m-recovery-trust.mjs ../stoneward
python3 tests/vp3-player-audio.py ../stoneward --engine chromium --bundled --sustain
python3 tests/vp3-dispatch-pair.py ../stoneward
node tests/vp3-fulfillment-races.mjs ../stoneward
```

Require a clean, disconnected Windows 11 x64 installation and reboot with both albums, new and prior reader versions, and hardware phone and USB tests before pilot approval. Windows hosted CI and mobile browser emulation cannot substitute for physical qualification. Native iOS Keychain and Android Keystore or Media3 applications are outside this standalone reader. Independent security review, production signing and historical witness operations, update resealing, codec permissions and sales authorization remain open.
