// Structural boundary tests. These are decoded records, never signed files.
import assert from 'node:assert/strict';
import { artistDestination, validateIndex, validateCues, validateFact } from '../assets/vp3m/schema.mjs';

const id = n => new Uint8Array(16).fill(n);
const digest = n => new Uint8Array(32).fill(n);
const caption = ['lyrics', 'Transcript', 'en', id(11)];
const start = 4000;
const playable = 500 * 1152 - 1000;
let checks = 0;

function fixture(n = 2, kind = 'album') {
    const release = ['Example', 'Test', null, '2024-02-29', 'en-US', 0, id(12), id(13), [['x', 'plain']]];
    const assets = [
        [id(10), 'mp3', 300000, digest(10), [48000, 2, 500, 700, 300, [[0, 0], [400, 240000]]]],
        [id(11), 'cues', 40, digest(11), null],
        [id(12), 'png', 64, digest(12), [1, 1, 'Picture', null]],
        [id(13), 'text', 640, digest(13), null],
        [id(14), 'fact', 100, digest(14), null],
    ];
    const storage = assets.map(([key, type, size]) => [
        key, type === 'text' ? 1 : 0, type === 'text' ? 10 : size,
        Array.from({length: Math.ceil(size / 262144)}, () => digest(3)),
    ]);
    const tracks = Array.from({length: n}, (_, i) =>
        [id(i + 100), id(5), id(6), 1, 1 + i, 'Repeat', null, id(10), [structuredClone(caption)]]);
    const children = kind === 'single' ? [] : tracks.map(([key], i) => [1, id(i + 160), id(2), id(1), key, 3]);
    const parts = [
        [id(15), id(16), 'mix', 'mix', 'documented', 48000, playable, [[id(17), id(18)]], [[0, playable, 0, playable, 'full']], []],
        [id(17), id(18), 'part', 'capture', 'declared', null, null, [], null, ['unknown']],
    ];
    const origins = [[1, id(5), id(6), id(10), 'complete', tracks.map(t => t[0]), parts]];
    const body = [1, id(3), id(4), 1, kind, release, tracks, [], assets, origins, [[id(7), id(14)]]];
    const index = [1, id(1), id(2), children, ['edition', id(8), body, new Uint8Array(64)], storage, []];
    const fact = [1, id(7), id(9), id(4), id(5), id(6), id(10), digest(10), id(15), id(16),
        [[0, 100], [100, playable]], 'matched', 'mix', null, 'comparison', 'test', 1, []];
    return {index, release, tracks, children, assets, storage, origins, parts, body, fact};
}

function end(storage) {
    return storage.reduce((p, [, , size, hashes]) => p + size + hashes.length * 16, start);
}

function validate(f) {
    return validateIndex(f.index, end(f.storage), start);
}

function bad(edit, reason = 'invalid_root') {
    const f = fixture();
    edit(f);
    assert.throws(() => validate(f), {message: reason}, String(edit));
    checks++;
}

for (const [n, kind] of [[1, 'single'], [1, 'ep'], [2, 'ep'], [40, 'album']]) {
    const f = fixture(n, kind);
    const result = validate(f);
    assert.equal(result.tracks.length, n);
    assert.equal(result.edition, f.body);
    assert.equal(result.storage, f.storage);
    checks++;
}
for (const [n, kind] of [[0, 'single'], [2, 'single'], [0, 'album'], [41, 'album']]) {
    assert.throws(() => validate(fixture(n, kind)), {message: 'invalid_root'});
    checks++;
}

