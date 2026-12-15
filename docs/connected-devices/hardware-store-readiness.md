# Store launch readiness

Open **Hardware Specialist → Store readiness → Run Store Readiness Test** or **VP3 Store → Manage catalog → Run Store Readiness Test** as a platform administrator.

The dashboard reads the current store. It never opens the shop or contacts a provider. Make reviewed corrections through the product editor, Store settings or Manage orders, then run the test again. The report is a point-in-time view. It stores no session, order, credentials or customer information.

## What the report checks

- The checklist covers finished devices, packed kits and individually listed components. In-stock published listings require complete merchandising and available inventory. Drafts, coming-soon products and quote-only offers can remain in review. The report flags a catalog larger than its 300-row preview.
- For one purchasable item from each available product type, the local simulation uses the actual product snapshot, freight rules, checkout parameters, signature check, payment and charge validators, packing rules and receipt view. It uses the first allowed country. Automatic-tax simulation uses a synthetic cent to exercise validation. It cannot verify a provider tax calculation, physical count or carrier delivery.
- Payment evidence comes from verified payment events and signed checkout callbacks for the active mode and payment key. Unchanged credentials do not prove the endpoint configuration still works. Check Stripe delivery history separately after endpoint or signing-secret changes. The report flags callback evidence older than 30 days and recent payments still missing callbacks after 15 minutes. Initial live verification requires a separately authorized, controlled payment. No payment is initiated from this screen.
- Checkout status, payment mode and public shop visibility are separate. Review flagged payments and expired holds before launch. The store stays in its current state until an administrator changes it.

## Test orders

The server binds checkout mode to the cart or quote review. Test orders appear under **My orders → Test orders** and **Manage orders → Test orders**. They read availability but never reserve, consume or restock a sellable SKU. A test quote leaves the offer open. Mode changes require a fresh review. Test checkouts do not enter fulfillment, hardware ownership, live sales or buyer notices.

On confirmation of a pre-upgrade test payment, VP3 releases a still-active legacy reservation. Previous completed test purchases are flagged for manual comparison with physical inventory. Do not automatically add units back. An operator may already have corrected the count. Check any old assignments and shipments separately.

## Delivery evidence

A verified order shows its receipt and shipment status under **My orders**. A buyer can confirm each package or report a missing or damaged shipment. Store staff review open delivery reports on the readiness dashboard and record a resolution visible to the buyer. These actions never change shipment status, claim a carrier scan, update stock, register a device or issue a refund. On single shipments the order must have a tracking number. A revision check prevents stale submissions.

## Verification

Run the store, payment and specialist PHP suites and the store browser suite. The payment suite exercises the same two-unit purchase in both modes, duplicate callbacks, reversals, test recovery and customer access on SQLite and in the Cloud MySQL job. All provider responses are local fixtures. This change uses the existing order, event, payment and package tables and requires no new schema or firmware.
