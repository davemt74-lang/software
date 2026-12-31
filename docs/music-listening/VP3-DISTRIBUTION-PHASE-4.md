# Phase 4 · Private distribution on VP3 and Stoneward

**Development only.** Both sites support VP3M 1.0 and 1.1 through the same private issuer. The distributor is off by default. Payments are simulated in an isolated SQLite register. There is no live processor route, live signing identity, automatic production grant, public checkout or change to streaming rights. Use disposable content and accounts.

Follow the [Stage 3 setup and continuity checks](VP3-INTEGRATION-STAGE-3.md) before upgrading or relocating an existing private site.

## Set up a rehearsal

1. Follow [Phase 3](VP3-BUILDER-PHASE-3.md) first. Use private HTTPS sites or loopback. Use PHP 8.4 with PDO SQLite, sessions, fileinfo and process support, Node 24, FFmpeg with libmp3lame and enough private working space. Keep one stable `VP3_BUILDER_STORAGE` location per site. Put the matching VP3 worker checkout outside both web roots. Set `VP3_BUILDER_NODE`, `VP3_BUILDER_WORKER` and `VP3_DISPATCH_WORKER` to absolute paths for Node, `software/tools/vp3m/build-edition.mjs` and `software/tools/vp3m/dispatch.mjs`.
2. Use a single trusted host for the paired exercise. Both PHP processes and the issuer need local access to the same private `VP3_DISPATCH_STORAGE` directory outside the web roots, with constrained filesystem permissions. It contains the register, secrets, frozen offer inputs and immutable factory and personal copies. Never put the database on a network share. Remote production service integration is outside this exercise.
3. Set `VP3_DISPATCH_MODE=private-test` and choose a different stable `VP3_DISPATCH_SITE` name per store. Use one `VP3_DISPATCH_ORIGIN` such as `https://issuer.example.test` with no path or trailing slash. Loopback HTTP is accepted only on localhost or 127.0.0.1. Serve `/vp3-claim.php` and its assets at that origin. Use identical register and mode settings on the guest route. Check that the web server passes Range requests and returns 206.
4. Give individual test actors the required site permissions. A VP3 owner and a signed-in Stoneward administrator with `SF_VP3_BUILDER_TEST_PUBLISHERS` approval are the respective starting points. Configure `VP3_DISPATCH_SELLERS` and `VP3_DISPATCH_MAKERS` separately with comma-separated brand and numeric user pairs such as `vp3:11,stoneward:1`. Use your test IDs. These grants are simulated local policy inputs. Membership, linking, catalog or streaming access alone cannot create a grant.
5. Set `VP3_DISPATCH_CENTS` before building to select a test price in US cents. The default is 1000. The approved range is 1–1,000,000. To stop the rehearsal, unset the mode on both sites. Preserve the state and identifiers for continuity. Back up the complete private directories and database consistently while writers are stopped. Secrets, downloads and PDFs require private handling.

## 1 · Freeze an offer and reserve individual copies

Open **Music → VP3 Builder** in VP3 or **Admin → Music & Media → VP3 Builder** in Stoneward. Build, review and freeze a fresh single, EP or album with the private test configuration in place. Select **Manage distribution**. Earlier personal files remain unchanged. They cannot become stock. Build a fresh edition from the draft if the option is absent.

Each copy has its own unit and its own root and nested File IDs. The order fixes the exact edition, terms, amount, line, ordinal and stock slot. A physical card plus an extra digital download consumes two copies. A USB and its paired insert consume one. Source changes pause new commitments. A previous order retains its original terms and can be resolved without a new charge.

## 2 · Rehearse payment, delivery and recovery

In **Orders** reserve up to 100 units. For each digital position privately deliver the setup link to its intended recipient. The recipient creates or restores a private listener, saves the encrypted backup and secret separately, and confirms the return route. Opening a link alone conveys nothing. Refresh the order to see the verified route. Use the merchant simulator or explicitly authorize a free grant. A pending or partial result supplies no media.

The same listener can check payment or return with the unit ID and both recovery items. After confirmation, save the personal `media.vp3` and `review.html`. Retain the trust snapshot and root with them. Test the reviewer with networking off. The Phase 3 browser reviewer retains its preview length limit. The signed personal file contains the approved listening tracks. A download session lasts 15 minutes. Ownership and offline playback have no renewal interval. A lost response can be retried by the assigned listener. Anyone holding both recovery items can act as that listener. Keep them separate.

## 3 · Prepare USB cards, collector kits and QR sheets

Use **USB & QR studio**. Set the quantity, approve the test edition and review a proof. Choose 4–8 positions on Letter or A4 paper. Check print size, margins and scanning on the intended printer. A proof has no working claim. Keep actual insert PDFs confidential, verify each numbered slot and quarantine spoiled cards. Replace only eligible unused inserts. A reprint rotates the invitation for the same unit.

