# Browser streaming SHA-256 dependencies

`../stream-hash.mjs` contains the handwritten size and lifecycle adapter followed by an offline bundle. Its only exported function is `streamHash(length)`. Use it for VP3M factory and asset digest checks up to and including 268,435,456 bytes. Each upstream update receives at most 16 KiB. The browser continues to use platform cryptography for other operations.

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
