# Kit connection and visible diagnostics v1

This is the first CD1 connection slice after the SDK audit. My hardware now
supports an owner-reviewed code, a separate per-installation credential, a
bounded authenticated session, component reports, and a connection test whose
acknowledgement is saved in the original private Agent Chat. The browser and
Python simulators exercise the actual service and database. They are explicitly
simulated and do not access physical sensors or outputs.

## Use

1. Deploy the reviewed Cloud source and run the existing Database Upgrade.
   The five additive device tables are installed after owned hardware. Ordinary
   requests perform readiness probes, never schema installation. Existing
   installations without the tables retain their purchase/build records.
2. Open **My hardware** in the existing Chat workspace. While waiting for boards,
   choose **Start simulated Audio Starter** or **Start simulated Screen + Camera
   Starter**. Both run through the real pairing and device endpoints. They stop
   when this view closes, with best-effort suspension and a bounded server lease.
3. For the explicit-run Python/HomeServer simulator, use Python 3.10 or later:

   ```sh
   python tools/connected-devices/simulate.py https://your-vp3-site/api/device-link-v1.php --profile audio-starter-v1
   ```

   Review its code in My hardware, select the connection name and approve the
   clearly labeled simulation. Secrets remain in RAM. Restarting requires a new
   pairing; revoke unused records. No worker, service, media capture or LLM request
   starts automatically. `--ca-file` adds a trusted private CA when needed;
   certificate verification cannot be disabled.
4. Choose **Test connection** in an existing private Agent conversation. A
   successful result means this exact device session received the test message
   and returned its acknowledgement. It does not mean that a speaker made sound.
5. Review components or recent diagnostics. Suspend, revoke or change permissions
   from that device card. Revocation invalidates its credentials and pending
   commands without interrupting a different kit.

Physical pairing requires a separately owned, matching purchased unit. Identical
kit purchases receive separate installations. A simulation may be associated
with a purchase for development, but never makes its physical pairing status
appear connected. The current bench firmware does not implement this protocol;
neither existing SDK suddenly acquires Cloud connectivity from this release.

## Component evidence and diagram boundary

`contracts/connected-devices/v1.json` is the executable profile/permission/limit
contract. Reports use stable part IDs so a later Hardware Builder diagram can
project the same data, selected by the purchased unit and its current physical
installation. This release displays the readings in My hardware; it does not
yet add a live diagram overlay or a physical component driver.

| Profile | Stable component IDs |
| --- | --- |
| Audio Starter | controller, microphone, speaker, power |
| Screen + Camera Starter | controller, microphone, speaker, display, touch, camera, power |

Each component reports `unknown`, `ready`, `unavailable` or `error`, plus a
bounded error code and allowlisted integer measurements. The current measurement
contract supports controller uptime/free heap and power supply millivolts/battery
percentage. A driver may omit unsupported measurements. Passive parts, actual
sound, image quality and electrical behavior need separate instrumentation or
human confirmation. All physical verification flags remain false.

The UI labels physical readiness **Reported ready**, and simulated readiness
**Simulated ready**. Connection presence and component report freshness are
separate: a fresh heartbeat cannot preserve an old green component reading.
Both expire after 90 seconds. The server clock governs expiry; browser and
Python clients calibrate timestamps from their authenticated session response.

## Authority and recovery

- Owner requests require the current owner session, CSRF and page binding, fresh
  account/plugin permissions and no participant context. Private Chat scope is
  rechecked before command delivery and acknowledgement insertion.
- Device requests use a separate bearer and session secret over server-confirmed
  HTTPS, with fresh owner authority. No owner cookies grant device authority.
  Reverse proxies must set the server's actual HTTPS environment; arbitrary
  `X-Forwarded-Proto` is not trusted. The explicit loopback-only development
  override `VP3_DEVICE_ALLOW_LOOPBACK_HTTP=1` never permits remote cleartext.
- A 60-bit, five-minute public code contains no private 256-bit verifier.
  Code review and explicit approval preserve profile/kind identity. Failed
  owner guesses count toward a committed limit; anonymous starts have global
  and IP limits. Credential/session hashes alone are stored on the server.
- Credential rotation requires its separate fresh private verifier. Exact
  uncertain exchange/rotation receipts can be recovered within their bounded
  windows. A superseded bearer cannot open sessions or derive the new bearer
  from a public request ID. Revoke/suspend/policy changes fence old sessions.
- Strict JSON rejects unknown/duplicate decoded keys, malformed UTF-8, invalid
  booleans, excessive payloads and unsupported parts/measurements. Authenticated
  source IDs, session generations, sequence, nonce and server TTL fence events
  and commands. Exact event retries reuse their durable original receipt and
  never refresh health twice. Private Chat insertion is in the same transaction.
- Test commands expire after 60 seconds. Event receipts retain 24 hours; sequence
  fences survive receipt pruning. Bounded POST cleanup also expires old pairing,
  rate and command rows. No GET mutation or unbounded background cleanup starts.

## Verification and remaining work

Local evidence: 90 backend checks on both SQLite and MySQL; 25 Chromium browser
checks with desktop/tablet/mobile screenshots; four Python-to-verified-HTTPS-to-
PHP/database acceptance scenarios, including discarded committed responses,
credential rotation, redirect/certificate rejection, malformed responses, two
profiles and independent revocation. The Section 15 workflow runs these with the
retained ownership, Store, Builder, Tracky, upgrade and browser checks. Hosted
results on the reviewed commit govern merge readiness.

This bounded connection slice is complete only when those checks pass. The
production SDK audit's broader software target remains open: board enrollment
drivers and protected credential storage, a HomeServer media gateway, signed
updates/rollback, full capability/permission/Agent assignments and per-kit Tracky
federation are subsequent work. Hardware acceptance and actual site deployment
are separate gates. No full-production or physical 10/10 is inferred here.
