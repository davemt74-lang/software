# VP3 Store v1

## Purpose and audited starting point

VP3 Store is the main ecommerce module for VP3-owned products: hardware kits,
manufactured VP3 products and accessories share one catalog, cart, inventory,
checkout, order history and administration. Customers can enter from the main
**VP3 Store** navigation item or a Hardware Builder kit's **Buy this kit** button.
Both routes use the same product records and prices. The platform store reuses
the platform Stripe HTTP transport. It does not write subscription records or
change marketplace seller payments.

The starting source was main `4939477067c7e8ca84b9d9951643d4c90e19aacc`.
Hardware Builds already provided private revisioned builds, two starter-kit
profiles, additional component requirements, schematic inspection and manual SDK
history. It did not provide prices, stock, carts, orders or shipments. Both SDK
profiles were in development, without released firmware artifacts. Profile
Commerce explicitly rejected physical shipping; its provider requests and
single-product order constructor were not a multi-SKU hardware checkout.

Sources inspected: `includes/hardware-builds-v1.php`,
`assets/hardware-builds/catalog-v1.json`, `hardware-builds-explorer-v1.js`,
`includes/profile-commerce-checkout-v900.php`,
`includes/agent-commerce-v800-part2.php`,
`includes/agent-commerce-v800-part3.php`,
`includes/agent-commerce-recovery-pa2.php`, and `includes/billing-stripe.php`.

## User journey

Open **Workspace → VP3 Store**. The store uses the existing Chat canvas,
sidebar, specialist rail, orb and composer. Shop, Cart and My orders stay in one
workspace. Platform administrators also see Manage catalog, Manage orders and
Store settings.

The user dropdown also has a **Shopping cart** tab. It reads the current owner’s
saved Store cart only when opened, shows item quantities and current catalog
prices, and links to the existing Cart review. It does not edit carts or begin
checkout. Account controls stay in a separate tab with their unsaved drafts.


This first release requires a signed-in owner account with account and Chat
access. It does not provide an anonymous storefront, guest checkout or guest
carts. Buyer and administrator order lists show the **most recent 100 orders**;
there is no list pagination or order search yet. Older records are retained and
an authorized owner/admin can still open a known order link.

Each offered kit has a **Buy this kit** action in Hardware Builder. It opens that
kit's published listings in VP3 Store without requiring the customer to create or
save a build. The same kits also appear when browsing the main store. Customers
choose a listed SKU before adding it to the shared cart; when multiple listings
refer to one kit profile, the store shows the choices instead of selecting one
silently. A kit with no published listing is shown as unavailable for sale.

Buying a standard kit does not purchase unsaved builder edits. The separate
saved-build review action requires the current saved revision and can attach its
configuration to the selected catalog kit. Custom parts, custom SDK work,
assisted installation and HomeServer requirements go through a quote request.
Purchasing never marks a device installed, paired or verified and does not grant
sensor permissions.
Opening the store keeps the current builder draft in owner-bound browser memory
so returning to Hardware Builds restores unsaved edits. The checkpoint is cleared
on account/participant changes or leaving the page; it is not a saved build.

The researched starter catalog contains **13 component products and two kit
products**, all initially **drafts** with unset VP3 retail prices and owned
stock. Administrators must approve the actual supplied revisions, contents and
sale terms. No starter kit is advertised as a finished, installed VP3 appliance.
The SDK profiles remain in development with no released version or installer
artifact. Store readiness approves a commercial product listing; it does not
release firmware, execute installation or certify physical compatibility.

## Catalog and manufactured products

The main catalog supports `kit`, `accessory` and `manufactured` product kinds.
Each record has a stable ID, unique SKU, revision, publication status,
availability, price in integer USD cents, stock count, bill of materials and
fulfillment description. Kit products link to a Hardware Builds kit profile when
applicable. Multiple sale SKUs can reference one profile, but SKU identity remains
unique. Builder buttons resolve these published links rather than maintaining a
second kit price or inventory list.
Optional product photos and hardware/manufacturing revisions are recorded with
the catalog and preserved in order-line snapshots.
Prices and stock come from server records, never from browser-submitted totals.

