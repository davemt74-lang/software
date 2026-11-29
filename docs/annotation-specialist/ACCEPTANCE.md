# Annotation acceptance and scoring

A section reaches 10/10 only when all listed acceptance conditions pass. These scores cover the bounded implementation below; live paid interpretation quality and deployment on the owner's account remain user acceptance checks.

| Section | Acceptance conditions | Evidence |
| --- | --- | --- |
| Identity and package | Separate stable identity; one extra-value slot; default off/When asked; owner name/private Soul; active rail only; dynamic pricing group; unknown costs stay unknown; existing prices and balances unchanged | `annotation-specialist-native-v1.php`, `annotation-pricing-v1.php`, specialist package/management/pricing regressions |
| Paid execution | Browser/Gmail fixed protocols and native jobs use sealed Annotation; exact Soul metadata; manual Conversation versus automatic Initiative; disabled/package denial; no old job revival; late paid answer retained; no automatic provider retry | `annotation-specialist-native-v1.php`, `annotation-gmail-native-v1.php`, native capture/provider and specialist runtime/usage suites |
| Shared history | Existing encrypted receipts/manual ledgers; exact owner/Agent/Chat; source revocation; merged tie-safe pagination; gaps do not hide older records; bounded literal evidence and failed answer; no network/inference or writes | `annotation-workspace-v1.php` on SQLite/MySQL; `annotation-http-v1.mjs` with SELECT-only native bootstrap |
| Reviewed actions and UI | Saved evidence rendered as text; no markup execution; native source links; fresh source/target checks; current Chat draft retained; no auto-send/save; stale responses fenced; desktop/phone fit; separate settings/history links preserve drafts | `annotation-workspace-browser.mjs`, protected Browser Companion/Gmail journeys, specialist settings browser suite |
| OB1 and follow-through | Canonical coordination reference; exact older reread; stable revision; quiet saved-finding rule; current source permissions; no source URL/token in OB1 output; no new inference loop | Native workspace/source-registry/rules tests; existing coordination/source-trigger regression suites |
| Upgrade and release | Current pricing main integrated; existing installers/indexes; no new extension permission/ID; 22.25.0 version and feature markers; PHP/JS checks; CI acceptance; complete matching Cloud/Chrome archives checked against merged Git blobs, CRC and path/permission checks | Specialist/Browser workflows; release source verification receipt |

Run the Annotation PHP suites with the same runtime as the platform. MySQL suites require `VP3_TEST_MYSQL_DSN`, `VP3_TEST_MYSQL_USER` and `VP3_TEST_MYSQL_PASS`. Browser suites use the repository's existing Playwright/Chromium installation. Physical Gmail/provider traffic is replaced by deterministic test transports; no live paid model or mailbox is used for acceptance.

The release PR records final check outcomes and the completed section scores. The released archive's commit is authoritative when later branches advance.
