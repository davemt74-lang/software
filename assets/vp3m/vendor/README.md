# Browser streaming SHA-256 dependencies

`../stream-hash.mjs` contains the handwritten size and lifecycle adapter followed by an offline bundle. Its only exported function is `streamHash(length)`. Use it for VP3M factory and asset digest checks up to and including 268,435,456 bytes. Each upstream update receives at most 16 KiB. Small complete checks in the web player use a bounded native digest.

| Upstream package | Version | License | Included files |
| --- | --- | --- | --- |
| [hash.js](https://github.com/indutny/hash.js) | 1.1.7 | MIT | lib/hash/utils.js, lib/hash/common.js, lib/hash/sha/common.js, lib/hash/sha/256.js |
| [inherits](https://github.com/isaacs/inherits) | 2.0.4 | ISC | inherits_browser.js |
| [minimalistic-assert](https://github.com/calvinmetcalf/minimalistic-assert) | 1.0.1 | ISC | index.js |

The generator reads an existing local npm installation of these exact versions. It checks SHA-256 digests of every source and license input and places the original CommonJS file bodies in static module wrappers with fixed dependencies. It includes the MIT notice from the hash.js README and the two ISC LICENSE notices in the shipped module. No network requests, runtime package loader, generated code evaluation or installation hooks are needed.

From the repository root, verify the checked-in copy with these commands. To regenerate after review, omit `--check` from the first command.

```sh
node assets/vp3m/vendor/rebuild-hash.mjs /path/to/node_modules --check
node tests/vp3m-stream-hash.mjs
```

Verification compares bytes with Node and Web Crypto. Independent review of third-party code remains a separate release requirement.

## Large Ed25519 records

`../noble-edwards.mjs` contains the MIT license followed by the original `index.js` ESM file from [@noble/ed25519 3.3.0](https://registry.npmjs.org/@noble/ed25519/-/ed25519-3.3.0.tgz). The upstream module SHA-256 is `ab85298d5cd18c9c8809ae638d2f92dcc4632fed89593f72c4f182af54862e80`. The license travels with offline copies.

The reader selects strict verification before processing messages at or above 65,536 bytes. This keeps large signed indexes interoperable with WebKit configurations where native verification failed on the 255 MiB QA editions. Short messages use native Ed25519. Both routes require successful verification and never retry a rejected signature through another provider. No CDN, browser fetch of third-party code or revision to the signed wire format is involved.
