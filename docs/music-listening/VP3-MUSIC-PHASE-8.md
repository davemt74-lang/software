# Phase 8 and 8A · Interactive editions and signed issues

Development only. The two stores use the same protected file, reader and test issuer. Pairing, public streaming, existing non-VP3 purchases and production payment paths stay outside this change. No new production sales are authorized.

## 8.1 · What is in an edition

In [Builder](VP3M-INTERACTIVE-ALBUMS.md), prepare a single, EP or album. Pick the occurrence of a song when adding its language tab. Repeated tracks may reuse a recording and retain different lyrics. Include selected text, photos, credits, translated lyrics, a personal note and a compatible captioned film. Inspect the offline preview before freezing. Stoneward can copy eligible local material from the Living Album and gallery. Changes to the live site never modify the frozen bytes. Linked material is online only.

Reader 8 opens earlier VP3M 1.0 editions. The 1.1 video profile requires a compatible reader and H.264 playback support. It accepts the restricted MP4 profile with optional AAC-LC audio, with captions and transcript separate from the video. Keep the original audio, separate master products and any older working player. The player shows what's included under **Edition**. A damaged optional item cannot grant access, replace the audio or create a verified performance claim.

## 8.2 · Bundles and fulfillment

Freeze the edition before approving its offers. Review song order, eligible occurrences, stock, price and delivery method. A separate single needs its own edition. A QR or USB item consumes its own position. A separately included digital copy also consumes its own grant. Keep vinyl and merchandise fulfillment separate. See [the register guide](VP3-BUNDLES-PHASE-8.md). Run only private test checkouts. Retain earlier contracts and separate MP3, WAV and physical rights.

## 8.3 · Editions, credentials and corrections

These operations have different effects.

| Action | Result |
| --- | --- |
| Original retrieval | Returns the same personal file. A restore or a changed backup password does not buy a second copy. |
| Optional paid upgrade | Requires a distinct frozen edition, a qualifying prior purchase and explicit acceptance of the price. Keep both. |
| Assisted replacement | Keeps the original unit and creates a new credential generation. Keep earlier kits. An old offline file remains valid with its own matching backup. |
| Free recording correction | A protected .vp3u file adds issuer-signed history. No music, purchase, license or source file changes. |

Keep the original album, its matching protected backup and separate secret, public verification records, working reader and all update files. Import changes on open or under **Edition → Import signed corrections**. Each player import allows up to 64 files, each at most 1 MiB, with a 16 MiB total transport limit per copy. Use **Back up purchase** to export the originals. Test one album at a time with corrections. A reader cannot learn about a later correction if nobody supplies it. Retaining an older backup can preserve earlier information.

Private Music encrypts signed statements together with their original protected deliveries and authenticates the revision in the library entry. A conflicting or incomplete chain hides affected claims. Unreadable history hides recording facts and leaves intact audio available. Reopen if another window changed the history. A complete rollback of local storage cannot be detected without another independently retained record.

## 8.4 · Reader privacy

Text stays text. A signed link requires a separate review and a user click. Reviewing an address makes no request. The question handoff copies only the artist-approved question on request. Clipboard sync depends on the device. No assistant receives audio or a chat automatically. Hide details before sharing a screen. The optional display PNG omits serials, account data, file IDs, listening activity and private artwork. It cannot authenticate a purchase.

## 8A · Separate kinds of evidence

Opt into numbered issues when creating a test run. Each issue uses the authorized test distributor and is bound to its original copy. Check the signature, original number, run limit and date in **Edition**. A reprint or new credential does not change the original number. The signature makes no claim about the total copies actually printed or the current owner.

**Recording** shows eligible signed statements with scope and dates. [Recording evidence and private trials](VP3M-PHASE-8-EVIDENCE.md) describes the test-only review API, appeals, source restrictions and update format. Review remains separate from both purchase and playback.

The optional private trial accepts calibrated direct and acoustic observations. Consent, setup and isolation are operator attestations. Use only steady test passages with no backing track. A local WAV save is optional. A match requires that exact saved source in a prepared draft. The draft match cannot prove the final mix, an individual's identity or a human performance. The private draft result is temporary. Real interface timing, performer studies and independent review operations remain unqualified. No public badge, blockchain record, token, wallet or token transfer is enabled.

## Verification

Run paired suites from the VP3 checkout with the Stoneward development checkout as the peer. Use an empty temporary directory and only synthetic QA material. Retain independent publisher records with test albums.

- Generate the signed test kit with `node tests/vp3-player-fixture.mjs QA marker.mp3 --recovery --edition` using the 312-second QA signal created by the audio suite.
- Run `python3 tests/vp3-edition-pair.py ../stoneward QA` for cross-store playback, locked history, privacy, export and recovery after history damage.
- Run `python3 tests/vp3-player-audio.py ../stoneward --engine webkit --edition --sustain` for the mobile-profile audio tap. Repeat with `--bundled` to force the retained decoder.
- Run `python3 tests/vp3-cue-panel.py` and `node tests/vp3-performance-review.mjs ../stoneward` for simulated private inputs and signed test decisions.
- Run `python3 tests/vp3-windows-player.py` on Windows and follow [the preservation guide](../../tools/vp3-reader/README.md) for a separate clean-machine reboot trial.

A simulated phone cannot establish real iOS behavior. Before any release, check Files import, background playback, lock and interruption recovery on physical hardware. Validate offline Windows 11 installation, reboot and recovery under a standard account. No production signing, independent review service or paid launch is included.
