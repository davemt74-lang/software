# Assisted credential replacement for VP3 and Stoneward

This rehearsal uses the shared [private distribution register](VP3-DISTRIBUTION-PHASE-4.md) and the VP3 test worker. Keep production sales disabled. No account link, pairing change, payment or periodic renewal is involved.

## Listener steps

1. **Prefer offline recovery.** Open the personal file in a retained player with its trust evidence, matching backup and separate secret. This works without either store. If the file is missing but the backup still works, return to the issuing claim page with the unit ID or saved retry file. An ordinary retry must return the exact earlier bytes.
2. **Save the private receipt** after a successful claim or retry. Its filename records the unit and credential version. Store it separately from your offline kit. A listener who first claimed before this feature can resume with the existing backup to obtain a receipt.
3. **If the credential is lost**, ask the private test operator to verify you independently. Do not send your receipt, file, secret, backup or private key to the operator. Receive the one-use approval through a separately verified channel.
4. On your own device, enter the unit ID at the issuer's claim page. Choose **This is my private device → Lost your listener credentials?** Paste the receipt contents and operator approval. Prepare a fresh backup, or reuse the newer backup you already created for a different unit held by this listener. Save and reopen the requested items before confirming.
5. Save the replacement personal file and new receipt. Check offline playback before retiring any earlier copies. Repeat separately for every affected unit. One replacement cannot authorize another unit. The earlier offline kits keep working with their own credentials.

If confirmation is interrupted, try **Use existing backup** with the saved new credential and unit ID. The register records the authorized replacement before generating media, allowing that listener to resume a pending issue. If approval never completed, retry the assisted flow while the approval is valid. A saved retry file alone cannot authorize either operation.

## Private operator procedure

Use only the configured private rehearsal environment. Verify the **original recipient** using independent evidence through a previously established trusted channel. A purchaser, invoice, service reference, physical item, device pairing or contact supplied by the requester cannot establish that on its own. Decline if the evidence is unavailable. This is a manual verification step. The software does not authenticate the operator's external channel.

On the trusted issuer host with the original register configured, substitute the actual test identifiers in this command.

```sh
php tools/vp3-recovery.php --recipient-verified UNIT ORDER
```

The command requires filesystem access to the private register. It has no HTTP counterpart. Protect its output. Give the approval only to the independently verified recipient. Each approval expires after 15 minutes, supersedes a previous approval for the unit and is consumed once. The service verifies both proofs again at confirmation, together with the fresh private-key challenge. This expiry applies only to the approval. Personal files have no renewal interval.

The test register accepts claimed, settled digital, QR and USB positions. It refuses paused assistance, unopened stock, sealed collectors, refunds, disputes and other holds except loss. These restrictions apply to new assisted replacements. Existing offline kits remain unaffected.

## Retention and limits

The register preserves the original order, listener, master factory bytes, signed edition, rights, unit and nested file IDs. It links each replacement to the prior delivery digest. The original stays in the unit's personal directory. Each replacement has a separate directory indexed by credential version. Preserve all generations and the database together. An older online ticket cannot fetch a new generation. A damaged retry stays blocked until the exact saved bytes are restored.

A shared private register enables credential reuse across storefronts. Independent issuers cannot infer that relationship. Online assistance cannot work after issuer shutdown or recover a listener with no remaining proof. It cannot recall offline copies. Test keys, manual operator assurance and local storage are unsuitable for production use.

The issuer covers the original sealed VP3M 1.0 MP3 edition only. It stops replacement on extra files in the unit or personal archives, including update and witness sidecars, or explicit update references in the archive indexes. Preserve the complete inventory for review. There is no approved-update writer, automatic resealing, incident authority or independent witness issuance in this test register. A proof for an earlier file cannot be transferred to different bytes. Material stored only on a listener device or outside the register cannot be detected. Retain it separately with its matching original. See [offline trust and signed history](VP3M-RECOVERY-TRUST.md).

Run from the VP3 checkout with a sibling Stoneward checkout. The tests use disposable orders, synthetic audio and fresh local browser profiles.

```sh
node tests/vp3-fulfillment-races.mjs ../stoneward
python3 -B tests/vp3-dispatch-pair.py ../stoneward
```