Each component also has manufacturer/part-number fields, structured
specifications, technical source links, revision caveats and a hardware-catalog
identity. Kit membership references these canonical product IDs and quantities,
including `included_with_product_id` where a manufacturer supplies an item inside
another assembly. The kit editor uses catalog product selectors; it rejects
duplicate members, nested kits, missing inclusion parents and cycles. The
shopper can inspect kit contents and open each published component in the same
store. Existing descriptive BOMs remain available as a legacy fallback.

Supplier offers are separate administrative research records: supplier/code,
URL, USD source cost, availability, observed quantity, research date, evidence
type and caveats. They never set VP3 selling prices or owned stock and never
appear in buyer catalog/cart/quote/order projections. The included LCD, camera
and battery charging lead are identified without a second procurement charge;
an unverified standalone replacement price remains unknown.

See the [complete component listings, sourcing review and readiness score](HARDWARE-KIT-CATALOG-2026-12-01.md).
Preferred quantity-one source estimates are $53.41 for audio and $129.92 for
screen/camera before delivery, tax, tariffs, packaging or margin. Eight of nine
chargeable standard-kit part numbers use DigiKey; V25 uses Voltaic direct.
The exact S31 package is backordered, and the report distinguishes indexed
supplier observations from directly retrieved pages. These estimates are not
approved VP3 retail prices or promises of availability.

Inventory is counted at the sellable SKU level. A kit stock count means complete
kits available for sale. Component-level assembly reservations, purchasing from
suppliers, manufacturing work orders, serial/lot allocation and automated warranty
or return processing are future extensions. Do not treat stock in a separately
listed component as stock automatically available to every kit using it.

## Product, kit and installation lifecycle

David clarified the long-term hardware model on 2026-12-01. Canonical component
products, kit relationships and immutable purchase contents are implemented in
this change. Ownership registration, installation and logging remain next work.

| Stage | Required model and behavior |
| --- | --- |
| Individual product | Every sellable kit component is its own canonical VP3 Store product with a product ID, SKU, revision, description, price and inventory record. The same product can be bought individually or included in a kit. |
| Kit bundle | A kit references those product IDs and quantities. Its itemized contents are visible in the store and Hardware Builder. A component identity is shared across all kits using it. |
| Purchase and ownership | The verified order preserves the exact purchased kit revision and each component identity, revision and quantity. The owner's Hardware Builder lists the purchased kit and included products, with order provenance and separate instances for multiple kits. |
| Installation | The user registers which purchased kit/instance was installed and where, with the actual configuration, component substitutions, SDK version and connected device identity. Purchase, shipping, manual installation reports and verified device connection remain distinct states. |
| Live operation | An installed, connected device supplies its real event log and current status to that owner's Hardware Builder. The UI identifies the installation, shows timestamps and last contact, and distinguishes waiting/offline from a working live connection. Manual notes are identified separately from device reports. |

Each kit now records component product IDs, quantities and optional
`included_with_product_id` relationships. The order snapshot includes an immutable
order-line ID and freezes each component's product ID, SKU, revision,
hardware-catalog identity, hardware revision, technical facts/caveats, quantity
per kit and total quantity. Component edits invalidate an earlier checkout
review even when the kit price and kit revision have not changed. Future
ownership registration can identify a purchased instance by
**order ID + order-line ID + unit ordinal**, including when one order buys two
identical kits. Catalog or component edits must not rewrite that purchase record.

The component catalog reconciles the builder's boards, batteries, speaker,
LCD/camera assemblies, programming cables and wall supplies. The actual fitted
camera variant remains unresolved and is stated explicitly. V25 revision and
portable power limits are recorded without silently replacing builder geometry.
Publishing a kit for checkout requires published canonical component identities;
those components can remain individually quote-only if no standalone retail
price or loose inventory is available.

