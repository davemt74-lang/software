# Phase 8 · Private offers, recording updates and numbered issues

Both storefronts use the [private test register](VP3-DISTRIBUTION-PHASE-4.md) and the VP3 test issuer. Leave live sales disabled. These operations have no access to public carts, processors, production signing keys or pairing. Install PHP sodium support for the private correction archive. Keep the entire register and issuer vault outside the document root with operator-only access.

## Rehearse a package

1. Freeze the edition in Builder. Check the format, included assets and ordered tracks on the order form. A separately sold single requires its own frozen single. An EP or album contains up to 40 ordered occurrences. Repeated titles and multiple uses of a recording retain distinct positions. Legacy offers without labels preserve ordered positions.
2. Open **Offers** in the private desk. Choose a new SKU, offer description, format, stock limit, price in USD cents and package. Only the publisher with test selling permission can approve a SKU. Its terms stay fixed to this edition. A new price requires a new SKU. The standard price and explicitly free grants remain available separately.
3. Prepare stock in **USB & QR studio** for physical positions. The package limit and available prepared inventory both apply. Every position has a distinct protected root, grant and unit. A QR insert accompanying a drive uses that drive’s position. A separate download consumes another position. Merch or vinyl adds a separate goods handoff. Existing raw files and streaming rights stay unchanged.
4. In **Orders**, select quantities and the offer for each format. The server checks the price, entitlement, seller, frozen source, stock and request identity. Refresh and reuse the same reservation if interrupted. The simulator requires verified digital return routes before clearance. A cleared payment permits handoff. The listener still claims each copy separately.
5. Record the goods reference and shipping or pickup separately from any digital invitation or card handoff. A refund applies to one complete package position. It leaves earlier delivery history and assigned offline rights intact. Its inventory stays unavailable pending review. A cancelled unpaid reservation frees unissued stock.

## Rehearse an optional upgrade

Freeze the changed release separately. Give the upgrade SKU a description of what changed and a price. Choose the original paid edition from the same seller and store. Only a digital copy for one original buyer is eligible. Use the full earlier unit reference in the order and confirm the optional price. The listener proves possession of their current backup before payment.

The issuer checks for a claimed, delivered, paid original with no refund or hold. The original listener, recipient and purchase are checked again at clearance. Concurrent reservations against the same original and new edition cannot create a second paid upgrade. Keep the original order and media. Import the second version alongside the first with independent unit and wrapper IDs.

## Numbered issues

Choose **Include an artist-approved numbered issue** when creating a new run. The approved statement uses the fixed version 1 issue design. The separate printable insert layout is outside the certificate. The test distributor signs under its delegated distribution key. The encrypted factory file includes the signed issue bound to the exact signed edition, unit, run, slot, limit and authorization time. The reader checks this statement locally. A number conveys no current ownership, scarcity proof, performer identity or transfer right.

Verify every released position, cancel unused unexposed slots and resolve quarantines before signing the final count. Save the private count file separately. It contains a canonical signed test statement with the edition ID, run ID, verified total, authorized limit and closing time. Reprints, new backups, assisted credential replacements, sales and claims never add issued positions. Public registration and collectible transfers remain outside this rehearsal.

## Recording updates

For an activated digital, QR or standard USB unit, open **Signed recording updates** and select the original statement. An authorized publisher may change a credit, narrow an existing documented sample interval, flag a dispute or withdraw the statement. The issuer verifies the full signed chain and rejects changed subjects, expanded scope or stale approval requests. Corrections apply to the chosen unit. They neither rewrite an edition nor automatically propagate to another owner.

The listener resumes delivery and saves each optional `approved-N.vp3u` file beside the matching edition. Existing offline copies continue to play. A retry returns the same encrypted files for that recipient. [Assisted replacement](VP3M-ASSISTED-RECOVERY.md) preserves the signed history under fresh recipient envelopes. A damaged optional archive blocks correction exports and assisted replacement while retaining ordinary access to the album. Restore the exact archive before continuing.

New dispatch-enabled test editions retain an edition-specific evidence signer in the private test vault. Legacy vaults without that signer still support original deliveries. They cannot sign new corrections. The register stores the signed sequence under authenticated encryption, a separate digest log and exact owner envelopes. Back up the SQLite register, vault, unit directories and all generations together. These controls assume a trusted private operator. They do not provide an independent public witness.

## Paired checks

Run from the VP3 checkout with Node 24, PHP 8.4, Python Playwright and the sibling Stoneward checkout.

```sh
php tests/vp3-orders.php ../stoneward
php tests/vp3-production.php
node tests/vp3-fulfillment-races.mjs ../stoneward
python3 -B tests/vp3-dispatch-pair.py ../stoneward
```

These tests exercise both hosts with disposable store data. They include the 40/41 boundary, repeated titles, concurrent last-stock allocation, duplicate events, partial refunds, changed invitations, optional upgrades, interrupted installation, signed issue and count verification, signed recording corrections, owner-only downloads and reissue. Browser tests simulate USB readback with files and do not establish physical device compatibility.
