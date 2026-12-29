# Agent Eyes · Studio 01 phone rehearsal

Revision 5, Phase 5 provides a separate synthetic scan client. Open the single HTML file produced by the matching HomeServer trial in a full browser with Web Locks and JavaScript. It contains all 15 synthetic inputs and one recorded candidate. It never asks for a real camera, account, sign-in or network permission.

1. Choose **Approve lab destination** after reviewing the isolated account, profile, destination, purpose and temporary retention.
2. Choose **Release and start scan** to release the simulated previous track. Cooperating tabs on the same origin must acquire an exclusive practice lock. A busy tab requires fresh approval. This cannot arbitrate a native process or separate browser profile.
3. Choose **Take next view**. The four checks cover a fresh frame, quality, floor alignment and coverage. The two black strips are the fixed direct and reflected exclusions in the fixture.
4. Try **Skip as unknown** and **Run remaining views**. Only the skipped angle is requested. You can finish with a gap and no candidate, or choose **Take missing view**.
5. Choose **Review recorded fit**. The browser shows the result from the paired HomeServer run. **Keep preview in this tab** and **Discard preview** only affect the local session. Hiding, closing or expiring the session clears the practice display. The immutable synthetic inputs remain part of the file.

## Isolation

The display has no live Phone, ordinary camera, media queue, Agent Eyes analysis, graph, push or Chat dependencies. No service worker or remote registration is added. The browser uses a synthetic track and a local copy of a controlled room. Pairing, sharing, pose, mirror, camera permission and Tracky preferences cannot issue a scan grant. A physical workflow needs a separately approved client, device identity, hardware handoff and bulk route.

The standalone display and the integration test exercise the same capture code. Only the controlled integration test transfers data. It runs the camera module in Chromium and the private transfer endpoints on the same test host. It does not install a phone bridge. The two registered exclusions and their reflections are known fixture regions. They do not locate private areas in an arbitrary room.

## Checks

Use the Node and Playwright prerequisites of the Phase 3 editor. Set `PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH` if needed. The compiled file is produced by the matching HomeServer guide.

```sh
node tests/phone-room-capture-v1.mjs
node tests/phone-room-rehearsal-v1.mjs /absolute/path/to/rehearsal.html
```

The first suite exercises source changes, wrong lenses, consent, revocation, pressures and measurements. The second exercises the exact output offline, including two tabs, missing angles, expiry, delayed image decoding and touch layouts. It denies application storage, media encoding, network requests and device APIs. Browser screen widths are not physical iPhone evidence.
