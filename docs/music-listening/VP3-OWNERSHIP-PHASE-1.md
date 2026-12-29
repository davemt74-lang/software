# Phase 1 · Who keeps an album

VP3 and Stoneward share one ownership policy. Revision 15, pages 14–15, 58, 168 and 178, defines the acceptance scope. The current change adds rules, blocked sales paths, a practice profile and executable examples. It creates no production licenses, account links, jobs, migrations or new payment routes.

## Working surfaces

Open `vp3-edition.html` and expand **Future VP3 and Stoneward purchases** or **Practice profile**. Two random IDs stay in browser storage. If storage is unavailable, the temporary profile is labeled. Local practice continues independently of Connect. These IDs grant no rights and never travel inside saved readers, music files or keys.

The authenticated VP3 `connect.status` response describes the current site under `edition_policy`. Stoneward checks the saved connection again on `connect_health`. Standard can prepare drafts. A verified production site with current publishing authority and a ready provider can run a zero-charge pilot. VP3 rechecks authority under lock. A stale registration, a different installation or a missing capability grants no new privilege. Stoneward administrators can request `edition_inventory` in the existing Connect tools POST with an optional visible `order_id`. It reports local counts without exposing media paths or customer data.

The protected product type is `vp3_edition`. Both applications keep sales, manufacture and issuance disabled. Reject protected carts and replay attempts before generic checkout. Reconcile unexpected payment events manually against the original merchant's records. Never route unresolved items through an ordinary album, a vinyl job or a generic download.

## Rights matrix

| Party or existing path | Permitted | Boundary and support owner |
| --- | --- | --- |
| Visitor, subscriber, venue or guest phone | Artist-enabled streaming, a separately prepared preview, or the current service session | The host controls that session. History, pairing and membership create no offline ownership. |
| Artist, publisher and performer | Prepare drafts, manage approved recordings, approve specific uses | The artist team verifies master access. Performer approval covers an exact take, revision, part, role, interval and use. Credit, display name, external listening and declaration are independent. Agent findings alone prove none of these. |
| Seller and printer | Only a separately approved operation for the frozen offer | The selling store owns the order, charge, invoice, delivery, physical replacement and refund. A publisher cannot assign a buyer. A printer has no right to the master. |
| Payer and gift recipient | Payer retains the invoice. Recipient confirms a single assignment and can retry it | VP3 owns assignment and claim support across both stores. An email match, order number, account link, scan or file alone supplies no recipient proof. |
| Personal owner | Full local play, backup and restore under matching proof | The reader checks the local binding. Five registrations limit connected features only. No renewal, subscription, account, network, clock or pairing check governs local use. |
| Prior MP3, WAV, bundle, vinyl or print purchase | Keep exactly the documented raw, physical and print rights | Store support checks the original order. Leave disputed records unchanged for review. A new edition adds no raw export, editable master, vinyl credit or collectible transfer right. |
| Local, hosted and imported catalogs | A locally retained original can retain separate terms after hosting. A linked stream remains a reference | Catalog support checks the recording and source. A Living Album edit or a catalog remap can never rewrite a purchased edition. |

## Binding and recovery

Keep recording, media revision, ordered occurrence and signed edition distinct. A repeat gets a new occurrence. A unit owns its root and direct logical song file IDs. These do not serve as listener, player, holder, credential or order identifiers. The future portable license omits the stable listener ID. A local installation grant binds the selected credential version, player, listener, root, edition, unit and license. Invalid local proof stays locked. The user can choose public listening separately.

A trusted authorization must match the issuer, installation, environment, store, merchant, seller, publisher, artist, site, origin, workspace, edition, frozen offer digest, grant revision, validity interval and specific operation. The CLI rehearsal accepts test grants only. Its inputs stand for trusted evidence and cannot be exposed as a web endpoint. Dispatch uses environment, store, seller, order, line and ordinal. Pricing, quantity, delivery and authority are frozen. A retry returns the same result. A changed reservation goes to review.

- A guest orders one download and two USB cards. Record three units, cancel one unshipped card, and keep two distinct deliveries. There is no second charge. USB and QR are simulated delivery routes only.
- A declined digital invitation can be replaced on the unassigned unit. Retire the old invitation. Never rotate distributed stock or redirect a claimed gift. If assignment wins a refund race, the same listener can still retrieve the result. A hold that wins first stops assignment.
- On domain change, unlink, account closure or a new owner using the same email, stop new actions without current authority. Use the original merchant for payment issues and VP3 for recipient proof. A new artist cannot take over a previous order. Link a service account only with separate proofs and consent.
- Intended standard purchases need one online claim. Afterward retain the personal file, protected owner backup, separately stored secret and compatible reader. Anyone holding the complete set can play as that owner. Offline copies cannot be counted or recalled. Loss of a required part or shutdown before claim can prevent recovery. Sealed offline-first collector kits require separate qualification.

## Media and release limits

The existing VP3P rehearsal accepts one to three MP3 or PCM WAV tracks up to 64 MiB total and uses a separate .key. It cannot confer a sale. Phase 2 must independently validate VP3M 1.0 with its 256 MiB personal file limit, 65,536-byte envelope, MP3 audio, nested song identities, JPEG/PNG, text and provenance. Future .vp3b recovery, correction signatures, powered players and manufacturing require separate evidence. Never promote a practice file to a purchased copy.

Run `python3 tests/vp3-ownership-regression.py /path/to/stoneward` from the VP3 checkout with PHP 8.4, PDO SQLite, cURL, Node, and Python Playwright with Chromium and WebKit available. Use isolated local checkouts. The runner exercises both stores, both transfer directions, the Connect pair, catalog restoration with and without mapping and 30 rounds of competing requests. It requires no real media, seller credentials or network service. Run either policy independently with `php tests/vp3-ownership-policy.php`.

For rollback, disable any dependent clients first, keep protected products unavailable, and revert the two application changes together. Retain all existing orders, originals, pilot records and offline files. There is no new application database to roll back. The test register is temporary. Before any paid launch, record installed revisions and capacity, verify real merchant authority, test clean recovery on physical devices, and complete independent format and security review.
