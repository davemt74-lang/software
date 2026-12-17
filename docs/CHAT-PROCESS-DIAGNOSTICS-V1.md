# Cloud Chat and process diagnostics

## Checking a slow page

Open Main Feed and type DDD. The report separates navigation before the request, the server wait, download, parsing, long tasks, resource timings and first ready Chat. Use View full log to inspect individual requests. Copy or download the report after reproducing a problem. Browser timings belong to one navigation. Copying again does not repeat the navigation. A switch to another tab keeps the diagnostic view, its selection and the same live refresh schedule. System timers can run late. An overdue read runs on return. A context change or loss of access closes the view.

The server returns a random X-VP3-Process identifier and Server-Timing fields when headers are available. Look up a trace under Admin → Cloud processes. Session and startup are cumulative from the server entry point. Total in the log runs until the shutdown observer. A stream can commit its headers earlier. A slow request without a server trace may still be queued in the browser, in the network or at the web server. Confirm transport and host evidence before assigning a cause.

## Coverage and limits

Cloud API, admin and job paths using the PHP bootstrap share one recorder. Standalone worker endpoints and migration tools have explicit hooks. Read-only schema commands stay read-only. Chat observes same-origin fetch calls to shipped endpoints. An unknown operation is left blank. A registered endpoint is not proof that a particular branch ran. A 200 response confirms transport. Use the relevant action receipt to verify the effect. The looping Agent worker records each pass separately. Other CLI observers finish at process exit. The worker heartbeat remains authoritative between passes. The process viewer cannot observe a request that never reached PHP, an unstarted scheduled job or a browser outside this installation.

Logs hold fixed route names, approved operation names, random trace IDs, timestamps, phase, coarse issue class, status and elapsed times. No request bodies, response bodies, raw errors, user identifiers or URL parameters are recorded by this observer. Existing feature reports have their own fields. Keep private/runtime-v125 outside public access. Two local files rotate near 512 KiB each. The viewer filters to the last 24 hours. Recording is best effort and skips contended writes. Setting VP3_PROCESS_DEBUG=off disables these server records. The browser keeps bounded recent, issue and pending lists and clears them with their context.

## Background checks

Verify the one-minute job separately from a general sweep and an open Chat tick. Follow [Cloud background delivery](CLOUD-BACKGROUND-DELIVERY-V1.txt) for the server schedule. The loop releases its lock while sleeping. A busy or limited pass is distinct from a completed pass. An open tab cannot install cron or verify a missing sweep.

An authorized Chat uses the same interval whether visible or hidden. It checks for work every 15 seconds when ready or every 30 seconds when delivery alone is available. Only one check can be in flight. The DDD view has its own 12-second refresh. A tab switch grants no new permission and does not trigger speech.

Use Activity Center → Main Feed notifications to enroll this browser and send a test. Enrollment requires an explicit owner gesture. A Connected Phone registration cannot enroll the main user. Look for a display receipt after queue acceptance.

## Reproducing the checks

Run from the repository root with PHP, SQLite, Node, Playwright and Chromium installed.

```sh
node tests/chat-background-reads-v1.mjs
node tests/chat-fast-open-v1.mjs
node tests/main-feed-agent-navigation.mjs
node tests/chat-ddd-live-browser-v1.mjs
node tests/initiative-chat-loop-browser.mjs
node tests/chat-connection-diagnostics-browser-v1.mjs
node tests/phone-push-owner-browser-v1.mjs
node tests/main-feed-push-v1.mjs
php tests/agent-initiative-runtime-v1.php
php tests/agent-top-of-mind-v1.php
php tests/agent-worker-health-v1.php
```

The timing test exercises the rendered PHP page with an authenticated fixture and the actual SQLite history controller. It imposes minimum page and history delays and holds optional CSS and media until an intercepted test send. Run it without concurrent CPU-intensive tests. It does not predict production bandwidth, database load or remote service latency.
