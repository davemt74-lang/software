# Phase 5 · Private .vp3 playback

VP3 and Stoneward share the same VP3M player. The delivery path uses private test inventory. Production sales and live signing remain disabled.

## Listening

1. Choose **Open .vp3** in VP3 Music or the Stoneward menu or queue. You can also choose **Play from this delivery** after a test claim. Playback always needs a deliberate action.
2. For a saved copy, select the personal .vp3 from Files, a local disk or mounted USB storage. A factory copy needs the matching claim first. Choose the original delivery's trusted root and snapshot together, supply the listener backup and enter the separate secret. The delivery route retrieves the verification files from the issuing site.
3. Select **Open album**, then **Play**. Change album tabs without losing the current track. Lyrics follow the selected occurrence so a reprise can have different cues. Use **Verify all** to check the entire edition. Keep **Remember** off on shared devices.
4. For independent offline playback, save the player, personal .vp3, publisher files and listener backup. Keep the secret separately. Open the saved HTML in a compatible browser with Web Crypto and local file access. Verify with the network disconnected before relying on the archive. Some phone file viewers only preview HTML and cannot run it. Keep a tested copy of the offline reader.

## Four stages

1. **Rights and isolation.** The public site pauses its queue on handoff. Preview limits, public play counts, paid features and private listening remain separate. The player opens without a storefront login, analytics or third-party scripts. Publisher verification depends on a trusted original delivery. A user-selected root alone cannot establish a publisher's real-world identity.
2. **Authenticated playback.** The reader checks the signed index, personal envelope, ownership and manifest before media playback. Each used block must authenticate. Provisional status means the complete file has yet to be checked. On a complete scan, damaged shared audio disables all affected occurrences. Missing evidence cannot confer certification. The VP3M 1.0 limit remains 256 MiB per file.
3. **Tabbed player.** Bounded MP3 windows feed a single Web Audio timeline. The player supports seeking, previous and next, album and track repeat, cue navigation, artwork, notes, photos, credits and recording details when present. It requests playback mode and registers generic media controls where supported. OS suspension and routing still require hardware tests.
4. **Delivery and recovery.** The private delivery uses a same-origin, single-use handoff in tab storage. HTTP reads require exact partial responses and a stable identity. New personal deliveries have a server block index. Older deliveries can require a whole-file integrity pass on the server. A changed, unavailable or expired download stops remote reads. Reopen the delivery or use the saved file. No renewal or online check is required for the personal offline copy. Move a copy between stores explicitly via Files. No automatic account association occurs.

Device access is optional and stored only after successful verification. The local grant uses a non-exportable browser key. Saved position is specific to the copy. **Forget saved access** clears local access. It cannot revoke an independent offline backup. Browser storage can disappear, and private browsing or file origins may limit persistence. Keep the original recovery items even when resume works.

## Reproducing the checks

Run from the parent of the two checkouts with PHP, Node 24, FFmpeg including libmp3lame and Python Playwright with Chromium and WebKit installed. Use an empty temporary directory for synthetic test data. Never use production listener files in these commands.

```sh
work=$(mktemp -d)
ffmpeg -v error -f lavfi -i 'aevalsrc=0.3*sin(2*PI*(500+8*floor(t))*t):s=48000:d=312' \
  -ac 2 -c:a libmp3lame -b:a 256k -reservoir 0 -write_xing 0 -id3v2_version 0 -f mp3 "$work/marker.mp3"
node software/tests/vp3-player-fixture.mjs "$work" "$work/marker.mp3" --large
node --max-old-space-size=128 software/tests/vp3m-ranges.mjs stoneward --large "$work"
python3 -B software/tests/vp3-player-pair.py stoneward "$work/0"
python3 -B software/tests/vp3-dispatch-pair.py stoneward
python3 -B software/tests/vp3-playback-hosts.py stoneward
python3 -B software/tests/vp3-player-audio.py --sustain
python3 -B software/tests/vp3-player-perf.py "$work" stoneward --trials 30
node software/tests/vp3-device-check.mjs "$work/device.html"
```

Time initial authorization separately. Measure Play to signal and seek to changed signal at the output gain node. For authorized playback the p95 targets are 1 second local, 2 seconds over the network and less than 1 second for seeks. Loopback measurements exclude cellular transport and physical speaker latency. Run at least 30 trials for each device and network condition.

## iPhone acceptance

Open the synthetic device check in Safari at low volume on a private HTTPS test host if Files cannot run HTML. Use the 5 minute 12 second uninterrupted pass first. Listen for a reset at 30–45 seconds and 1:26, compare the signal markers with the report and check the natural end. Repeat with seeking, screen lock, a call, route changes and Bluetooth. Test the real player from both hosts, Files import, airplane-mode recovery, interruption resume and the public preview cutoff separately. Record iOS version, device, playback path and network. Emulation and decoded signal checks alone cannot certify hardware.

This phase leaves companion pairing, native phone background playback guarantees and production launch for later qualification.
