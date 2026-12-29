// Compare the bundled incremental adapter and the portable fallback against
// Node's native digest. Use independent data and interleaved object lifetimes.
import assert from 'node:assert/strict'
import {createHash} from 'node:crypto'
import {readFile} from 'node:fs/promises'
import {resolve} from 'node:path'
import {fileURLToPath} from 'node:url'
import {fileHashes} from '../assets/vp3-player/fast-hash.mjs'
import {streamHash} from '../assets/vp3m/stream-hash.mjs'
const source=fileURLToPath(new URL('../assets/vp3-player/fast-hash.mjs',import.meta.url))
const text=await readFile(source,'utf8')
assert.equal(text,await readFile(resolve(process.argv[2],'assets/vp3-player/fast-hash.mjs'),'utf8'))
const umd=text.slice(text.indexOf('/*!'),text.indexOf('/*!')+18616)
const sha=bytes=>createHash('sha256').update(bytes).digest('hex')
assert.equal(sha(umd),'ed7f5896b41aba98909ab143264c5b2ae5c81abf2e47f08dd2d1c0d02ce623de')
const bytes=Buffer.alloc(13*1048576+17)
for(let k=0;k<bytes.length;k++) bytes[k]=(k*43+k%287)%255
const progress=[]
const create=await fileHashes(bytes.length,()=>assert.fail('unexpected fallback'),p=>progress.push(p))
const a=create(bytes.length),b=create(bytes.length-2)
for(let i=0;i<bytes.length;i+=262144) {
    a.update(bytes.subarray(i,i+262144))
    b.update(bytes.subarray(i,Math.min(i+262144,bytes.length-2)))
}
assert.equal(Buffer.from(b.digest()).toString('hex'),sha(bytes.subarray(0,-2)))
const c=create(bytes.length)
c.update(bytes)
assert.equal(Buffer.from(a.digest()).toString('hex'),sha(bytes))
assert.equal(Buffer.from(c.digest()).toString('hex'),sha(bytes))
assert.equal(progress.at(-1),100)
assert.throws(()=>c.digest())
assert.throws(()=>b.update(bytes))
assert.throws(()=>create(bytes.length).digest())
assert.throws(()=>create(bytes.length-8).update(bytes))
assert.throws(()=>create(268435457))
const wasm=globalThis.WebAssembly
try {
    globalThis.WebAssembly=undefined
    const {fileHashes:portable}=await import('../assets/vp3-player/fast-hash.mjs?portable')
    const fallback=await portable(bytes.length,streamHash)
    const h=fallback(bytes.length)
    h.update(bytes)
    assert.equal(Buffer.from(h.digest()).toString('hex'),sha(bytes))
} finally {globalThis.WebAssembly=wasm}
console.log('PASS paired bundle digest, native reference, two interleaved hashes, reuse, length failures and no WebAssembly')
