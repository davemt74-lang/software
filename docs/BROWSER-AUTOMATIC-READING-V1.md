# Automatic website reading — Chrome 22.24.0

The orb previously offered only owner-initiated reading. This build adds explicit per-website background analysis through the existing encrypted capture receipts and protected Agent Chat review. The ten-point score is scoped acceptance, not a claim of flawless production operation.

| Gate | Behavior and evidence |
| --- | --- |
| Consent | Off by default. Protected website enable, Chrome host permission and active orb presence; worker and browser tests. |
| Ownership | Exact owner, paired browser, Agent and native Chat. Generation-bound grant, idempotent new Chat adoption, preserved draft; SQL/API/UI tests. |
| Active stable page | Focused active visible complete document, repeated settled text, fresh snapshot after preparation, navigation cancellation; worker and DOM tests. |
| Bounded source | Existing rendered main-text extractor, 6,000 Unicode characters, no form fields/editable/hidden/frame content; real browser tests. |
| Limits | Default 3 attempts per site per UTC day, adjustable 1–20; at least 2 minutes apart, adjustable to 60; one in-flight automatic dispatch per device. Native owner lock and READ COMMITTED; SQLite plus MySQL parallel claims. |
| AI accounting | Initiative/background service and selected compute preference, native reservation, trusted dispatch claim, one physical request and no provider retry/fallback; production broker tests. |
| Recovery | Encrypted paid answer retained before validation. Ready/failed/uncertain receipt reused for unchanged source. Query/title rotations and pause/resume do not refill or redispatch; native and worker tests. |
| Quiet presence | Generic dot and review/pause controls only. Public page receives neither native IDs nor summaries. Real orb and sender-boundary tests. |
| Follow-through | Existing quote-supported suggestions, current enabled Curiosity/Research draft handoffs and reviewed native Calendar/Knowledge/task/reminder saves. No automatic destination writes. |
| Release | Stable extension ID, preserved default Agent behavior, direct-download file list, official matching Cloud/Chrome archives. Release contracts and full unpacked Chrome CI. |

Consent binds a website origin to one native Agent/Chat for this paired browser. Changing the Chat selector or choosing New pauses all automatic website reading. Pause site/all, hide orb, remove site presence, revoke Chrome permission or change account withdraws local authority. A server generation change fences a prepared request at dispatch. Already-dispatched provider requests can finish into their original historical receipt.

The worker persists only approved origin, grant/scope/budget metadata, content hash and native receipt identity. Copied page text and full browsing URLs are not stored in extension preferences. Server receipts retain the historical captured URL encrypted. The provider receives bounded rendered text, page title and source domain, not the URL/query or unrelated private history. Enabling a website authorizes analysis of its visible bounded text, which may be private.

Structured automatic reading currently requires an available Cloud route under Initiative background and selected Agent compute settings. HomeServer-only preference is honored. Existing manual Conversation reads, Gmail regions and attachment defaults are preserved. There is no automatic research, Calendar/Knowledge write, notification or Chat post: the owner reviews a saved result and submits the existing native action or draft.

Validation: 32 new SQLite automatic checks (plus inherited reading/capture checks), 28 automatic-worker checks, 71 API cases, 37 real-browser workflows, 62 retained orb-worker checks, native production provider and retained Gmail attachment contracts. CI additionally exercises competing MySQL claims and a full unpacked stable-ID Chrome extension. Exact-head CI, merge and archive evidence belong in the PR.