for (const edit of [
    f => f.index.push(null),
    f => f.index[1] = f.index[2],
    f => f.index[4][3] = new Uint8Array(63),
    f => f.body[3] = Number.MAX_SAFE_INTEGER + 1,
    f => f.body[2] = id(0),
    f => f.index[6] = [['z', id(1)], ['a', id(2)]],
    f => f.index[6] = [['a', id(1)], ['a', id(2)]],
    f => f.index[6] = [['bad name', id(1)]],
    f => f.index[6] = [['example', new Uint8Array(4097)]],
    f => f.children.reverse(),
    f => f.children.pop(),
    f => f.children[0][1] = id(2),
    f => f.children[0][1] = f.children[1][1],
    f => f.children[0][2] = f.children[1][1],
    f => f.children[0][3] = id(9),
    f => f.children[0][5] = 1,
    f => f.tracks[1][0] = f.tracks[0][0],
    f => f.tracks[0][3] = 0,
    f => f.tracks[0][4] = 256,
    f => f.tracks[0][7] = id(12),
    f => f.release[3] = '2023-02-29',
    f => f.release[3] = '0000-01-01',
    f => f.release[5] = true,
    f => f.release[6] = id(10),
    f => f.release[7] = null, // unused text
    f => f.release[8].push(['x', 'b']),
    f => f.release[0] = '😃'.repeat(1025),
    f => f.release[0] = 'A\rB',
    f => f.release[0] = '\udfff',
    f => f.body[7].push(caption),
    f => f.body[7].push(['photos', 'Artwork', null, [id(10)]]),
    f => f.tracks[0][8] = Array(33).fill(caption),
    f => f.storage.reverse(),
    f => f.storage[0][3].pop(),
    f => f.storage[0][3][0] = id(1),
    f => f.storage[0][1] = 1,
    f => f.storage[3][2] = 9,
    f => f.storage[3][2] = 640,
    f => f.assets[0][4][0] = 32000,
    f => f.assets[0][4][1] = 3,
    f => f.assets[0][4][3] = 8193,
    f => f.assets[0][4][5] = [[0, 0], [401, 100000]],
    f => f.assets[0][4][5] = [[0, 0], [99, 90000]],
    f => f.assets[0][4][5] = [[0, 1], [400, 200000]],
    f => f.assets[0][4][5] = [[0, 0], [100, 200], [200, 199]],
    f => f.assets[0][4][5] = [[0, 0], [100, 300000]],
    f => f.assets[2][4] = [4096, 2049, 'Artwork', null],
    f => f.assets[2][4][2] = '',
    f => f.assets[4][4] = 'not null',
    f => f.origins.pop(),
    f => f.origins.push(f.origins[0]),
    f => f.origins[0][5].reverse(),
    f => f.origins[0][3] = id(8),
    f => f.parts[0][7][0][1] = id(8),
    f => f.parts[0][7].push([id(17), id(18)]),
    f => f.parts[1][7].push([id(15), id(16)]),
    f => f.parts[1][0] = id(15),
    f => f.parts[0][5] = 384001,
    f => f.parts[0][6] = null,
    f => f.parts[0][8][0][1]++,
    f => f.parts[0][8][0][3]++,
    f => f.parts[1][8] = [[0, 1, 0, 1, 'input']],
    f => f.parts[0][9].push('α'.repeat(129)),
    f => f.body[10] = [],
    f => f.body[10].push([id(19), id(14)]),
]) bad(edit);

for (const edit of [
    f => f.index[0]++,
    f => f.index[4][0] = 'job',
    f => f.body[7].push(['external', 'Hidden', null, null]),
    f => f.assets[0][1] = 'video',
]) bad(edit, 'unsupported');

for (const tag of ['i-klingon', 'x-test', 'zh-cmn-Hans-CN', 'en-u-ca-gregory', 'sl-rozaj-biske-1994-x-a']) {
    const f = fixture();
    f.release[4] = tag;
    f.index[6] = [['optional-1', new Uint8Array(4096)]];
    validate(f);
    checks++;
}
for (const tag of ['en_US', 'en-x', 'i-bad', 'en-a', 'αα', 'el-', 'en-u-ab-U-cd', 'sl-rozaj-ROZAJ']) {
    bad(f => f.release[4] = tag);
}

const f = fixture();
for (const delta of [-1, 1]) {
    assert.throws(() => validateIndex(f.index, end(f.storage) + delta, start), {message: 'invalid_root'});
    checks++;
}
const many = fixture(8);
for (const track of many.tracks) track[8] = Array(32).fill(caption);
validate(many);
many.body[7].push(['notes', 'One extra', null, id(13)]);
assert.throws(() => validate(many), {message: 'invalid_root'});
checks++;

