# Phone media drafts and recovery

Each acceptance section targets 10/10 only when all its listed software checks pass on the release revision. Hosted checks and the merged-source archive are final release gates; physical iPhone behavior is separate.

1. Durable local drafts: completed Editor selections and requested camera takes survive reopening with the same approved connection. IndexedDB stores the original bytes and immutable native submission/take identity. At most five unfinished drafts / 128 MiB / seven days, plus thirty metadata-only receipts. Storage failure is visible; it never claims a durable save. Local browser storage can be cleared by the OS or user.
2. Explicit review and submission: reopening performs no upload, capture or recording. A holder reviews the saved take and explicitly resumes. Download and local discard remain available. Local discard never deletes accepted owner media.
3. Native recovery: check the current native submission before sending; resume at its committed chunk index. A lost final reply reconciles the accepted receipt without another asset, timeline item, specialist receipt, bell or PWA event.
4. Current authority: retain pairing generation, Editor revision, destination revision and original recording request/take. Recheck server authority before disclosure and every write. Never reinterpret an old take as a new request or silently retarget it. Ended requests keep a local download only.
5. Races and failures: test multi-tab storage serialization, account/connection changes, quota/unavailable storage, expiry, denied/revoked permissions, changed project routes, offline/hide/reload, partial and lost final responses.
6. Product acceptance: existing tab layout and one page scroll; bounded expandable local history with readable status, safe filenames and download controls; phone sizes and actual browser reopening with real IndexedDB/Blob persistence.
7. Regressions: retain native and HTTP media/recording/project routing, Chat/Video Specialist, owner notifications and phone browser/database gates. No live carrier call, production notification, email scan or deployment is part of validation.
8. Release: publish the tested source, require fresh exact-head hosted checks and guarded merge, then verify the canonical production package and full Cloud ZIP. Physical iPhone storage survival and foreground/background/locked behavior remain device acceptance.

No new cron or server schema is required. Camera capture in progress cannot continue across a closed page; only completed takes are recoverable. A stopped native recording request cannot be reopened by draft recovery.

The existing service worker still performs no fetch interception or private response caching. Reopening a closed app requires connectivity to authenticate the current phone before restoring its shelf. An already-open offline page retains its local takes; uploading resumes only after fresh server checks. Storage success is shown only after the IndexedDB transaction commits.

Local storage is scoped to the approved phone and a non-authenticating credential-bound namespace. Ordinary GPS/permission generation changes keep downloadable local media, while the immutable original generation still fences submission. A different pairing or rotated holder credential clears the preceding namespace. The vault keeps the original routing revision, not private project names or API response bodies. No cookie, token, subscription secret or owner media URL is stored.

Local validation evidence: 37 actual Chrome checks using real IndexedDB, Blob storage, reloads and the shipped upload/camera controllers; the complete retained 18-command Phone media/editor gate; native project/receipt/byte-proof and concurrent-write tests on isolated MariaDB. The real HTTP media journey also verifies recovery authentication, current permission, descriptor mismatch, accepted proof and revocation. Fresh hosted MySQL 8 and all applicable PR workflows remain required before merge.

Seven-day expiry prevents reopening an expired draft. Physical local removal is lazy, on the next vault read/write; a closed PWA performs no background work.
