# Phase 6 · Personal Music on VP3 and Stoneward

Both development sites use the same private Music player. Production sales and live issuance remain disabled. Existing pairing, Phone Tracking and location policies are unchanged.

## Try a personal edition

1. In VP3 Companion Files, choose **Music · .vp3**. From either store, choose **Open .vp3**, then **Set up offline Music**. The dedicated launch URL on that site is `/assets/vp3-player/music.php`. Use HTTPS or loopback. On iPhone add Music to the Home Screen and open that shortcut once online before saving an album. An installed app can have its own browser storage.
2. Choose a personal album in the system file picker. A USB card must be readable by the OS. If direct selection fails, first copy the file to local storage. A file selected in Companion Files is deliberately reselected inside Music. No file path, file handle, listener secret or music byte is handed to the paired store.
3. Use the matching listener backup and secret. For a local file, select the publisher root and trust snapshot from the trusted original delivery together. A user-chosen root can verify a file relative to that root. It cannot independently prove who issued it.
4. **Use once** needs a valid grant and leaves no new Music library entry. Keep the source connected. In a private browser on your own device, choose **Keep on this phone** and confirm a separate local passphrase of at least 12 characters. Use a different phrase for each listener. Keep your original recovery items.
5. Open **My music** with the local passphrase. The same library can hold multiple purchases from that listener. Close the album or use **Close and lock** before handing over the phone. Do not share a device while an album is unlocked or playing.
6. In **Back up purchase**, save the personal file and both publisher files. Keep the listener backup and its secret separately. **Check backup** reads those files in an independent reader without the saved grant and verifies the full edition. Test again on a separate clean device before deleting a last working copy.
7. Close Music, disconnect, reopen from the shortcut, unlock and play. **Available offline** requires a cache-backed disconnected launch and successful full verification. If the system still reports online despite the site being unreachable, use the explicit offline check in setup. It sends a credential-free request for the static launcher only. The status describes this launch. Storage eviction, uninstall or clearing website data can still remove the copy.

## Four implementation boundaries

### 6.1 · Independent storage

Music uses a per-origin IndexedDB database named `vp3-personal-music-v1`. It never depends on the paired Files database, a site login, cookies, location, renewals or a system date for opening a retained album. Two domains and two browser profiles have separate libraries. Carry the personal file, trust evidence and recovery materials between them explicitly. Existing Phase 5 remembered access is never used as an automatic library unlock. Reopen the personal file with the original recovery items to enroll it. An explicit control can erase old player access.

### 6.2 · Private listener and handoff

A local passphrase protects the device grant, listener details, private title and position. A non-exportable key is retained with the local grant. The local passphrase is distinct from the listener recovery secret. Use a strong unique phrase and a protected OS profile. Local locking cannot defend against a compromised device or malicious code at the same origin.

On borrowed devices, transfer the private invitation before creating credentials. The original invitation remains sensitive. Scanning alone never assigns a purchase. Before assigning a new test unit, the flow displays actual size, checks estimated quota when available and asks the listener to reopen the saved recovery items and protected retry record. Resume a lost confirmation on the original issuing site using the backup, separate secret and `.vp3r`. It resolves the original assignment. A retry record alone cannot play music.

**Remove download** removes the selected local copy. **Discard unfinished imports** clears staged transfers only. **Reset Music on this device** erases all local Music libraries on this browser and earlier saved player access. None of those actions erases external files or changes pairing. Reset before transferring the device and separately remove any sensitive files left in OS Downloads.

### 6.3 · USB, private downloads and interruptions

New imports read bounded 1 MiB pieces, stage the original encrypted bytes and authenticate the saved personal copy before publishing its library entry. The store commits the index atomically without another full copy. A duplicate cannot replace a working edition. Interruption, quota failure, changed blocks or reset leave no partial ready entry. Restart with the original source. Stale staging is reclaimed after a day or by explicit cleanup. The album is never edited on the source medium.

A factory USB can be saved offline as **Activation needed**. This is a pending, unverified, nonplayable copy. The concealed insert and a one-time online assignment are still required. Select the original or export the pending factory copy for the claim. Keep the resulting personal edition. The encrypted edition remains subject to the 256 MiB format cap. The separate Music store avoids the smaller fallback batch limit of paired Files. Browser quotas are estimates. Use another private browser or a desktop reader if there is insufficient space.

### 6.4 · Disconnected entry

A worker scoped to `/assets/vp3-player/` installs only the public, digest-pinned reader resources. It leaves existing site workers in place. Private files, ranges, claims, listener data, and unrelated requests never enter this cache. The standalone player download still supports local, one-time reading when browser storage is unavailable. The shortcut is the persistent library entry point.

Large complete checks use the bundled hash-wasm SHA-256 module when available. The player allows WebAssembly compilation in its own CSP, with no general JavaScript evaluation permission. The existing JavaScript streaming implementation handles unsupported browsers. Both cover the full authenticated byte sequence. An integrity failure never triggers a second verification provider.

## Reproduction

Use Node 24, PHP with SQLite, FFmpeg, Python Playwright and matching Chromium and WebKit browsers. Run the following from the parent of the two repositories. Tests use synthetic media only.

```sh
testdir=$(mktemp -d)
ffmpeg -v error -f lavfi -i 'aevalsrc=0.3*sin(2*PI*(500+8*floor(t))*t):s=48000:d=312' \
  -ac 2 -c:a libmp3lame -b:a 256k -reservoir 0 -write_xing 0 -id3v2_version 0 -f mp3 "$testdir/marker.mp3"
node software/tests/vp3-player-fixture.mjs "$testdir" "$testdir/marker.mp3" --phone
node software/tests/vp3-library-hash.mjs stoneward
python3 -B software/tests/vp3-library-safety.py stoneward "$testdir/0"
python3 -B software/tests/vp3-music-offline.py stoneward "$testdir/0"
python3 -B software/tests/vp3-personal-library.py stoneward "$testdir/0"
python3 -B software/tests/vp3-personal-library.py stoneward "$testdir/255" --site stoneward --engine webkit --large
python3 -B software/tests/vp3-dispatch-pair.py stoneward
python3 -B software/tests/vp3-player-pair.py stoneward "$testdir/0"
python3 -B software/tests/vp3-player-audio.py stoneward --engine webkit --sustain
node software/tests/phone-files-browser-v1.mjs
VP3_PHONE_WEBKIT=1 node software/tests/phone-files-browser-v1.mjs
```

Mobile profiles and interrupted reads are simulations. Recheck Safari and Home Screen on a physical iPhone 11, Android Chrome and installed mode, and a real USB card. Try adapter power loss, insufficient space, private browsing, reboot, sign-out, unpairing, reuse by a guest, listening after screen lock, Bluetooth switches and interruption by a call. Keep real purchases disabled during qualification.