// Video lives in the signed parent and its captions use milliseconds.
function film(f) {
    const detail = [32, 32, 1000, 'Silent signal', [[0, 500, 'Cue 1'], [500, 980, 'Cue 2']]];
    f.assets.push([id(88), 'mp4', 1500, digest(88), detail]);
    f.storage.push([id(88), 0, 1500, [digest(2)]]);
    f.body[7].push(['video', 'Film', 'en', id(88)], ['notes', 'Page 1', 'en', id(13)],
        ['notes', 'Page 2', 'en', id(13)], ['custom', 'Album notes', null, [['Theme', 'Unknown']]]);
    return detail;
}
const interactive = fixture();
film(interactive);
validate(interactive);
for (const mutation of [
    (d,f) => f.body[7][0][2] = null,
    (d,f) => f.tracks[0][8].push(f.body[7][0]),
    (d,f) => f.body[7][0][3] = id(10),
    d => d[0] = 1921,
    d => d[2] = 300001,
    d => d[3] = '',
    d => d[4][0][1] = 501,
    d => d[4][1][1] = 1001,
    d => d[4][0][2] = 'x'.repeat(513),
    d => d[4][1][2] = '\0'
]) bad(f => mutation(film(f),f));
for (const unsafe of ['javascript:prompt()', 'file:///a', 'http://example.org', 'https://127.0.0.1',
        'https://a.local', 'https://member:secret@example.org', 'https://example.org/?id=123',
        'https://example.org:8888', 'https://example.org/#external', 'https://example.org\\@x.org']) {
    assert.equal(artistDestination(unsafe), null);
    checks++;
}
assert.equal(artistDestination('https://example.org/artist').hostname, 'example.org');

const long = fixture(4);
long.assets[0][4] = [48000, 2, 300000, 0, 0, Array.from({length: 750}, (_, i) => [400 * i, i * 400])];
validate(long); // four plays of exactly two hours
long.tracks[4] = [id(104), ...long.tracks[0].slice(1)];
long.children.push([1, id(164), id(2), id(1), id(104), 3]);
long.origins[0][5].push(id(104));
assert.throws(() => validate(long), {message: 'invalid_root'});
checks++;

validate(f);
const cues = [[0, 1, '<img>'], [1, playable, '😃']];
assert.equal(validateCues(cues, f.index, id(11)), cues);
for (const invalid of [[], [[-1, 1, 'x']], [[0, 0, 'x']], [[0, 8, 'x'], [7, 9, 'y']],
        [[0, playable + 1, 'x']], [[0, 1, '\0']], Array(4097).fill([0, 1, 'x'])]) {
    assert.throws(() => validateCues(invalid, f.index, id(11)), {message: 'invalid_root'});
    checks++;
}

assert.equal(validateFact(f.fact, f.index, id(14)), f.fact);
for (const [key, value] of [[1, id(2)], [2, id(0)], [3, id(3)], [5, id(2)], [7, digest(5)], [8, null],
        [9, id(8)], [10, null], [10, [[1, 3], [2, 4]]], [10, [[0, playable + 1]]], [11, 'human'], [17, Array(33).fill('x')]]) {
    const fact = f.fact.slice();
    fact[key] = value;
    assert.throws(() => validateFact(fact, f.index, id(14)), {message: 'invalid_root'});
    checks++;
}

const opaque = fixture();
opaque.origins[0][4] = 'unknown';
opaque.origins[0][6] = [[id(15), id(16), 'mix', 'unknown', 'unknown', null, null, [], null, ['unknown']]];
validate(opaque);
assert.throws(() => validateFact(opaque.fact, opaque.index, id(14)), {message: 'invalid_root'});
checks++;
console.log('PASS VP3M index, nested identities, asset budgets, origin lineage, cue and fact bindings', checks);
