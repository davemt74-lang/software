# Hardware and Store operations

Run **Admin → Database Upgrade** after extracting the full Cloud package. The upgrade adds seven tables for design snapshots, guest bag transfers, packages, payment cases, refunds, notifications and user preferences. Existing purchases, saved builds and contact details stay in place.

## Customer experience

- **Hardware Builds → Design history** compares saved configurations. Copy creates an independent build. Restore saves the selected design as a new revision. History begins with the current design at upgrade or first edit. A recorded estimate is a historical reference. Recheck costs before production.
- **VP3 Store → Settings** lets administrators enable the public storefront at `/shop.php`. It starts closed. Only published listings and public details appear. Guest bags use the current browser. Signing in and continuing to checkout combines the bag with the account cart. Prices, stock and order terms are reviewed before payment.
- **VP3 Store → My orders** shows each package, tracking details, confirmed deliveries and payment review. A customer may choose an approved owner phone for future order updates. Hardware Specialist proactive activity and existing permission controls apply. Main Feed delivery runs through the private initiative worker. Phone push depends on the phone’s notification and subscription settings.

## Operations

- A production batch created from a reviewed estimate can use matching Store component stock. An admin confirms the line and its cost. Customer reservations are protected. Release a hold before assembly or cancel the run to free unused components. Starting assembly consumes the held parts. Finished inventory still requires quality checks and approval.
- Set a base shipping rate, an extra amount for each additional item and a free-shipping threshold per country. Zero disables the threshold. Countries without a specific rule use flat shipping. Configured rates require an address when requesting a quote.
- To split an order, assign each purchased item to one package and give each package its own tracking number. Ship the packages together. Record each delivery separately. This workflow does not buy labels or poll carriers.
- Issue refunds only after reviewing the amount, affected item and reason. The admin confirmation can initiate a real Stripe refund on a configured site. For an interrupted request, recheck that refund first. After 23 hours VP3 will only check an existing receipt. Find the matching refund in Stripe and enter its refund ID. VP3 verifies the payment, order, request, amount and currency.
- Confirm the verified amount of a partial credit to resume fulfillment. Full reversals, disputes and physical returns follow their own rules. A partial adjustment preserves access for previously verified eligible devices. A provider-confirmed win can reopen an eligible order. Configure the existing signed Store webhook to receive `charge.dispute.closed` as well as dispute creation and charge refunds.

## Verification

The Store and payment PHP suites cover SQLite and MySQL. The Store browser suite includes the public storefront with disposable accounts. Fixtures simulate provider events and shipping. Confirm the intended catalog, checkout configuration, webhook delivery, phone consent and carrier tracking before public launch.
