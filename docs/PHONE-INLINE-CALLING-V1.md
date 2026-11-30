# In-page browser calling and optional calling window

## Scope

The normal member/Admin Phone slide-out enables, answers and places browser
calls in its own page. The separate calling window remains an explicit option
selected before a call. This source includes merged PR #1000 at
`09ff9bc6dc133d2eddacac374dbb4be5c4cc94f1`: reviewed app image edits, consented
browser-call image requests, protected spoken outcomes and the inherited Music
Discovery implementation. Existing Phone collation and Chat/Gmail/YouTube
recovery changes remain included.

## Calling behavior

- Opening Phone does not register a device, open another window, dial or take a
  microphone. Enable is the primary action in the existing page.
- A session-bound Web Lock reserves the calling owner before credentials or an
  SDK device are created. Other tabs show controls for that owner's exact call.
  Registration failure, disable, revocation and document teardown release it.
- Closing the slide-out keeps the call connected. A compact call bar supplies
  Answer/Decline, Open Phone, Mute/Unmute, Keypad and Hang up as appropriate.
  Each tone targets only the current active call; remote control messages retain
  owner, host epoch, call/generation and freshness checks and are not replayed.
- An active call keeps its original Agent/Chat when the selected Chat changes.
  The newly selected calling context applies after the call ends. Preparations
  which have not reached an actual call still cancel on a context change.
- Full page navigation/reload invokes the browser's active-call warning. It
  cannot preserve an in-page call after its document is destroyed. Use the
  optional calling window before calling when navigation continuity is needed.
- Selecting the separate window while idle opens it before releasing the local
  SDK. A blocked popup therefore preserves working in-page calling. An idle
  successful switch disables local restoration until the new window is enabled.
  Active calls are not silently moved between documents.
- PR #1000's image settings remain per-call, explicitly consented and bound to
  the original conversation. Closing the panel does not remove the Agent or its
  image grant. Pause/Remove, current phone enrollment and paid-work limits still
  use the existing controllers and native receipts.

## Same-day schedules

The contact schedule form now defaults to the earliest whole minute at least
60 seconds ahead, in its selected IANA timezone. **In one minute** recomputes
that value without saving or dialing. The server checks a minimum of 60 seconds
at save time; 59 seconds and past starts are rejected with a specific message.
Existing recurring-series anchors, Calendar conflicts, recipient calling hours,
frequency limits and Operator assignment remain independent checks. Saving a
Calendar schedule does not itself grant or initiate autonomous execution.

## Acceptance score

Score only the following implementation gates after their evidence is current.
Live carrier/image-provider behavior and physical handset/background delivery
remain deployment acceptance, not a claim inferred from a mocked provider.

| Gate | Required evidence | Status |
| --- | --- | --- |
| Default | Actual PHP config; enable/answer in current page with no popup | Passed locally |
| Compact controls | Same real media across close/open, mute, exact DTMF and hangup | Passed locally |
| One owner | Simultaneous enables create one credential/device; second tab controls exact call | Passed locally |
| Optional window | Existing navigation/caption journeys; blocked and successful idle switches | Passed locally |
| Call scope | Active original Chat persists; next selected context applies after hangup | Passed locally |
| Navigation | Native beforeunload prompt; dismiss preserves audio | Passed locally |
| Authority | Revocation, account change, stale epoch/control and lost acknowledgement journeys | Passed locally |
| Scheduling | Same-day, exact 60/59-second limits, timezone/day boundary and old recurring anchors | Passed: 91 SQLite and 83 native MySQL checks |
| PR #1000 and Discovery | Native app/call image services; actual inline image-grant UI; Discovery native/API/browser | Passed locally: services, native MySQL/API and 536 Chromium assertions |
| Release | Desktop/390/320 QA, exact-source CI, complete archive/source verification | Pending |

Current local evidence: 22 calling-continuity journeys with browser microphone,
WebAudio and PeerConnection lifetime; 39 Phone UI journeys including inline
call-image settings; 38 native call-image checks; 20 native app-image checks;
29 participation-controller cases; 47 full-bootstrap native Phone/Chat HTTP
requests; 91 SQLite contact/schedule checks; 32 actual Phone render checks;
215 Discovery service checks, 11 additional independent-connection native
MariaDB race checks, 1,439 actual Discovery/research/Profile HTTP assertions and
536 Chromium checks with 32 screenshots and zero skips. The 150 native paired-
phone workspace checks also pass against MariaDB. The Discovery browser fixture
now waits for the actual saved listening receipt checkpoint before opening its
explicit selector, avoiding a race with the intentionally invalidated prior
revision; no product retry or authority check was removed. These counts must be refreshed after changes affecting their scope.

The release gate requires successful checks on the published PR head and a ZIP
verified against that exact Git tree. Record those immutable receipts in PR
#1002 rather than treating this document as a successful CI/package receipt.
