// One-shot platform results and the incremental adapter must agree on every byte.
import assert from 'node:assert/strict';
import {createHash, webcrypto} from 'node:crypto';
import {streamHash} from '../assets/vp3m/stream-hash.mjs';

const hex = bytes => Buffer.from(bytes).toString('hex');
const lengths = [0, 1, 3, 55, 56, 63, 64, 65, 119, 120, 127, 128, 129,
    16383, 16384, 16385, 262143, 262144, 262145, 16777217];
const sizes = [1, 54, 2, 64, 4033, 16384, 262144, 262160];
for (const length of lengths) {
    const data = new Uint8Array(length);
    for (let i = 0; i < length; ++i) data[i] = ((i >>> 8) ^ (i * 37) ^ (i >>> 16)) & 255;
    const expected = createHash('sha256').update(data).digest('hex');
    assert.equal(hex(await webcrypto.subtle.digest('SHA-256', data)), expected);
    const whole = streamHash(length);
    const increment = streamHash(length);
    whole.update(data);
    increment.update(new Uint8Array(0));
    for (let start = 0, i = 0; start < length; ++i) {
        const end = Math.min(start + sizes[i % sizes.length], length);
        const block = data.subarray(start, end);
        increment.update(block);
        block.fill(0); // Reader clears each decrypted block after processing.
        start = end;
    }
    const actual = increment.digest();
    assert(actual instanceof Uint8Array);
    assert.equal(actual.length, 32);
    assert.equal(hex(actual), expected);
    assert.equal(hex(whole.digest()), expected);
    assert.throws(() => increment.digest());
    assert.throws(() => increment.update(data));
}
for (const length of [null, -1, 1.5, '123', NaN, 268435457]) assert.throws(() => streamHash(length));
const maximum = streamHash(268435456);
assert.throws(() => maximum.digest());
const short = streamHash(2);
short.update(Uint8Array.of(1));
assert.throws(() => short.digest());
assert.throws(() => short.update(Uint8Array.of(2)));
for (const invalid of [null, 'a', [1], new Uint16Array(1), Uint8Array.of(1, 2)]) {
    const state = streamHash(1);
    assert.throws(() => state.update(invalid));
    assert.throws(() => state.digest());
}
console.log('PASS', lengths.length, 'SHA-256 sizes including 16 MiB + 1, one-shot and split updates, exact lengths and lifecycle');