For standard USB use a blank drive and the matching concealed insert. Confirm capacity, select the destination explicitly, write and read back the full file, eject the drive and check the matching insert. If direct folder access is unavailable, transfer manually and select the copied file for read-back. The browser cannot verify the physical drive identity, free space or safe removal by itself. Never store the claim code on the drive. After handoff the guest can select the locked file from USB or Files. The browser checks its bytes before assignment, fetches the personal suffix and verifies the complete new file locally. Keep the original until the new file is saved. A full personal download remains available.

A collector kit has its own preassigned offline profile. Save and seal the personal file, reviewer and recovery materials using the guided steps. Keep credentials separate. This kit has no second online claim.

## 4 · Track fulfillment and resolve exceptions

Use **Stock & counters** to isolate venue stock. Reconcile receipts and unused cards before closing. Each paid physical position needs an explicit shipment, pickup or gift handoff. For standard USB, a service reference can confirm the insert matches the order. It cannot authorize playback or replace the listener. Use the unit support controls for a hold, refund or consented replacement of an unused digital invitation. Refunds never revoke assigned offline copies. Restore changed source material before clearing the remaining paid positions under review. Retry the same reservation or settlement when a response is lost.

Use `VP3_DISPATCH_CLAIMS_PAUSED=1` on the stores and issuer to rehearse a temporary interruption of new activations. New QR and digital orders wait. Standard USB requires explicit acceptance of the delay. Sealed kits and already assigned files remain usable. This drill requires a working local register. It does not simulate a disconnected payment processor.

### Replace a returned USB or QR card

Use only the private rehearsal register. Select the original order and position. Under **Support and refunds**, choose **Damaged** and record the issue. The desk shows the order ID, unit ID, run and position. A report from a payer alone never cancels a gift recipient’s invitation. Keep returned cards and exposed inserts out of stock. A sealed collector kit records an exception. Preserve the kit, help its owner use their own recovery set and do not generate a replacement credential or QR.

1. The independent test operator verifies the original recipient’s identity, consent and custody of the damaged item through an established channel. An invoice, order number, USB service reference or item alone is insufficient. Never request the listener’s secret, files or ownership receipt. Decline if identity or custody is uncertain. This external check is manual.
2. On the trusted issuer host with the original private register and test configuration, run `php tools/vp3-recovery.php --card-holder-verified UNIT ORDER`. Give the one-use approval privately to the verified recipient to present at the authorized station. It expires after 15 minutes. This retires an exposed, unused insert and its pending claim challenges immediately. Expiry applies only to this service approval. It has no effect on purchased offline access.
3. With both seller and manufacturing permissions, open **USB & QR studio**, select the original run, review a test print and locate the exact position. Choose **Replace damaged card**, enter the approval and confirm custody. The station can print only for that position. A locked USB uses the retained original factory image. An already claimed card carries only the original unit ID for the existing listener to resume. The listener keeps their backup and separate secret.
4. Print, seal and match the new insert. For USB, use a blank replacement and verify every copied byte before ejecting it. Confirm the original recipient and finish the replacement handoff. The new insert for an unused position becomes usable only on successful completion. No unit, entitlement, purchase, charge or stock allocation is added. Keep the original handoff record and the repair events.
5. If interrupted, refresh the run and resume the existing job at the same station. Inspect any partially written drive before continuing. If you cannot establish custody, isolate all attempts and use **Hold**. A failed read-back or held attempt leaves the insert unusable. A fresh attempt requires independent approval again. Check the order and activity log after a lost response before attempting another replacement. A changed support decision or refund stops any outstanding service job. A service request cannot cancel or replace an existing personal file.

The issuer cannot verify destruction or physical delivery. The operator must isolate and securely dispose of spoiled paper, saved PDFs and returned storage under the applicable policy. A missing factory file or damaged owner history requires recovery of the retained original. Do not create new stock to resolve it.


## Verification

Run from the parent of both repositories. Use the browser and media dependencies from Phases 1–3 plus Playwright, Chromium, WebKit and PyMuPDF. Tests generate disposable fixtures.

```sh
php software/tests/vp3-orders.php stoneward
php software/tests/vp3-production.php
php software/tests/vp3-card-service.php software
php software/tests/vp3-card-service.php stoneward
node software/tests/vp3-fulfillment-worker.mjs stoneward
node software/tests/vp3-fulfillment-races.mjs stoneward
python3 -B software/tests/vp3-fulfillment-guest.py
python3 -B software/tests/vp3-production-ui.py stoneward
python3 -B software/tests/vp3-production-ui.py --engine chromium --volume
python3 -B software/tests/vp3-dispatch-pair.py stoneward
python3 -B software/tests/vp3m-regression.py stoneward --phase1
python3 -B software/tests/vp3-builder-pair.py stoneward
```

The browser fixture simulates removable media and exercises real file bytes. Physical drives, adapters, printers, paper scans and actual phones require separate qualification. Live payments, production identity and operations remain disabled.
