# Phase 10 · Hardware checks for VP3 and Stoneward

Open `/vp3-hardware-check.php` from either checkout over HTTPS or localhost. The standalone page uses its own JavaScript modules and stylesheet. Serve `.mjs` as JavaScript. The page has no account requirement and sends no results. It cannot pair devices, read a music library, verify a product for sale or relabel stock.

## What the lab measures

Start with **Run sound check**. The browser decodes generated 48 kHz mono PCM and loops two pulses per second for six seconds or 15 minutes. A Web Audio analyser samples the signal roughly every 40 ms. First signal includes scheduling and decoding. Worst clock skew compares elapsed page time with the rendering clock. A flag records a gap between samples above 250 ms or an audio clock that did not advance across a sample interval longer than 15 ms. Scheduling can produce both. A browser may fail to report a route change. Verify output separately.

Save the timing JSON before the next run. The report keeps interruptions, incomplete runs and unavailable audio distinct. `audibleOutputVerified` always remains false. Browser timing cannot measure speaker output, prove sustained album decoding or replace the single-PC trial.

## How to record a physical trial

1. In **Device trial**, select one product, device class, evidence source, board, firmware or OS build, reader profile, edition, decoder and route as applicable. Use numeric dotted versions. Keep exact PC configuration, signed firmware identity, storage model and instrument traces in the private test log. Use only disposable test profiles and media. No names, keys, identifiers or customer music belong in a report.
2. Test both products separately with the same authorized test edition, ordered repeats and cue positions. Confirm that short displays hide labels they cannot explain. Test removed outputs, stale session controls and a second OS user. A controller receives session control only. A speaker receives selected output only. An online player must respect the end of its temporary session.
3. For each playback path, measure the entire album and at least 15 minutes. Use external timing markers for first sound, drift, gaps and seeks. Record plateaus, restarts, memory, temperature, power and storage. On one Windows PC run playback, tracking, recognition, camera, voice and recovery together. Record frame release and tracking resets. Retain failed attempts, memory kills and separate-machine runs as distinct evidence. A split run cannot close a combined failure.
4. For each personal path, test start without a clock, management, server or USB after a verified local copy. Remove disposable drives in turn and interrupt writes. Check each confirmed record after power loss and protect recovery before enabling writes. Expired controls must leave owned playback available.
5. Export the trial JSON before changing the setup. The result can be on hold, incomplete or ready for independent review. The fields `certified`, `eraseVerified` and `resaleAllowed` are always false. Operator-entered observations are untrusted. The two starter boards and unlisted hardware stay on hold. Review the exact build, failed attempts and original traces before advertising any support.

## Reset and returns

**Disconnect** ends remote access. Treat an unreachable device, an interrupted erase or missing evidence as quarantine. Check an independent backup first. Restore the original unit and File IDs offline on a second player with a new installation credential. Verify local erasure on the original player after reboot and rollback. Check former keys, queue, history, artwork and wallet links under a fresh owner.

**Open reset lab** creates a separate IndexedDB database named `vp3-hardware-rehearsal-v1`. Seed its six disposable records and request a practice reset. Reload between request, deletion and verification. Each step checks the prior revision. Only a newly opened empty store after the erase allows another synthetic profile. The drill cannot prove a hardware wipe.

A USB or QR card is passive media. Keep opened, exposed, failed or uncertain copies out of new inventory. Use the original order and unit for recovery. Keep a failed original intact. Verify the replacement copy by readback and check its insert separately. The returns guide makes no changes to inventory.

## Reproduce the checks

Run from either checkout with PHP, Node.js, Python Playwright, Chromium and WebKit installed. Supply a second checkout as the optional last argument to compare the shared source or run both sites.

```sh
node tests/vp3-hardware-qualification.mjs
python3 tests/vp3-hardware-browser.py
```

The browser test starts a temporary loopback PHP server. It uses generated signals, mobile WebKit emulation and disposable browser storage. It verifies report contents, trial isolation, narrow layouts, stale tabs, missing proof, interrupted resets, residual data and a second synthetic profile. Physical iPhone, speaker, Windows, firmware, recovery and resale checks require separate evidence.
