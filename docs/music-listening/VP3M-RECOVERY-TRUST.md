# Phase 7 · Offline trust and signed history

Both readers use `assets/vp3m/recovery-trust.mjs` for personal Blobs, pinned delivery ranges and digest-checked saved copies. These development checks use disposable signed records. No production witness, release authority or sales path is provisioned.

## Host contract

Supply the 32-byte Ed25519 `root` from an independently verified reader or trusted delivery. Keep a copy with the recovery software. A key on the same unverified drive as the music cannot establish trust by itself. Preserve the original signed purchase `snapshot` with the encrypted personal file. Keep the highest accepted signed snapshot separately as `retained` per approved root. A machine without prior state knows only the history it receives.

```js
const update = await recoveryTrust({root, snapshot, current: candidate, retained})
// Persist the exact accepted candidate under a per-root transactional guard.
const result = await readRecovery(file, {
    root, snapshot, current: candidate, retained, backup, secret, incident, proof
})
```

- `recoveryTrust` verifies the chain and returns the latest generation and SHA-256 fingerprint in hex. It throws on invalid history, conflicting generations or rollback. Compare the persisted version again before committing a concurrent update. Preserve the original purchase snapshot. A trust update is independent of whether a particular album opens.
- `current` defaults to `snapshot`. If retained trust is newer, pass that signed snapshot as both current and retained when opening a purchase without an update. Never silently retry against older trust after failure. Keep trusted software and backups separate from media with unknown provenance.
- `openRecovery` returns the usual provisional reader with `verify()` or a failure status. `readRecovery` completes the full walk. On success, `info.generation` describes current trust and `info.recovery` is `current`, `witness` or `device`. Persist a device grant only after the complete usable result. See the Phase 2 reader contract for the other statuses.
- Retired keys still verify earlier files. A compromised optional signer suppresses its statements. A compromised core signer blocks a new restore with `history_required` unless independently witnessed prior bytes and the corresponding signed policy are present. Never delete a working copy on failure. An existing sealed device grant from trusted private storage can reopen the same player and bound envelope without the portable secret. Do not accept device state imported from an album.
- The recovery path uses no clock, periodic renewal or network request. An offline device cannot discover newer incidents it has never received. Loss of an approved root or a compromise of that root requires independent trusted reader distribution. This procedure handles subordinate signer incidents only.

## Sidecar records

Use the existing VP3M minimal CBOR record and Ed25519 signature rules. Each complete record is limited to 4096 bytes. Digests are 32-byte SHA-256 values of the exact bytes. Times are integer Unix seconds from signed records.

| Record | Signer | Ordered body |
| --- | --- | --- |
| `recovery-proof` | Independent witness | `[1, H(root), H(purchase snapshot), H(personal file), personal byte count, observed time]` |
| `recovery-incident` | Approved trust root | `[1, H(current snapshot), witness public key, earliest unsafe time]` |

The witness must actually observe and retain the exact personal file digest before any incident. Archive its signed receipt at delivery. The incident authority must bind the earliest unsafe time across all affected core keys in the signed snapshot. Do not issue a retrospective observation based on a date inside an album. A newer incident snapshot requires a matching policy. The observer must be independent of the trust root and all role keys. Hosts can additionally pin its raw public key with `witness`.

The reader requires the observation to be at or after the purchase snapshot time and strictly before the cutoff, which cannot follow the current snapshot time. It hashes all personal bytes including the owner envelope before using the original trusted signatures. Historical recovery still needs the normal owner credential and full media verification. Optional findings always use current trust. There is no general signature exception or sale authorization.

## Reproduce

Run `node tests/vp3m-recovery-trust.mjs /path/to/stoneward` from VP3 with Node 24. The suite issues each brand's approved edition through VP3's test packer and checks both readers, including damaged and substituted records, timeline boundaries, every core role, surviving device grants and withdrawn optional claims. To generate disposable UI materials, run `node tests/vp3m-recovery-trust-fixture.mjs /private/new-directory`. Keep the synthetic credentials out of deployments.
