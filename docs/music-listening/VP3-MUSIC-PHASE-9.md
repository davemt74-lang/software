# Private album playback in the device SDK

## Compatibility

| Reader | Local capability | Update rule |
| --- | --- | --- |
| Reader 10 and the two web players | VP3M 1.0 and 1.1. Ordered MPEG-1 Layer III tracks, private pages and captions. Film requires compatible H.264 and optional AAC support. | Retain the signed Reader 8 and its publisher history alongside Reader 10. |
| R7 with the player extension | Same album and occurrence IDs. Local audio and caption text. No film output. | Use only the corresponding R7 build. Keep each earlier reader and owner backup. |
| Unmodified R7 or older reader | A newer edition can be rejected, including one with a film. | Use the retained compatible version. Never drop required features or mutate the file. |
| Existing vp3.device.v1 firmware | Connection, state and announcements under its original contract. | Unsupported clients receive no new service or authority. No pairing changes. |
| USB card | Passive storage. | Never enroll the card. Test the file separately on a powered player. |

Verify `vp3-music-sdk-v1.json` against a trusted checkout before accepting an update. The hashes describe this implementation. They cannot establish publisher identity. The worker checks its static components before activation. A failed install leaves the active version available. The Windows launcher verifies its embedded reader, gives each version a distinct path and refuses a damaged target. Test the new copy and the previously retained one offline before retiring anything. Keep the personal file, protected backup, separate secret, correction history, trust records and compatible decoder.

## Session only

1. Open a personal copy locally. For native R7 start playback on the intended output. The owner grants a private channel for this open album. The test controller runs in a sandbox. Do not expose the owner channel, bridge authority or session to a public network.
2. The host checks protocol version 1, the authenticated package profile and all required features. Fail on an unknown mandatory feature. Ignore optional descriptions. This channel cannot enroll a device, unlock an album or retrieve a local library.
3. The host delivers `{v:1,session,actions}` over a dedicated MessagePort. Each command is a UTF-8 JSON string up to 16,384 bytes, with `v`, the session, a strictly increasing `seq` starting at 1, and `action`. Use `play`, `pause`, `previous`, `next`, `status`, `select` with zero-based occurrence `index`, or `seek` with integer `ms` strictly inside the selected recording. Repeated audio has distinct positions. Do not depend on wrapping at an edge. The compact response contains `v`, `seq` and `playing`.
4. End controls on disconnect, output loss, lock, album change, hiding the panel or timeout. Grant at most one hour. R7 also ends an idle session after 60 seconds. Never renew a purchase on this timer. Disconnecting only the controller must leave owned playback available. A reported output change pauses playback pending local review. Browsers cannot guarantee physical route detection.
5. The owner reads the encrypted local file or explicitly selects a same-origin authenticated protected delivery. The latter requires exact 206 responses, stable strong ETag and bounded ranges, up to 256 MiB total. No fallback to a public URL or full unbounded response. A session-only control message must never carry media, private metadata, keys, recovery material, pairing tokens, claims or history.

## Storage and reset

Explicitly back up each purchase. Automatic sync on both VP3 Cloud branches and HomeServer excludes recognized private packages and credentials. This screening cannot identify arbitrary nested archives. A token-only document can be withheld conservatively. Use a separate private location for owner archives.

Before returning a device, close playback and run the Music reset locally. A failed or interrupted reset blocks reuse until retried. A success checks two local browser databases for that site and profile only. Check every other profile, downloaded file, backup, wallet link and hardware storage separately. The hardware check page never grants resale permission. Keep exposed USB stock in quarantine. Replacing media preserves the original purchase and identifiers.

## Validation

From the VP3 checkout run `node tests/vp3-control-v1.mjs ../stoneward` and `node tests/vp3m-ranges.mjs ../stoneward`. Generate disposable synthetic editions with the existing player fixture, then run `python tests/vp3-controller-pair.py ../stoneward QA`. The tests cover both browser engines and both products. See the R7 owned-music tests for full decode and native session expiry. Use the Phase 10 guide for physical verification. Sales and hardware certification remain disabled.
