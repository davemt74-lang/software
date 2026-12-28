# Stoneward sponsored film pilot

The default has no VP3 funding link. Stoneward's own provider caps remain active. Where an operator links a placement, both budgets must authorize the job. The provider bills its configured account. The separate VP3 ledger tracks a USD allocation that an operator has funded externally. It cannot collect funds, transfer money, pay royalties or prove a product appeared on screen.

## Dry run

Open **DDD → Campaign rehearsal**. All scenarios use invented figures. Checking **Compare with VP3** sends the scenario name and ordinary site authentication. The separate music statement tests a disputed split, repeated messages and a late correction. Rehearsals cannot issue rewards or request rendering.

## Optional pilot

1. Upgrade the VP3 music provider schema and verify the Stoneward site. Confirm a funding agreement and reserve funds externally first. Do not reuse funding across allocations.
2. Create the Stoneward partnership. Find the partnership ID and creative revision in **Campaign rehearsal → Production allocations and receipts**. Verify the site UUID, workspace, exact origin, environment and creative with the operator.
3. On VP3's command line, use the trusted operator account. Store approval input outside the web root. Replace all example IDs, use a unique funding receipt reference and set a future expiry as Unix seconds. All currency amounts are integer USD cents. The quote is held before work, the price settles only for a ready film, and the cap is the dedicated funded amount.

```json
{
  "approved": true,
  "funding": "external_receipt_0001",
  "site": "322ef824-a3d8-4c66-b166-af87b35c31b7",
  "workspace": 1,
  "origin": "https://artist.example",
  "environment": "production",
  "partner": "aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa",
  "revision": "bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb",
  "quote": 120,
  "price": 95,
  "cap": 12000,
  "expires": 1893456000
}
```

```sh
php scripts/music-film-grant.php approve < /private/approval.json > /private/grant.json
php scripts/music-film-grant.php report < /private/grant.json
```

Enter the returned grant ID in **Production allocations and receipts** to explicitly link the partnership. To pause new work while preserving existing obligations, run the command below. Editing a creative or rotating credentials requires fresh review. Never reroute outstanding receipts to a different site.

```sh
php scripts/music-film-grant.php pause < /private/grant.json
```

## Reconcile

Configure Stoneward's public base URL for the catalog cron worker. Alternatively, use **Reconcile pending receipts** in production controls. Each call sends at most three pending outcomes. A review keeps the full hold. A known rejection releases the hold while retaining separately recorded provider usage. A completed film settles once, independent of playback or reward use. Compare VP3 report totals with individual Stoneward receipts and the original vendor invoices. Provider credits and writer token counts use separate units and may be estimates.

Investigate missing acknowledgements, old holds, review outcomes and mismatched totals before approving new funds. Check vendor task IDs with the original provider. A lost response is never permission to submit a second render. Uncertain balances require operator review. There is no automatic financial release on timeout. Pause the allocation before rollback. Preserve both databases and pending receipts. Existing earned vouchers retain their terms.
