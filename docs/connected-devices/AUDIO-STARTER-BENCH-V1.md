# Audio Starter bench v1

Date: 2026-12-01. David selected Audio Starter as the first hardware pilot and
explicitly requested implementation, scoring and continued improvement.

## Decision and scope

The first physical milestone is a local USB bench package for **Espressif
ESP32-LyraT-Mini V1.2**, maintained in the HomeServer `Otro` repository. It records
up to five seconds of 16 kHz, 16-bit mono PCM in board RAM, plays the latest clip
through the connected speaker, and generates a short speaker test tone.
Windows tools provide explicit port selection, initialization/status diagnostics,
record/stop/play/tone/cancel/clear controls, a checked flashing workflow and
exportable local reports.

This user-directed pilot is an intentional exception to the earlier
virtual-watch-first planning order for **local bench work**. It does not silently
promote CD1, merge the draft wearable gateway, or change production enrollment,
owner authority or Cloud protocol decisions.

The bench protocol is `vp3.audio-bench.v1`. It is separate from the existing
native `vp3-hw-v1` controller adapter and from proposed production device
contracts. The random persistent board identity is for local correlation;
the per-boot identity and command sequence fence stale requests. These values
are not authentication credentials or an installed-kit binding.

## Implementation boundaries

The firmware builds for ESP32 with pinned ESP-ADF v2.7 and ESP-IDF v5.3.1 source
commits. A small source-only adapter compiles the manufacturer's relevant
ES8311/ES7243, I2C and LyraT board-pin code. No speech model, ADF binary audio
library, Wi-Fi service or browser-to-device gateway is added.

Audio starts only after an explicit accepted command. Recording/playback has
bounded samples and a controller deadline, with a short setup/drain allowance.
Stop/cancel acknowledgments are distinct from confirmed hardware-quiescent
terminal results. Cancel and relevant faults clear the RAM clip. Codec setup
occurs at boot with streams disabled; runtime cancellation does not depend on
an I2C mute transaction succeeding.

There is no raw audio transfer over USB in this milestone. Serial at 115200 baud
is sufficient for control/status; this is not a live PCM transport. No Windows
microphone, HomeServer agent voice turn, transcript or Cloud upload is started.

The board can stay powered through its separate power connector after USB-UART
is removed. The host therefore reports uncertainty on a lost connection. The
bounded board operation ends independently, and RAM audio can remain until
clear/cancel/new recording/reset. “Idle” describes disabled software streaming
and the speaker amplifier; it is not physical microphone-power isolation.

## Distribution and evidence

The native source baseline was `ed3249d111f36ea1d7a7b4a4a57535930b4f0983`.
Implementation is [native PR #386](https://github.com/davemt74-lang/otro/pull/386),
initial published head `59881b56e81bdc65c80c0b7612150aad88608d25`. Its exact-revision
checks are authoritative for hosted test/merge status. Local acceptance passed
48 host/package/distribution tests, 125 assertions against the actual C
controller/parser under ASan/UBSan, and 41 C-generated messages through the
strict host validator. The actual ESP32 build produced a 268,240-byte
application with 91% of its factory partition free. Physical tests were not run.

The focused Audio Starter workflow:

- Compiles the actual ESP32 firmware and checks its image layout and size.
- Exercises the real C controller/parser with explicit hardware boundary doubles.
- Tests host protocol and package failures on Linux and Windows.
- Freezes and opens both Windows interfaces without hardware, and checks the
  separate vendor flasher without selecting a port.
- Assembles an exact-source ZIP, validates all payload hashes/images, extracts it,
  validates the extracted copy and exercises the packaged runtime.

The package writes only bootloader `0x1000`, partition table `0x8000`, and factory
application `0x10000`; it does not erase the NVS region. It is intended for the
specified bench layout, not migration of an unknown existing firmware layout.
Vendor esptool remains a separate process with corresponding source and notices.
The manifest records source commit/tree, build run, exact file bytes, firmware
and protocol versions. Checksums detect changed bytes; the executables are not
code-signed.

Software scoring uses five two-point areas: real firmware build; operation
lifecycle; host behavior; flash/distribution integrity; delivery/regression
evidence. The goal is **10/10 for this bounded software bench milestone**, with
the released PR checks supplying evidence. Any failing or unexecuted gate
prevents assigning its points.

**Physical acceptance remains unverified in every release manifest.** Device
register reads, state-machine tests, compiled images and successful flashing
cannot prove audible output, microphone quality or production readiness.
Operator listening confirmations are attached only to the latest successful
operation/clip in the local report. They are observations, not manufacturing
certification.

## Existing purchase and Tracky lifecycle

The shipped VP3 Store and My hardware work continues to own itemized products,
kit composition, verified purchase registration, owner setup history and
explicit Tracky source associations. This bench does not write any of those
records or represent HomeServer/site observations as authenticated kit telemetry.

The next implementation after the actual board's listening checks is a
source-bound audio path into HomeServer's existing voice runtime, preserving
owner authority, local-only policy, cancellation and retention semantics.
Production enrollment must then bind a real device to the purchased installation
before its observations can become the installation's live Tracky log.

First physical acceptance: correct PCB revision, correct speaker/power wiring,
clean tone, intelligible recorded speech, cancellation, reset/reconnect and
repeat-run checks. Battery, charging, enclosure, acoustic performance, firmware
update recovery and production certification remain later physical work.

## Source references

- [Native implementation and first-use guide](https://github.com/davemt74-lang/Otro/blob/59881b56e81bdc65c80c0b7612150aad88608d25/docs/AUDIO-STARTER-BENCH.md)
- [Espressif LyraT-Mini getting started](https://docs.espressif.com/projects/esp-adf/en/latest/multimedia-boards/dev-boards/get-started-esp32-lyrat-mini.html)
- [Espressif V1.2 hardware reference](https://docs.espressif.com/projects/esp-adf/en/latest/multimedia-boards/dev-boards/board-esp32-lyrat-mini-v1.2.html)
- [Existing purchased-hardware and Tracky scope](HARDWARE-OWNED-TRACKY-V1.md)
