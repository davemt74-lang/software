# Saved Canvas image choices

Score one point for each verified gate. Ten points requires passing integration CI and a full Cloud ZIP verified against merged source. Provider and physical-phone testing remains an installation check; repository tests use controlled providers.

| Gate | Evidence |
| --- | --- |
| 1. Defined areas | Up to four empty, dedicated div/section areas come from immutable saved HTML; invalid, nonempty, duplicate, foreign or dynamically invented names cannot write; display calls cannot replace area parents or bypass the image cap |
| 2. Persistence | Current choices survive reloads and are shared with approved phones independently of CanvasData |
| 3. Review and undo | Preview does not mutate; ready replacements preserve previous images; clear and undo work; unfinished/failed images leave current content intact |
| 4. Code and gestures | Manual SDK changes require a real click; automatic selections require current owner trigger permission; stable event receipts cannot override later choices |
| 5. Free canonical reuse | Only verified canonical outputs are selected; no image copies, provider requests, billing or allowance consumption |
| 6. Conflicts and recovery | Optimistic revisions reject stale and ABA saves; durable receipts recover uncertain responses and retain later choices; native MySQL admits one competing save |
| 7. Version and source authority | New versions start empty; earlier images require owner review; revoke/reapprove does not revive saved choices; pixels recheck source proof after I/O |
| 8. Paired phone | Actual pairing/native route reads, selects and displays without owner login; revoked enrollment blocks access; owner-only approvals remain unavailable |
| 9. Usability and upgrade | Gallery controls, automatic display, mobile layout, visible-only refresh, account teardown, missing schema and partial upgrades are covered |
| 10. Release | Existing image/editor/phone/Gmail/calling checks remain green; merged source and directly extractable full Cloud ZIP match |

Deploy the full Cloud ZIP, run Database Upgrade, then test a named-area app on the owner page and an approved connected phone. Select, reload, preview/replace, undo and revoke a reused source. Physical iPhone and live provider results are not claimed by controlled CI fixtures.
