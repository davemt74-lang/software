# VP3 and Stoneward recording evidence and private trials

This development profile keeps three decisions separate. A signed issue identifies one copy in a run. A signed recording fact describes one approved rendition or contribution. A private review concerns one specific performed passage. None grants listening rights, requires a network check, changes an owner or enables production sales.

## Recording facts

Both readers display eligible policy 1.0 findings only after verifying the approved edition, the rendition bytes and an independently trusted evidence signature. The match key includes the recording ID, revision, audio asset and rendition digest. A part claim also includes the part ID, revision and role. Repeated album occurrences share the same eligible findings but retain their distinct tabs.

A declaration records what was supplied. A capture log covers only documented capture within the mapped passage. A test render comparison needs a complete origin and documented input paths. A known contribution in a partial mix can retain its declaration or capture record. Ambiguity, unknown methods or invalid signatures withhold the affected finding. No role confers identity or whole-song human status. Static liner notes remain ordinary edition content.

## Corrections beside the purchase

Keep the original personal `.vp3`, its `.vp3b` backup and the separate owner secret. Retain all available `.vp3u` files with the archive. A fresh installation can recover the audio without any corrections. It cannot discover new corrections, a withdrawal or a later compromise while disconnected.

Every transport frame has the eight bytes `56 50 33 55 01 00 00 00`, a fresh 32-byte HPKE encapsulation and authenticated ciphertext with a 16-byte tag. It uses the existing owner suite, the context `VP3/1/update` followed by the original factory binding and the prefix plus the original 48-byte header as authenticated data. The canonical CBOR plaintext is `[1, binding, signedUpdates]`. Each signed update uses the installed evidence namespace and the body below.

```
[1, issuer, edition, originalStatement, originalSignedFactDigest,
 serial, previousDigest, issued, state, signedReplacementOrNull, reasonOrNull]
```

- Serial one starts at the signed fact digest. Later entries refer to the previous signed update digest. Timestamps cannot move backward.
- A corrected fact needs a new statement ID and its own signature. It preserves issuer, rendition, part, role, result, method, policy and exclusions. Coverage can shrink within an existing interval. An untimed declaration stays untimed.
- Exact duplicates have no effect. A missing serial suppresses the affected statement until the missing history arrives. Conflicting signed branches remain disputed. A disputed or withdrawn statement stays out of current credits. Preserve all signed rows when exporting.
- A frame holds 1–64 changes and at most 1 MiB. One review accepts at most 1,024 files plus retained bundles in total, 8,192 changes and 16 MiB. A capacity error leaves previously saved history intact.
- Reject malformed or unrelated input without changing the album. Reissue rechecks the register and wraps its complete history for the new recipient key. Old portable files remain usable with the old backup. An old correction file cannot be opened under the replacement key.

A caller with a fully verified album can use the shared reader API.

```js
import {reviewUpdates,exportUpdates} from './assets/vp3m/corrections.mjs'
const merged = await reviewUpdates(album, {records:retained, files, backup, secret})
await saveInProtectedLibrary(merged.records)
const transports = await exportUpdates(album, merged.records)
```

Here `saveInProtectedLibrary` denotes the host's protected local storage. `records` contains signed clear bundles. Never distribute those buffers or cache the secret. Supply retained records on every open and save only after complete validation. The exported byte arrays are encrypted portable files. The VP3 test worker in `tools/vp3m/updates.mjs` serves both publishing adapters.

## Numbered issues

The optional protected `vp3.issue.1` extension holds a distribution signature over `[1, unit, edition, digestOfSignedEdition, run, number, total, issued]`. The test limit is 100 copies. A wrong subject, untrusted signer or damaged card suppresses the issue details. Reissuing the owner envelope preserves the original card. A card attests to the assigned number within the declared run. It cannot establish how many items were delivered or whether off-platform copies exist.

## Private review desk

The Node-only `tools/vp3m/performance-review.mjs` accepts test cases only. It has no sales, evidence-signing, publishing, wallet or listener endpoint. Use a trusted host to load an authenticated roster and check training, conflicts of interest and authority. Applicants must never choose the reviewer keys. Each principal has an opaque 32-character lowercase hexadecimal ID and a public Ed25519 KeyObject. Each reviewer also requires `trained` and `independent` set to true. The seller and performer fields carry IDs. The witness, applicant and at least two trained reviewers must have distinct keys and principal IDs.

