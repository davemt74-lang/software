# Stoneward album evidence

This is an optional extension to operations version 2. Existing operations tables, private grants and role journals are sufficient. Neither application adds DDL for this extension. The two source trees can be deployed independently. The recommended order is VP3 followed by Stoneward.

## Negotiation and rollback

| Receiver and sender | Result |
|---|---|
| Previous receiver, previous sender | Existing feed unchanged. |
| Updated receiver, previous sender | Existing events and ordinary release groups accepted. VP3 can still compare its own permitted sessions. |
| Previous receiver, updated sender | No extension before explicit support. |
| Both updated | A verified response advertises integer album_contract 1 and true album_keys. A subsequent version 2 request can contain album_v3 with version 1. |
| Permission reduction or pending expansion | Apply effective scope intersection. Drop dependent data. Omit the extension while a request is unacknowledged. |
| Lost acknowledgement or receiver rollback | Persist a batch digest. An unchanged extension retry within 300 seconds reuses its sequence and original timestamps. A changed batch uses a new sequence with stable event IDs. On a protocol rejection of the unsupported field, retry the original v2 batch without that field. Other errors follow normal transport handling. |

The receiver validates all nested keys, currency, totals, nonnegative counts, maximum byte size and allowed scopes. An optional extension cannot carry customer, transaction, account, track or recording identifiers. Only opaque release and change digests accompany the totals. Health permission allows a 12-character source build from the deployment manifest in diagnostics.

## Evidence clocks

All boundaries use Unix seconds in UTC unless stated otherwise. The exclusive period end is midnight at the start of the sender's current UTC day minus 86,400 seconds. Each comparison covers seven days. A late correction may revise the same cutoff. Pending data, missing pages and incomplete scope coverage cannot establish zero.

* Media counts one settled qualified public session using its creation time and the currently approved site, album, track, selection and asset revisions. A session requires at least 10,000 accepted milliseconds. Clips, muted audio, loops, test traffic and revoked activity do not count. Counts include repeat plays. The aggregate conserves gains and losses across all catalog tracks. The private detail is bounded to 32 entries. Each scan advances by stable catalog key across 128 sources and admits up to 16 valid qualifying releases. Up to 128 active comparisons rotate. A missing mapping does not establish recovery.
* Site event counts use the event timestamp in the same two half-open weeks. Signups, activations, paid orders, refunds and invoices remain separate. Monetary aggregates use minor units per currency. Absolute delay and completeness remain visible in the operations report.
* Sales require music, store and vinyl. They cover the verified pressing archive used by the corresponding release group, separate from the comparison weeks. The sender groups live paid lines by mapped release and currency. Gross includes fully refunded units. Retained is zero for fully refunded units and unknown for an unallocated partial refund. A grant-keyed digest identifies a changed line even at unchanged quantities. A blocker counts an outstanding line, never a refunded or closed order. Gross must reconcile to the existing paid units. At most 48 release/currency groups are sent.
* Associations require music, store, audience, complete coverage and a usable conversion archive. They cover goals in the most recent settled week. The existing converter checks registrations by creation time, first verified positive subscription payments by paid time and eligible orders by paid time. It uses checkout or invoice creation when earlier for the listen cutoff. A free trial is not paid activation. A signup or guest referral has a 30-minute lookback. A consented account conversion has up to seven days. A last listen identifies an association only. The release purchased and the release heard are separate. Each metric reconciles matched plus unmatched to total. Private or ambiguous mappings supply no attributed count. Missing coverage, excluded invoices and oversized results withhold the affected measure.
* The extension is bounded to 11,500 bytes and no more than 32 attributed releases. The sender omits optional data when its ordinary feed needs capacity. Revoke store to remove sales and retain permitted pressing demand.

## Private review

Connected Sites verifies the source. Each reviewer needs current authority and an exact scoped receipt. The first pass covers Media, Marketing and Commerce where permitted. After Media confirms the comparison, optional roles can examine independent evidence. Research uses only saved verified public excerpts for the exact album with an unexpired ISO date and source. Agent Images requires private image-concept permission and prepares abstract text only, with no reuse of artwork or likeness. Planning checks availability against the current Cloud Calendar for a tentative UTC review with buffers. A paid hold or playback problem suppresses expansion. A request alone supports no statement. No promotion, spending, outreach, rendering, calendar change or access to audio is performed.

The saved rule determines Watch, Ask or Report. An unchanged read-only choice can refresh current evidence. A changed binding, scope, consequential sales disposition, hold, concept or review window invalidates the old decision. Delivery always rechecks current sources. The other 21 roles have no album assignment.

## Reproducible checks

Run PHP on tests/stoneward-album-v3.php and tests/agent-stoneward-album-v3.php in VP3 and tests/vp3-album-evidence-v3.php in Stoneward. The tests use disposable data. Paired role cases invoke the worker reducer with recent and away presence, not a timed hosting trial. The calendar, rights and public lead fixtures test the evidence boundaries. Live opportunities and sales are not asserted.
