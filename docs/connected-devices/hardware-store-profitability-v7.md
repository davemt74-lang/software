# Store sales, costs and replenishment

Deploy the full Cloud ZIP, then run **Admin → Database Upgrade**. The upgrade adds private planning, expense and alert history tables and an index on paid orders. It preserves products and existing customer records. No additional worker, device firmware, payment credential or external service is required.

In **Agent Chat → VP3 Store → Manage catalog → Sales dashboard**, select live or test payments. The default uses live mode if the store has live credentials or live payment history. Platform administrators can also open the dashboard from **Manage orders** and **Production and sales**. Only the signed-in administrator can read and edit their private cost inputs. Customer receipts and the public shop do not contain these details.

## Reading the numbers

- Results include verified USD purchases shipped or completed, grouped by the original payment day in UTC. A change to an older order updates its original period. The preceding comparison period has the same number of calendar days. The current day is partial.
- Merchandise revenue deducts confirmed item credits first. Other verified credits apply to remaining product values proportionally, then shipping, then tax. Enter any known shipping or tax share under **Record actual costs**. This classifies existing credits and cannot send money. Remainder cents are allocated deterministically.
- Report revenue adds net shipping and excludes tax. Net profit subtracts recorded production cost, replacements, fees, postage, extra packaging, extra labor and service expenses. Margin uses net merchandise sales as its denominator. For example, two $149 devices with a $5 credit, $231.69 of production costs and $9.24 of fees earn $52.07 at 17.8% if shipping breaks even.
- A full refund or lost dispute removes the sale value and retains costs for goods already shipped. An open dispute or missing product cost prevents reporting a complete profit. A won dispute preserves verified credits. Inventory and customer access are unchanged by reporting.
- A **Record actual costs** entry covers the entire order, even from a single-product view. Enter total processing fees, actual postage and costs outside the original batch. Enter kit and component costs per unit. An explicit zero is different from a blank. Blank postage uses the original shipping charge. Blank processing fees use the original batch or plan fee per unit. Shared expenses and shipping follow the original merchandise value. Plan changes can revise unrecorded historical estimates.
- **Production and sales** remains an all-time manufacturing and service view including test sales. Use the dashboard filters to isolate live results.

## Decisions and alerts

Open a product and choose **Edit planning assumptions**. Set supplier lead days, build days, a stock buffer, optional confirmed supply, cost, processing rate, fixed fee and target margin. The initial margin target is 30% and the buffer is seven days. Confirm an available count when saving or clear it to use the catalog. Counts older than 30 days and future observations are ignored. The highest available single supplier balance is used to avoid double-counting the same stock. Verify availability before buying.

Stock cover uses unreserved stock and the last 30 days of shipped sales, excluding reversals and open disputes. At the reorder point, the proposed quantity covers supply time, build time, buffer and 30 additional selling days. Unknown stock or no recent demand cannot establish a depletion date. Compare supply with the proposed quantity to see any shortfall.

Price guidance includes unit costs, recent per-unit credits, replacement costs and fulfillment overages. It finds the first whole cent that meets the target after rounded processing fees. When sales slow and inventory is available, it suggests testing the target. Stronger demand or tight stock favors retaining a price already above target. The dashboard cannot change catalog prices, place orders or alter stock.

With Hardware proactive mode, Store notifications and private initiative delivery enabled, eligible administrators receive a link in their existing private Main Feed. The specialist checks live, published products for losses, a margin decline of at least three percentage points, replenishment needs or profitable sales growth. Business alerts follow higher-priority hardware notices. Delivery is limited to one per administrator in 24 hours and one per product and topic in seven days. Business alerts bypass the connected-phone delivery queue. Test sales cannot produce these messages.

## Verification

Run the Hardware Store, Store Payments and Hardware Specialist PHP suites and the Store browser suite. The fixtures use simulated payments and local data. They exercise mixed-cart refunds, serial replacements, dispute outcomes, physical shipment costs, private records, time windows, pricing, supplier data, alert limits and the administrator and customer views.
