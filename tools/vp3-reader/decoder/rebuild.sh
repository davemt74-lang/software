#!/bin/sh
# Run inside the checkout or preservation kit. No network access is necessary.
set -eu
cd "$(dirname "$0")"
printf '%s  %s\n' fd0653dd2fc64a508013bf1069259a1d83dd225ebbebc2971295f1249603bd4e minimp3.h | sha256sum -c -
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
clang-19 --target=wasm32-wasi --sysroot="${SYSROOT:-/usr}" -O3 -mbulk-memory \
    -fno-strict-aliasing -nostdlib -Wl,--no-entry,--export=input,--export=output,--export=frame,--strip-all,--max-memory=1179648 \
    -o "$tmp/decoder.wasm" decoder.c
sha256sum "$tmp/decoder.wasm"
# Set MODULE when the preservation kit places the reader assets elsewhere.
node --input-type=module - "$tmp/decoder.wasm" "${MODULE:-../../../assets/vp3-player/offline-decoder.mjs}" <<'JS'
import {readFileSync} from 'node:fs'
import assert from 'node:assert/strict'
const data=readFileSync(process.argv[2])
const wasm=await WebAssembly.compile(data)
assert.deepEqual(WebAssembly.Module.imports(wasm),[])
const existing=readFileSync(process.argv[3],'utf8').match(/^const wasm='([^']+)'$/m)
assert.ok(existing && data.toString('base64')===existing[1],'Decoder differs from bundled bytes')
console.log('Verified embedded decoder with zero imports')
JS
