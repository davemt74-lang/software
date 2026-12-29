// Run node tests/vp3m-media.mjs --timing for full FFmpeg decode comparisons.
import assert from 'node:assert/strict';
import {spawnSync} from 'node:child_process';
import {crc32, deflateSync} from 'node:zlib';
import {inflate, mp3Verifier, seekPlan, validateMedia} from '../assets/vp3m/media.mjs';

const media = (kind, raw, detail = null) => validateMedia([null, kind, raw.length, null, detail], raw);
const refuse = promise => assert.rejects(promise, {message: 'incomplete'});
const notes = Buffer.from('A line of credits.\n'.repeat(15));
const packed = deflateSync(notes);
assert.deepEqual(Buffer.from(await inflate(packed, notes.length)), notes);
for (const data of [
    packed.subarray(0, -1), Buffer.concat([packed, packed]), Buffer.concat([packed, Buffer.of(0)]),
    deflateSync(notes, {dictionary: Buffer.from('credits')}), Buffer.from(packed).fill(255, packed.length - 4)
]) await refuse(inflate(data, notes.length));
for (const length of [notes.length - 1, notes.length + 1, 1048577]) await refuse(inflate(packed, length));
await refuse(inflate(deflateSync(Buffer.alloc(50000)), 50000));
await media('text', notes);
await media('text', Buffer.from('\t<em>plain</em>\nActual UTF-8 音'));
for (const text of [Buffer.of(0), Buffer.of(13), Buffer.of(0xfe), Buffer.alloc(1048577, 65)])
    await refuse(media('text', text));

// Two flat green test images, generated with Pillow, at 22 by 15 pixels.
const png = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAABYAAAAPCAIAAABvD6g/AAAAGklEQVR42mNkaGCgEDAxMIwaMWrEqBGD3ggANG4Anpz2Lr0AAAAASUVORK5CYII=', 'base64');
const jpeg = Buffer.from('/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAAgGBgcGBQgHBwcJCQgKDBQNDAsLDBkSEw8UHRofHh0aHBwgJC4nICIsIxwcKDcpLDAxNDQ0Hyc5PTgyPC4zNDL/2wBDAQkJCQwLDBgNDRgyIRwhMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjL/wAARCAAPABYDASIAAhEBAxEB/8QAFQABAQAAAAAAAAAAAAAAAAAAAAb/xAAUEAEAAAAAAAAAAAAAAAAAAAAA/8QAFQEBAQAAAAAAAAAAAAAAAAAAAAb/xAAUEQEAAAAAAAAAAAAAAAAAAAAA/9oADAMBAAIRAxEAPwCKATSPAAf/2Q==', 'base64');
const image = [22, 15, 'Green swatch', null];
for (const [type, b] of [['png', png], ['jpeg', jpeg]]) {
    await media(type, b, image);
    await refuse(media(type, b, [23, 15, 'Green swatch', null]));
    await refuse(media(type, Buffer.concat([b, Buffer.of(0)]), image));
    await refuse(media(type, b.subarray(0, -1), image));
}
const marker = jpeg.indexOf(Buffer.of(255, 192));
await refuse(media('jpeg', Buffer.from(jpeg).fill(194, marker + 1, marker + 2), image));
await refuse(media('jpeg', Buffer.concat([jpeg.subarray(0, 2), Buffer.of(255, 254, 0, 2), jpeg.subarray(2)]), image));
await refuse(media('jpeg', Buffer.concat([jpeg.subarray(0, -4), jpeg.subarray(-2)]), image));
function chunk(name, bytes) {
    const data = Buffer.alloc(bytes.length + 12);
    data.writeUInt32BE(bytes.length);
    data.write(name, 4);
    bytes.copy(data, 8);
    data.writeUInt32BE(crc32(data.subarray(4, -4)), data.length - 4);
    return data;
}
const withChunks = (...chunks) => Buffer.concat([png.subarray(0, 33), ...chunks, png.subarray(-12)]);
await media('png', withChunks(chunk('IDAT', png.subarray(41, 50)), chunk('IDAT', png.subarray(50, -16))), image);
await refuse(media('png', withChunks(chunk('tEXt', notes), png.subarray(33, -12)), image));
await refuse(media('png', Buffer.from(png).fill(0, png.length - 4), image));
for (const pixels of [Buffer.alloc(1005, 5), Buffer.alloc(1004), Buffer.alloc(1006)])
    await refuse(media('png', withChunks(chunk('IDAT', deflateSync(pixels))), image));

