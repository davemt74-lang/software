# VP3 Cloud browser sign-in and usage

## Installation on the development site

1. Save a database backup and the current deployed files. Extract the development package into the VP3 root. Keep the existing site configuration, private data and uploads.
2. On the normal HTTPS origin, open the administrator Database Upgrade page at /upgrade.php, apply it once and confirm readiness. The migration adds vp3_web_logins_v1 and vp3_usage_intervals_v1. A site on the preceding complete schema skips legacy backfills. The read-only check does not create tables.
3. Visit Chat or Account on each browser. A valid existing web session enrolls on a verified HTTPS page visit. Users who have already lost their session will need to sign in once. A browser with no login history cannot be identified retrospectively. Check Account → Devices & usage.
4. For a trusted HTTPS terminator that does not set HTTPS on the PHP server, set the correct https origin in site.base_url in the existing site configuration. The browser cookie is Secure, host-only and HttpOnly. Do not configure the site on an insecure origin.

The browser authorization has a rolling 365-day lifetime. A verified return after PHP cleanup rotates the validator. Regular navigation renews it at most daily. Browser storage removal, leaving private browsing, expiry or access revocation can still require login. The Log out form signs out the current profile and its tabs. A stale form may require confirmation. If storage is unavailable, retry pending sign-out once access returns.

## What the numbers mean

A profile is an authorization, so two browsers on one phone can count twice. Multiple tabs in one browser share a login. A profile can remain listed after local site data was cleared. Labels come from broad browser and device categories. There is no hardware fingerprint and no device limit.

Signed-in time includes time away. Active use requires recent foreground interaction on instrumented pages including Chat, Account and the shared member layout. Missing signals leave gaps. Hidden tabs, scheduled work, polling and automatic restoration do not generate human activity. Overlaps count once in account totals. Reports use the account calendar time zone. A scheduled minute worker removes old intervals and ended sign-ins in batches after 35 days. Active authorizations remain until revoked or expired.

Set site.web_usage_enabled to false to disable new usage sampling and the report. Set site.web_login_enabled to false to stop new enrollment and automatic restoration. Existing app sessions still enforce server revocation. Preserve both tables and committed worker receipts on rollback. A pre-feature deployment does not understand browser revocation. Do not revert to it with live PHP sessions or delete the authorization ledger.

## DDD verification

Run DDD → Tests for 45 minutes in a single visible Chat. Arm the closed test for the same duration, exit all browser processes after arming and allow 90 quiet seconds plus the 45 minutes before returning. Keep the owner, agent, private Chat, version, grants, provider settings and cadence constant. Use a separate test for simultaneous browsers.

Export the completed pair promptly. Check current_pair, matched_workers and repeated_independent, the age of each section and both role rosters. Compare new committed decisions separately from inherited jobs and requested work. Do not treat a queue visit as useful work. Worker detail is bounded and sanitized. Database lock codes can be diagnosed from this evidence. A host-side deadlock trace is still required to establish a particular production lock cycle.

## Local checks

Use a disposable database and synthetic accounts only. The MySQL suites use VP3_TEST_MYSQL_DSN and VP3_TEST_MYSQL_USER with VP3_TEST_MYSQL_PASS. They create isolated temporary databases. Set VP3_LOGIN_CHROMIUM and VP3_USAGE_CHROMIUM to the Chromium executable to include the additional screen and restart checks.

- python3 tests/web-login-http-v1.py
- php tests/initiative-lock-order-mysql.php
- php tests/chat-heartbeat-contention-v1.php
- php tests/browser-usage-v1.php
- python3 tests/browser-usage-http-v1.py
- node tests/browser-usage-v1.mjs
- php tests/ddd-reliability-v1.php
- python3 tests/ddd-tests-http-v10.py
- php tests/ob1-leadership-v14.php --open and --closed in separate invocations
- php tests/ob1-continuity-v14.php --open and --closed in separate invocations
- node tests/chat-ddd-live-browser-v1.mjs --native-loop --fresh-each

The timed-window unit tests use a simulated clock. The native loop exits Chromium and waits for real worker turns with controlled inputs. Neither establishes hosted performance or a real provider's reasoning quality.