The implemented inventory policy is explicit: `prepacked_kit` stock represents
complete kits, and `individual_product` stock represents separately sold units.
Buying a packed kit consumes its kit SKU only. Informational child components
do not deduct loose stock or add extra payment lines. Assembly reservations from
shared loose stock remain future work. The administrator approves kit retail
pricing separately from source-cost totals and individual retail prices.

After that foundation, add the owner hardware register and installation workflow,
then authenticated device reporting and a live log. Order history remains an
immutable purchase record as products change, components are replaced and devices
are installed, serviced or retired. Buying a kit alone must never fabricate an
installation, running firmware or device log.

## Order and payment behavior

The server produces an account-bound review of current product revisions,
quantities, stock, shipping, tax mode, terms and saved-build revisions. A purchase
requires the exact review hash and explicit acceptance of the terms. It then
reserves stock transactionally and saves immutable item/BOM/build/terms snapshots.
Subsequent edits to a build, kit or component cannot rewrite the purchased
specification. Supplier procurement data is excluded from these snapshots.

Order creation and checkout use durable request IDs. The exact provider request,
idempotency key, account-key fingerprint and expiry are saved before network I/O.
An uncertain create response can be retried with the same request. It must never
be replaced by a fresh provider request after the original expiry.

Stripe Checkout collects the final delivery address. The server supplies item
prices, quantities, currency and the configured flat shipping amount. Tax is
either calculated by Stripe for the delivery address or deliberately configured
as no tax collected by the administrator. An unconfigured tax mode blocks paid
checkout. The pre-checkout total is an estimate when Stripe calculates tax.

The initial checkout enables card payments. Signed completion/expiry events are
reconciled against the current Session and its retrieved line items. The server
checks purpose, order, buyer reference, immutable snapshot hash, live/test mode,
product IDs/revisions/SKUs, quantities, prices, currency, shipping, discount and
final total. The current PaymentIntent and charge also establish captured funds,
refunds and disputes. A success URL or browser-supplied payment status is never proof.

Stock is consumed once on verified payment. A verified expired/failed checkout
releases it once. An unpaid completion remains pending. A payment received after
stock was released goes to review instead of becoming a shippable order. Payment
state and fulfillment state remain separate. Administrators can advance verified
paid orders through preparation, ready, shipped and completed, recording real
tracking details and customer-visible notes.

Refunds issued in Stripe are reconciled into this order record. Full refunds
block further fulfillment; partial refunds and disputes require review. An older
completion event cannot restore a refunded order to paid. Consumed stock is not
automatically restocked, since a shipment may already have left. Issuing refunds
and managing physical returns remain operator actions in this first release.

Quote requests are requests for commercial review, with no payment or inventory
reservation. Their saved configuration, original request and administrator review
notes remain available to the customer and platform administrator. The `quoted`
status records a review note; this release has no structured priced offer,
quote-acceptance checkout or automatic quote-to-order conversion. To take payment,
the administrator must publish an approved purchasable product/configuration and
the buyer must create a newly reviewed cart order. Quote review does not itself
create a paid invoice or provision a device.

## Installation and operation

1. Deploy the complete branch/release, then run **Database Upgrade**. Fresh setup
   installs the same schema. Normal requests never create tables.
2. Configure the existing platform Stripe API key in `billing.stripe.secret_key`
   or `STRIPE_SECRET_KEY`. Set an explicit HTTPS `site.base_url`.
3. Register the separate `/hardware-store-webhook.php` endpoint in the same
   Stripe account and mode. Its signing secret belongs in
   `hardware_store.stripe_webhook_secret` or
   `VP3_HARDWARE_STRIPE_WEBHOOK_SECRET`, not the subscription webhook setting.
4. Subscribe to `checkout.session.completed`, `checkout.session.expired`,
   `checkout.session.async_payment_succeeded` and
   `checkout.session.async_payment_failed`, `charge.refunded`,
   `charge.dispute.created` and `charge.dispute.closed` snapshot events.