// Silent MPEG-1 Layer III packets. Exercise every possible split within a header.
const frame = Buffer.alloc(384);
frame.set([255, 251, 148, 0]);
const mp3 = Buffer.concat(Array(401).fill(frame));
const detail = [48000, 2, 401, 200, 200, [[0, 0], [200, 76800], [400, 153600]]];
await media('mp3', mp3, detail);
for (const split of [1, 2, 3, 4, 5, 381, 382, 383]) {
    const check = mp3Verifier([null, 'mp3', mp3.length, null, detail]);
    check.push(mp3.subarray(0, split));
    check.push(mp3.subarray(split));
    check.finish();
}
for (const [offset, val] of [[0, 0], [1, 243], [2, 0], [2, 248], [3, 2], [4, 1], [6, 255],
    [76800 + 4, 1], [76800 + 2, 144], [76800 + 3, 192]]) {
    const copy = Buffer.from(mp3);
    copy[offset] = val;
    if (offset === 6) copy.fill(255, 6, 36);
    await refuse(media('mp3', copy, detail));
}
for (const suffix of ['ID3', 'APETAGEX', ' ']) await refuse(media('mp3', Buffer.concat([mp3, Buffer.from(suffix)]), detail));
const tagged = Buffer.from(mp3);
tagged.write('Info', 36);
await refuse(media('mp3', tagged, detail));
await media('mp3', tagged, [48000, 2, 401, 1152, 200, detail[5]]);
tagged.write('private', 90);
await refuse(media('mp3', tagged, [48000, 2, 401, 1152, 200, detail[5]]));
for (const seeks of [[[0, 0]], [[0, 0], [200, 76801]], [[0, 0], [200, 76800], [200, 76800]]]) {
    await refuse(media('mp3', mp3, [...detail.slice(0, 5), seeks]));
}
for (const sample of [-1, 1.5, 401 * 1152 - 400]) assert.throws(() => seekPlan(detail, sample), /incomplete/);
assert.deepEqual(seekPlan(detail, 0), {frame: 0, offset: 0, discard: 200});
assert.equal(seekPlan(detail, 210 * 1152 - 201).frame, 0);
assert.deepEqual(seekPlan(detail, 210 * 1152 - 200), {frame: 200, offset: 76800, discard: 11520});
console.log('PASS VP3M media, zlib framing, image profiles, split frames, seek table and trims');

function ffmpeg(args, input) {
    const out = spawnSync('ffmpeg', ['-nostdin', '-v', 'error', '-xerror', ...args, 'pipe:1'],
        {input, maxBuffer: 6 << 20});
    assert.equal(out.status, 0, out.error?.message || out.stderr?.toString());
    return out.stdout;
}

// Isolated, nonmusical impulses distinguish both channels and every seek from silence.
function markerFixture(rate, channels, variable) {
    const source = Buffer.alloc(rate * channels * 2 * 16);
    for (let n = 47; n < 16 * rate; n += 3091) source.writeInt16LE(23000, 2 * channels * n);
    if (channels === 2) for (let n = 286; n < 16 * rate; n += 5011) source.writeInt16LE(-12000, 4 * n + 2);
    function encode(kbps) {
        const bytes = ffmpeg(['-f', 's16le', '-ar', String(rate), '-ac', String(channels), '-i', 'pipe:0',
            '-c:a', 'libmp3lame', '-reservoir', '0', '-b:a', kbps + 'k', '-write_xing', '0',
            '-id3v2_version', '0', '-f', 'mp3'], source);
        const frames = [];
        for (let p = 0; p < bytes.length;) {
            const length = Math.floor(144000 * kbps / rate) + (bytes[p + 2] >> 1 & 1);
            frames.push(bytes.subarray(p, p + length));
            p += length;
        }
        return frames;
    }
    const frames = encode(192);
    if (variable) encode(128).forEach((v, i) => { if (i % 2) frames[i] = v; });
    const offsets = [], seeks = [];
    let size = 0;
    frames.forEach((packet, i) => {
        offsets.push(size);
        if (i % 200 === 0) seeks.push([i, size]);
        size += packet.length;
    });
    return {raw: Buffer.concat(frames), offsets, detail: [rate, channels, frames.length, 933, 712, seeks]};
}

if (process.argv.includes('--timing')) {
    const block = 262144;
    const decode = input => ffmpeg(['-f', 'mp3', '-i', 'pipe:0', '-f', 's16le'], input);
    for (const rate of [44100, 48000]) for (const variable of [false, true]) {
        const channels = (rate === 44100) === variable ? 1 : 2;
        const stride = channels * 2;
        const {raw, offsets, detail} = markerFixture(rate, channels, variable);
        const [, , frames, start, tail] = detail;
        const validator = mp3Verifier([null, 'mp3', raw.length, null, detail]);
        validator.push(raw.subarray(0, block));
        validator.push(raw.subarray(block));
        validator.finish();
        const reference = decode(raw);
        assert.equal(reference.length, frames * 1152 * stride);
        const length = frames * 1152 - start - tail;
        const boundary = offsets.findIndex(pos => pos >= block);
        assert.ok(boundary > 0);
        const points = new Set([0, length - 1, 210 * 1152 - start, 210 * 1152 - start - 1]);
        for (const f of [boundary - 1, boundary]) for (const delta of [-1, 0, 1]) points.add(f * 1152 - start + delta);
        const decoded = new Map();
        for (const t of points) {
            const {frame, offset, discard} = seekPlan(detail, t);
            assert.equal(offset, offsets[frame]);
            if (!decoded.has(offset)) decoded.set(offset, decode(raw.subarray(offset)));
            const pcm = decoded.get(offset);
            const sought = pcm.subarray(discard * stride, pcm.length - tail * stride);
            const expected = reference.subarray((start + t) * stride, reference.length - tail * stride);
            assert.ok(sought.equals(expected), 'seek and full sequential decode must agree');
        }
        console.log('PASS', rate, channels, variable ? 'VBR' : 'CBR', points.size, 'sample-exact seeks');
    }
}
