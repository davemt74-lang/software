# R7 camera and private speech boundaries

## Camera controls

Agent Eyes, DDD and Pose Studio have a **Mirror** control. Only a direct press requests one video track. The permission prompt requests no audio. The mirror never starts the participant detector or opens a visit. Lens switching releases the prior track and preview before making a new request. Profile or conversation changes, hidden pages, stream replacement, cancellation and late permission responses release the camera.

| User action | Result |
| --- | --- |
| Selfie mirror | One local preview. No enrollment, recording, hand processing, Pinch, face animation, scene reporting or sharing. |
| Use for pose only | In a saved Chat, DDD or Pose Studio can borrow the current lens for local MediaPipe pose processing. The public model fallback is disabled for this route. Map room, participant identification and Pinch do not receive this source. |
| Turn off MediaPipe | Stop pose inference and clear the transient pose. The camera stays available until the user stops it. |
| Stop all cameras | Release the current window's Agent Eyes, DDD, phone holder and Camera & Recording capture. Ignore any later grants to the stopped sessions. Screen sharing, remote playback and phone location have separate controls. |
| Phone Preview | Local video works without a WebRTC peer. Start Sharing still requires the existing holder action. Microphone and recording remain separate choices. |
| Start Agent Eyes camera | The existing participant camera, consent and Pinch paths remain available. The separate Face motion action runs on the isolated mirror and must be selected explicitly. |

The local camera guard identifies display and remote receiver tracks by identity. A replacement local track on the same video element or stream still blocks another camera. These controls do not grant access to HomeServer or change pairing.

## Using the camera with Upload Meal

The phone uses the existing Cloud release from PR #1364. On an eligible personal phone with a linked account, opening and dismissing the Camera actions menu leaves local preview running. Eligibility requests carry the device ID. The viewer sends no preview frame to Fitness. Only choosing Upload Meal requests a short-lived handoff. The existing camera request, sharing and recording checks take priority. The separate Fitness editor owns meal selection and saving.

## Motion and recovery

Open Selfie mirror, select Face motion and choose Mirror my face to set the neutral position. Optional check-ins use local motion. They start off and require fresh consent after tracking is interrupted. Face motion uses one reusable CPU image for both face tasks. The bundled face and hand models allow local processing. Missing or invalid packages leave the affected control unavailable.

Pose Studio waits for a confirmed local write before replacing a draft. If a browser blocks storage or another tab has saved a newer version, preserve the current work using export under the same account. Keep original pose files until the replacement draft has been verified.

The HomeServer section in DDD shows package tests and progress for the current device. An installed tool does not verify an individual likeness. Older or disconnected sessions supply no current progress. This display uses the existing owner status request.

## Private speech

The Cloud private draft remains offline. Its response policy denies the microphone, camera and network. It does not load the speech module or register a voice provider.

A separately reviewed client can import `createPrivateSpeech` from `private-speech-r7.js`. The client must supply its own pinned local engine and synchronous authorization checks. It owns verification of code delivery and endpoint identity. A page flag, saved preference or pairing cannot establish that trust. Without this integration the private voice path stays disabled.

The client calls `configure` with the exact account, profile, person, device, record, purpose, session, permission revision and expiry in Unix milliseconds. The input path requires both a microphone device ID and a local recognizer identity. A null output voice selects text replies. A null microphone and recognizer allow output without capture. The policy checks client approval and each selected action before use and again at completion. The provider must immediately abort on loss of authority and honor the per-operation cancellation signal.

`dictate` takes a fresh user click and returns one final string to its caller. `speak` accepts a complete reply. Neither path emits text into browser events, logs, URLs or storage. Changing providers, removing a device or losing focus cancels the operation. Restart always requires an explicit action. No fallback to browser recognition, Cloud narration or a voice ticket is provided.

## Verification

Use a disposable browser with synthetic media and the local PHP fixture. The capture test blocks all unrecognized network traffic. It exercises the production controls, a fake same-origin pose runtime, microphone selection, explicit denial, provider replacement, device loss and zero outbound private words. It does not certify a production speech provider, hardware microphone, physical phone or live relay.

```sh
node tests/private-capture-r7.mjs
node tests/chat-home-r7.mjs
node tests/agent-eyes-startup-browser-v1.mjs
node tests/agent-motion-browser-v1.mjs
node tests/phone-diagnostics-r7.mjs
node tests/phone-peer-r7.mjs
node tests/phone-meal-browser-v1.mjs
node tests/phone-camera-holder-v1.mjs
node tests/phone-map-camera-v1.mjs
node tests/ddd-pose-drafts-r7.mjs
node tests/ddd-wireframe-v1.mjs
node tests/ddd-pinch-source-v1.mjs
```

On a host that supplies WebRTC routes, also run `node tests/phone-camera-e2e.mjs` to verify delivered video and audio with the disposable paired-phone fixture. No ICE candidate is a failed transport qualification even when local preview succeeds.
