# Offline HomeServer reader comparison

Use a Linux QA host with libmpg123.so.0, the pinned HomeServer Python
dependencies and trusted checkouts of both development branches. Set
`NATIVE` to the absolute path of the HomeServer checkout. Run at the VP3
source root with the HomeServer virtual environment active.

```sh
git rev-parse HEAD
git -C "$NATIVE" rev-parse HEAD
python -B tests/homeserver-vp3-cross-read-r7.py "$NATIVE"
```

Record both commits and both JSON lines from the same clean run. Any
disagreement fails the command. A missing decoder or absent sibling
checkout is a missing comparison. The Cloud workflow alone cannot attest
to it.

The comparison uses temporary publisher, distributor, owner, purchase and
evidence credentials. The fixture generator constructs separate VP3 and
Stoneward examples with synthetic impulses. No real purchase, user file,
music, endpoint or network access is required. No listener secrets or PCM
leave the test. The legacy VP3P rehearsal reader remains separate from
VP3M 1.0 personal purchases.

## What the cases measure

* The HomeServer reader and an independently coded, in-memory test reader
  open the same fixture. They compare seal and ownership outcomes, asset
  digests, cue data, unit, ordered occurrence IDs, localized damage and
  correction results. The readers share PyCryptodome HPKE. The comparison
  implements separate canonical record parsing and uses PyCryptodome
  instead of the HomeServer AES-GCM and Ed25519 backend.
* For constant and variable bit rates, libmpg123 sequentially decodes
  decrypted markers. The harness compares HomeServer PyAV output on both
  occurrences at ten starts each, including the first encrypted block
  boundary, seek entry and final sample. Counts and peak positions must
  agree, with at most two signed 16-bit levels of difference per sample.
* Additional cases cover 0, 1, 2, 40 and 41 occurrences, owner and grant
  mismatches, truncation, padding, unsupported records, optional extensions,
  typed assets, child order, evidence forks and signed corrections.
* Run the native `tests/owned_music_limits_r7.py` separately for full-size
  signed 64 MiB and 256 MiB staging, interruption and retry. The independent
  test reader deliberately caps its in-memory fixture at 8 MiB.

The 110 comparisons per publisher are format checks. The roadmap's 100
product checks cover additional responsibilities including issuance,
fulfillment, real orders, physical devices, clean recovery, distribution
authority and independent approval. An alternate test reader cannot stand
in for the released Stoneward or VP3 clients. Production trust and sales
remain disabled. Never install fixture credentials.