5. In Store settings, choose permitted delivery countries, the actual flat
   shipping charge, tax mode and purchase terms. Enable checkout when configured.
6. Review the seeded technical/source evidence and actual supplied revisions.
   Publish the component identities as sale or quote listings, then approve the
   canonical kit contents. Enter actual VP3 retail prices and separately counted
   loose-product/complete-kit stock before publishing intended sale listings.
7. Complete a test-mode order and verify its webhook, paid order, stock and
   fulfillment before enabling live sales. Local test doubles do not certify the
   deployment's credentials or webhook reachability.

Customer addresses and order emails are private buyer/admin records. Catalog
responses do not expose them. The store sends no purchase or shipment emails in
this release; customers check My orders. Provider receipts are controlled by the
Stripe account configuration.

## Local validation

The following checks passed on the implementation under review:

- Core storage and order behavior: **146 checks** on SQLite and native MariaDB,
  including both kit entrypoints, canonical SKU/price/stock, hidden listings and
  explicit selection between multiple listings for one kit, guarded catalog
  imports, canonical component validation, supplier privacy, component revision
  reviews and immutable component/quantity snapshots.
- Payment behavior: **148 checks** on SQLite and native MariaDB, including a
  multi-quantity canonical kit purchase with manufacturer-included components,
  later component edits, signed payment completion and kit-only stock consumption.
- Native database concurrency: two buyers competing for one available unit
  produced one reservation; a stale administrator inventory write was rejected.
- VP3 Store browser journeys: **90 checks**, including direct kit shopping,
  shared catalog/cart identity, explicit listing selection, unsaved-build return,
  lost-response recovery, technical details, component navigation, structured
  metadata/supplier editing, canonical component selectors, private-offer
  exclusion, HTML escaping, quote snapshots and 1440/768/360 px layouts.
  Anonymous requests against a separate ordinary PHP server verify that neither
  the former JSON path nor the guarded PHP seed discloses procurement data.
- Existing Hardware Builds regression: **55 PHP checks** and **29 browser checks**.
- Database Upgrade: all seven missing-store-table cases, both missing catalog
  column readiness checks and the fresh/completed-upgrade regressions passed.
- Canonical navigation contracts and CI workflow consolidation passed.

Payment tests use a local Stripe provider stub. These checks verify application
behavior, not live Stripe credentials, webhook delivery, tax-account setup,
physical hardware or a completed deployment. Hosted checks must still run on the
final pull-request revision.

Deployment packaging now requires `includes/hardware-store-catalog-v2.php` and
`includes/hardware-store-catalog-data-v1.php`. The runtime seed is guarded PHP
with no public output. Editable research JSON lives under
`tools/research/hardware-store/`, which is excluded from production archives;
the package rejects the former public JSON location. Setup/upgrade validates
the complete seed
before importing, preserves operator-edited rows, and only enriches exact
untouched original starter-kit drafts. Normal storefront requests never seed or
migrate storage. The overall catalog/sourcing readiness assessment is **8.0/10**;
the linked sourcing report records the rubric and remaining physical,
commercial and deployment conditions.

## Primary implementation references

- [Stripe Checkout Session creation](https://docs.stripe.com/api/checkout/sessions/create)
  — server-created items, shipping collection, shipping options and endpoint
  access controls.
- [Stripe fulfillment](https://docs.stripe.com/checkout/fulfillment.md?ui=full-page)
  — payment verification and repeated/concurrent fulfillment calls.
- [Stripe webhooks](https://docs.stripe.com/webhooks)
  — raw-body signature verification, repeated/out-of-order events and retries.
- [Stripe idempotent requests](https://docs.stripe.com/api/idempotent_requests)
  — identical retry parameters, durable local identities and provider key expiry.
- [Stripe Tax with Checkout](https://docs.stripe.com/tax/checkout/page)
  — delivery-address calculation and explicit account tax setup.

These are implementation sources, not a determination of which taxes or policies
apply to a particular sale. Product, shipping and tax decisions remain configured
store terms.