Use this pattern from a trusted worker. The separate signers receive only their own request. `requestSignature` represents the authenticated signer's verification and approval step. Never send private keys to this module.

```js
import {openReview} from './tools/vp3m/performance-review.mjs'
const desk = openReview({
    environment:'test', applicant, seller, performer, witness, reviewers
}, {
    edition, track, revision, part, partRevision, digest, evidence,
    samples:96000, start:24000, end:48000, role:'voice',
    edits:['comping','tuning'], inspection:true, display:true
})
async function send(principal, type, details={}) {
    const action = {actor:principal.id, type, issued:Math.floor(Date.now()/1000), ...details}
    const signature = await requestSignature(principal, desk.payload(action))
    return desk.apply(action, signature)
}
try {
    await send(applicant,'submit')
    await send(witness,'witness',{account:'observed'})
    await send(reviewers[0],'decide',{outcome:'deny', reason:'scope', checks:firstAssessment})
    await send(applicant,'appeal',{reason:'scope'})
    const final = await send(reviewers[1],'decide',secondAssessment)
    // final.publicClaim is always false, including when final.state is 'supported'.
} finally {
    desk.close()
}
```

The IDs identify an exact edition, recording and part revision. `digest` and `evidence` are 64-character hexadecimal digests of the release audio and private evidence inventory. The range uses sample indices with an exclusive end. The only supported roles are `voice`, `instrument` and `played-controller`. Keep programmed parts, replacements, generated material, derivatives and whole mixes outside this test. Each signature binds the case, scope, roster, policy, action and prior receipt. Requests expire after five minutes.

An independent reviewer must personally assess every required check. The test in `tests/vp3-performance-review.mjs` in VP3 lists the exact fields and denial paths. Positive support requires authority, consented credit, declaration, original takes, session history, timing, corroboration, resolved conflicts, disclosed edits, approved bounce, exact release, no substitution and independence. A contrary witness blocks support. Uncertainty routes to a different reviewer and unresolved uncertainty withholds the finding. The applicant can appeal a first decision or withdraw consent. Closed sessions reject further actions.

The desk checks signed decisions. It cannot determine whether an assertion is truthful. Keep identity documents, private evidence and reviewer notes in a separate controlled process. All review state is in memory. Close it on session end or permission withdrawal. Durable case retention, real reviewer enrollment, privacy operations, evaluation on rights-cleared recordings and any public claim require separate qualification.

## Private cue experiment

The builder offers a local rehearsal and a separate two-input trial. Calibrate the direct and room observations, confirm permission and follow the visual cue. A deliberate save writes a mono WAV for the direct channel. The room channel contributes temporary measurements only. Preparing the selected WAV in the builder is a separate action. One matching prepared track can show a provisional private result. Removing that track, adding a duplicate, replacing the source ID or changing the prepared digest withholds it. Only restoration of the exact previously bound source and rendition can recover the result. Closing the panel discards the trial.

A match relies on the stated setup. It does not prove independent microphones, identity, human origin or a final released rendition. The trial cannot issue a certificate, affect a review, publish a badge or influence playback. Keep real participant sessions and launch evaluation separate from generated calibration examples.

## Repeatable checks

Run the paired tests from VP3 with Node 24, supplying the Stoneward checkout. Run the browser test from each checkout with Playwright Chromium, FFmpeg and Node 24.

```sh
node tests/vp3m-updates.mjs ../stoneward
node tests/vp3-performance-review.mjs ../stoneward
node tests/vp3m-recovery-trust.mjs ../stoneward
node tests/vp3m-pair.mjs ../stoneward
python3 -B tests/vp3-cue-panel.py
```

The paired fixture uses disposable authorities and silent media. The panel test uses synthetic stereo calibration markers on localhost with the real AudioWorklet and the local audio preparer. It exercises permission refusal, simulated faults, direct-only WAV export, exact source matching, ambiguous duplicates and removal. It never asks for a physical microphone. These checks do not qualify physical recording setups or public claims.
