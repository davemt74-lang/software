# .vp3 integration stages 1 and 2

These are recovery and workspace integration checks for private development. Keep payment, production issuance and public certification off. No database migration or device pairing operation is part of this rehearsal.

## What the listener keeps

Save the encrypted personal album, listener backup, original publisher verification files, newest signed snapshot and all protected corrections. Keep any signed incident statement and independent proof for that exact personal file. Store the recovery secret separately. Retain a working independent offline reader and practice opening the set from a fresh profile while disconnected. The issuer's public root must come from an independently authenticated source. The local release reader can pin it at build time. Listener-selected files cannot install a HomeServer authority.

A library verification mark covers the exact unit, listener and credential generation, file block hashes, original and current signed trust, incident evidence and local correction revision. Existing older marks must be checked again. A failed or superseded check clears the mark. The local grant remains available. A successful check does not promise that the listener has physically retained every file, or that future signed changes cannot exist.

A documented dispute with a complete chain withholds the affected credit. A missing update and a conflicting sequence have separate states. An unrelated credit remains visible when its own verification succeeds. History files are never an ownership renewal.

New receipt and retry downloads carry explicit type markers. Readers accept earlier receipt and retry formats. Keep old copies named as delivered and outside general document sync. A renamed, unmarked legacy checksum or retry blob cannot always be identified. The album, backup, secret and retry should never be posted in a support ticket.

## Check the listening device before resuming

VP3, Stoneward and a newly generated standalone reader share the same output check. A device notification, audio sink change or interrupted audio context pauses playback and disconnects temporary controls. A browser can signal a change without listing a different device, so even an ambiguous input or output notification pauses this session. The player does not ask for microphone access. A film loses its media source while playback is blocked. Confirm the current output locally, then press play. Confirmation restores the film controls, previous position and mute choice without starting either source. Replace an older standalone reader separately after approval.

HomeServer resolves the selected speaker before decoding, checks it before opening the stream and before each write, and stops on a missing or changed output. Choose the position locally and press Play again. A fixed output does not follow a system default change. A browser or driver that never reports the physical reroute remains a risk. Test actual audio with wired and wireless devices before distribution.

## Reproduce the cross-store exercise

Use isolated checkouts of VP3, Stoneward and native R7 and the same Cloud workspace policy on the R7 Cloud line. Use Node 24, FFmpeg with H.264 and AAC, PHP with PDO SQLite, the HomeServer Python dependencies and local Playwright Chromium and WebKit. Start in the VP3 tree. Set STORE and HOME_TREE to the other absolute source paths. Keep the generated QA directory private and disposable. Do not reuse its data for production.

```sh
export VP3_CLOUD_SOURCE="$PWD"
QA=$(mktemp -d)
node tests/vp3m-updates.mjs "$STORE" --export-owner-qa "$QA"
python3 tests/vp3-recovery-privacy.py "$QA/VP3" "$QA/Stoneward"
python3 "$HOME_TREE/tests/private_recovery_files_r7.py" "$QA/VP3" "$QA/Stoneward"
python3 "$HOME_TREE/tests/workspace_projection_r7.py"
python3 "$HOME_TREE/tests/workspace_sync_http.py"
python3 "$HOME_TREE/tests/owned_music_history_r7.py" "$QA" --browser
python3 tests/vp3-backup-archive.py "$STORE" --owner-qa "$QA"
python3 tests/vp3-backup-archive.py "$STORE" --owner-qa "$QA" --engine webkit
python3 tests/vp3-private-output.py "$STORE"
python3 tests/vp3-private-output.py "$STORE" --engine webkit
python3 "$HOME_TREE/tests/owned_music_r7.py"
python3 tests/vp3-dispatch-pair.py "$STORE"
python3 tests/vp3-ownership-regression.py "$STORE"
```

In WebKit, Playwright's offline switch disables local file reads too. The standalone test blocks HTTP and HTTPS, disables service workers, and fails if the reader attempts a network request. Chromium additionally runs in offline mode. Neither emulation demonstrates physical iPhone playback or output routing. Run the independent reader comparison from the R7 Cloud checkout. The Windows release requires independent approval of the actual public authorities and target-machine qualification.
