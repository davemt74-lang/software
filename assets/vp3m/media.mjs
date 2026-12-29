// VP3M 1.0 §§5–8. Validate authenticated bytes before handing them to a decoder.
// Callers own block authentication, digests and the album-wide resource budgets.
const MiB = 1048576;
const samples = 1152;
const bitrates = [0, 32, 40, 48, 56, 64, 80, 96, 112, 128, 160, 192, 224, 256, 320, 0];

function check(ok) {
    if (!ok) throw new Error('incomplete');
}
const bounded = (n, min, max) => Number.isSafeInteger(n) && n >= min && n <= max;
const u16 = (b, i) => b[i] * 256 + b[i + 1];
const u32 = (b, i) => u16(b, i) * 65536 + u16(b, i + 2);
const tag = (b, i) => String.fromCharCode(b[i], b[i + 1], b[i + 2], b[i + 3]);

// The platform zlib decoder verifies Adler-32 and rejects unfinished streams,
// concatenation and trailing bytes. Bound the input per push and check each
// output chunk before copying. PNG rows are validated without storing pixels.
async function decompress(data, size, consume) {
    check(data.length >= 6 && (data[0] & 15) === 8 && data[0] <= 0x78 &&
        u16(data, 0) % 31 === 0 && !(data[1] & 32));
    let cursor = 0;
    const source = new ReadableStream({
        pull(controller) {
            const end = Math.min(cursor + 2048, data.length);
            controller.enqueue(data.subarray(cursor, end));
            cursor = end;
            if (cursor === data.length) controller.close();
        }
    });
    const reader = source.pipeThrough(new DecompressionStream('deflate')).getReader();
    let used = 0;
    try {
        for (;;) {
            const {value, done} = await reader.read();
            if (done) break;
            check(value.length <= size - used);
            consume(value, used);
            used += value.length;
        }
        check(used === size);
    } finally {
        await reader.cancel().catch(() => {});
        reader.releaseLock();
    }
}

export async function inflate(data, expectedLength) {
    check(data instanceof Uint8Array && bounded(expectedLength, 1, MiB) &&
        data.length < expectedLength && expectedLength <= 64 * data.length);
    const bytes = new Uint8Array(expectedLength);
    try {
        await decompress(data, expectedLength, (part, offset) => bytes.set(part, offset));
        return bytes;
    } catch {
        throw new Error('incomplete');
    }
}

function audioShape(detail) {
    check(Array.isArray(detail) && detail.length === 6);
    const [rate, channels, frames, head, tail, seeks] = detail;
    check((rate === 44100 || rate === 48000) && (channels === 1 || channels === 2));
    check(bounded(frames, 1, 300015) && bounded(head, 0, 8192) && bounded(tail, 0, 8192));
    const count = frames * samples - head - tail;
    check(bounded(count, 1, 7200 * rate) && Array.isArray(seeks) && bounded(seeks.length, 1, frames));
    let frame = -1, offset = -1;
    for (const seek of seeks) {
        check(Array.isArray(seek) && seek.length === 2 &&
            bounded(seek[0], frame + 1, Math.min(frames - 1, frame + 400)) &&
            bounded(seek[1], offset + 1, 256 * MiB));
        [frame, offset] = seek;
    }
    check(seeks[0][0] === 0 && seeks[0][1] === 0 && frames - frame <= 400);
    return count;
}

// Sample positions are audible time, relative to this specific occurrence.
// Only use tables previously checked against the full MPEG byte sequence.
export function seekPlan(detail, sample) {
    const count = audioShape(detail);
    check(bounded(sample, 0, count - 1));
    const target = detail[3] + sample;
    const limit = Math.max(0, Math.floor(target / samples) - 10);
    const seeks = detail[5];
    let lo = 0, hi = seeks.length;
    while (hi - lo > 1) {
        const mid = (lo + hi) >>> 1;
        if (seeks[mid][0] <= limit) lo = mid;
        else hi = mid;
    }
    const [frame, offset] = seeks[lo];
    return {frame, offset, discard: target - frame * samples};
}

function frameSize(b, rate, channels) {
    check(b[0] === 255 && (b[1] & 254) === 250 && (b[3] & 3) !== 2);
    const kbps = bitrates[b[2] >>> 4];
    check(kbps && [44100, 48000][(b[2] >>> 2) & 3] === rate &&
        ((b[3] >>> 6) === 3 ? 1 : 2) === channels);
    return Math.floor(144000 * kbps / rate) + ((b[2] >>> 1) & 1);
}

// Only the standard Xing/Info fields and zero padding are safe here.
// The approved trim must remove this extra frame exactly once.
function infoFrame(bytes, offset, frames, length, trim) {
    check(trim >= samples && offset + 8 <= bytes.length);
    const flags = u32(bytes, offset + 4);
    check(flags <= 15);
    let pos = offset + 8;
    if (flags & 1) {
        check(bounded(u32(bytes, pos), frames - 1, frames));
        pos += 4;
    }
    if (flags & 2) {
        check(u32(bytes, pos) === length);
        pos += 4;
    }
    if (flags & 4) {
        for (let i = 1; i < 100; ++i) check(bytes[pos + i] >= bytes[pos + i - 1]);
        pos += 100;
    }
    if (flags & 8) pos += 4;
    check(pos <= bytes.length);
    for (; pos < bytes.length; ++pos) check(bytes[pos] === 0);
}

function sideInfo(b, start, channels, reservoir, isSeek) {
    const end = start + (channels === 1 ? 17 : 32);
    if (start === 6) {
        // CRC-protected Layer III covers the lower header half and side data.
        let crc = 65535;
        for (let i = 2; i < end; ++i) {
            if (i === 4 || i === 5) continue;
            crc ^= b[i] << 8;
            for (let bit = 0; bit < 8; ++bit)
                crc = ((crc << 1) ^ (crc & 0x8000 ? 0x8005 : 0)) & 65535;
        }
        check(crc === u16(b, 4));
    }
    const back = u16(b, start) >>> 7;
    check(back <= reservoir && (!isSeek || !back));
    let bit = 8 * start + (channels === 1 ? 18 : 20);
    function read(count) {
        const i = bit >>> 3, shift = 24 - (bit & 7) - count;
        bit += count;
        return (((u16(b, i) << 8) | b[i + 2]) >>> shift) & ((1 << count) - 1);
    }
    let used = 0;
    for (let i = 0; i < channels * 2; ++i) {
        used += read(12);
        check(read(9) <= 288); // big_values
        bit += 12; // gain, scalefactor compression
        const switched = read(1);
        if (switched) {
            check(read(2) !== 0);
            bit++;
        }
        for (let j = 0; j < (switched ? 2 : 3); ++j) {
            const table = read(5);
            check(table !== 4 && table !== 14);
        }
        if (switched) bit += 9;
        else check(read(4) + read(3) <= 20);
        bit += 3;
    }
    const remaining = back + b.length - end - Math.ceil(used / 8);
    check(remaining >= 0 && bit === end * 8);
    return Math.min(511, remaining);
}

// Handles arbitrary block splits, including frame headers crossing a 256 KiB
// boundary. Retains at most one complete frame, independent of asset length.
export function mp3Verifier(asset) {
    check(Array.isArray(asset) && asset[1] === 'mp3' && bounded(asset[2], 1, 256 * MiB));
    audioShape(asset[4]);
    const [rate, channels, frames, trim, , seeks] = asset[4];
    const frame = new Uint8Array(1045);
    let index = 0, seek = 0, position = 0, reservoir = 0, used = 0, needed = 4;
    let closed = false;
    return {
        push(chunk) {
            check(!closed && chunk instanceof Uint8Array && position + used + chunk.length <= asset[2]);
            let p = 0;
            while (p < chunk.length) {
                const n = Math.min(chunk.length - p, needed - used);
                frame.set(chunk.subarray(p, p + n), used);
                used += n;
                p += n;
                if (used < needed) return;
                if (needed === 4) {
                    check(index < frames);
                    needed = frameSize(frame, rate, channels);
                    continue;
                }
                const b = frame.subarray(0, needed);
                const side = (b[1] & 1) ? 4 : 6;
                const data = side + (channels === 1 ? 17 : 32);
                const isSeek = seeks[seek]?.[0] === index;
                if (isSeek) check(seeks[seek++][1] === position);
                reservoir = sideInfo(b, side, channels, reservoir, isSeek);
                if (['Info', 'Xing'].includes(tag(b, data))) {
                    check(index === 0);
                    infoFrame(b, data, frames, asset[2], trim);
                    reservoir = 0;
                }
                position += needed;
                index++;
                needed = 4;
                used = 0;
            }
        },
        finish() {
            check(!closed && position === asset[2] && !used && index === frames && seek === seeks.length);
            closed = true;
            frame.fill(0);
        }
    };
}

const crcTable = Uint32Array.from({length: 256}, (_, i) => {
    for (let n = 0; n < 8; ++n) i = (i >>> 1) ^ (i & 1 ? 0xedb88320 : 0);
    return i;
});

async function png(b, width, height) {
    check(u32(b, 0) === 0x89504e47 && u32(b, 4) === 0x0d0a1a0a);
    let p = 8, components, bytes = 0, first = 0;
    const seen = new Set();
    while (p < b.length) {
        const n = u32(b, p), kind = tag(b, p + 4), start = p + 8, end = start + n;
        check(end + 4 <= b.length && (kind === 'IDAT' || !seen.has(kind)));
        check(seen.has('IHDR') || kind === 'IHDR');
        check(!first || kind === 'IDAT' || kind === 'IEND');
        let crc = 0xffffffff;
        for (let i = p + 4; i < end; ++i) crc = crcTable[(crc ^ b[i]) & 255] ^ (crc >>> 8);
        check((~crc >>> 0) === u32(b, end));
        switch (kind) {
            case 'IHDR':
                check(n === 13 && u32(b, start) === width && u32(b, start + 4) === height);
                check(b[start + 8] === 8 && [2, 6].includes(b[start + 9]));
                check(b[start + 10] === 0 && b[start + 11] === 0 && b[start + 12] === 0);
                components = b[start + 9] === 2 ? 3 : 4;
                break;
            case 'sRGB':
                check(n === 1 && b[start] <= 3);
                break;
            case 'gAMA':
                check(n === 4 && u32(b, start) === 45455);
                break;
            case 'cHRM':
                check(n === 32 && [31270,32900,64000,33000,30000,60000,15000,6000]
                    .every((v, i) => v === u32(b, start + 4 * i)));
                break;
            case 'IDAT':
                if (!first) first = p;
                bytes += n;
                break;
            case 'IEND':
                check(n === 0 && bytes > 0 && end + 4 === b.length);
                break;
            default:
                throw new Error('incomplete');
        }
        seen.add(kind);
        p = end + 4;
    }
    check(seen.has('IEND'));
    // Allocate once after checking CRCs and chunk geometry, even for split IDAT.
    const compressed = new Uint8Array(bytes);
    for (let i = first, cursor = 0; cursor < bytes;) {
        const n = u32(b, i);
        compressed.set(b.subarray(i + 8, i + 8 + n), cursor);
        cursor += n;
        i += n + 12;
    }
    const stride = width * components + 1;
    await decompress(compressed, height * stride, (part, offset) => {
        for (let i = (stride - offset % stride) % stride; i < part.length; i += stride) check(part[i] <= 4);
    });
}

// Consume complete baseline scans, including coefficient counts, padding and
// restart markers. A valid SOF followed by arbitrary bytes is not an image.
function jpegScan(b, p, scan, interval, units) {
    let spare = 0, current = 0;
    function nextBit() {
        if (!spare) {
            check(p < b.length);
            current = b[p++];
            if (current === 255) check(b[p++] === 0);
            spare = 8;
        }
        return (current >>> --spare) & 1;
    }
    function symbol(table) {
        let value = 0;
        for (let i = 0; i < 16; ++i) {
            value = value * 2 + nextBit();
            const {first, count, position} = table[i];
            if (value < first + count) return b[position + value - first];
        }
        throw new Error('incomplete');
    }
    function align() {
        while (spare) check(nextBit() === 1);
    }
    for (let u = 0; u < units; ++u) {
        if (u && interval && u % interval === 0) {
            align();
            check(b[p++] === 255);
            while (b[p] === 255) ++p;
            check(b[p++] === 0xd0 + ((u / interval - 1) & 7));
        }
        for (const {blocks, dc, ac} of scan) {
            for (let n = 0; n < blocks; ++n) {
                const size = symbol(dc);
                for (let k = 0; k < size; ++k) nextBit();
                let pos = 1;
                while (pos < 64) {
                    const rs = symbol(ac);
                    if (!rs) break;
                    pos += (rs >>> 4) + 1;
                    check(pos <= 64);
                    for (let k = 0; k < (rs & 15); ++k) nextBit();
                }
            }
        }
    }
    align();
    return p;
}

function jpeg(b, width, height) {
    check(u16(b, 0) === 0xffd8);
    let p = 2, interval = 0, maxH = 0, maxV = 0;
    const components = new Map(), tables = new Map(), seen = new Set(), quant = new Set();
    while (p < b.length) {
        check(b[p++] === 255);
        while (b[p] === 255) ++p;
        const marker = b[p++];
        if (marker === 0xd9) {
            check(p === b.length && seen.size && seen.size === components.size);
            return;
        }
        const size = u16(b, p), end = p + size;
        check(size >= 2 && end <= b.length);
        p += 2;
        if (marker === 0xe0) {
            check(p === 6 && size === 16 && tag(b, p) === 'JFIF' && b[p + 4] === 0 && !u16(b, end - 2));
        } else if (marker === 0xdb) {
            check(size > 2 && (size - 2) % 65 === 0);
            while (p < end) {
                const id = b[p++];
                check(id <= 3);
                quant.add(id);
                for (let i = 0; i < 64; ++i) check(b[p++] > 0);
            }
        } else if (marker === 0xc4) {
            check(size > 2);
            while (p < end) {
                const key = b[p++], codes = [];
                check([0, 1, 16, 17].includes(key) && p + 16 <= end);
                let position = p + 16, first = 0;
                for (let i = 0; i < 16; ++i) {
                    const count = b[p + i];
                    check(first + count < 2 ** (i + 1) && position + count <= end);
                    codes.push({first, count, position});
                    first = (first + count) * 2;
                    position += count;
                }
                check(bounded(position - p - 16, 1, 256));
                for (p += 16; p < position; ++p) {
                    const val = b[p];
                    check(key < 16 ? val <= 11 : val === 0 || val === 240 || bounded(val & 15, 1, 10));
                }
                tables.set(key, codes);
            }
        } else if (marker === 0xdd) {
            check(size === 4);
            interval = u16(b, p);
        } else if (marker === 0xc0) {
            const count = b[p + 5];
            check(!components.size && (count === 1 || count === 3) && size === 8 + 3 * count);
            check(b[p] === 8 && u16(b, p + 1) === height && u16(b, p + 3) === width);
            let blocks = 0;
            for (p += 6; p < end; p += 3) {
                const id = b[p], h = b[p + 1] >>> 4, v = b[p + 1] & 15, q = b[p + 2];
                check(!components.has(id) && bounded(h, 1, 4) && bounded(v, 1, 4) && q <= 3);
                components.set(id, {h, v, q});
                maxH = Math.max(maxH, h);
                maxV = Math.max(maxV, v);
                blocks += h * v;
            }
            check(blocks <= 10);
        } else if (marker === 0xda) {
            const count = b[p++], scan = [];
            check(bounded(count, 1, components.size) && size === 6 + 2 * count);
            check(b[end - 3] === 0 && b[end - 2] === 63 && b[end - 1] === 0);
            let x = width, y = height;
            for (let i = 0; i < count; ++i) {
                const id = b[p++], key = b[p++];
                check(components.has(id) && !seen.has(id));
                seen.add(id);
                const {h, v, q} = components.get(id);
                const dc = tables.get(key >>> 4), ac = tables.get(16 + (key & 15));
                check(quant.has(q) && dc && ac);
                if (count === 1) { x *= h; y *= v; }
                scan.push({blocks: count === 1 ? 1 : h * v, dc, ac});
            }
            const units = Math.ceil(x / (8 * maxH)) * Math.ceil(y / (8 * maxV));
            p = jpegScan(b, end, scan, interval, units);
            continue;
        } else {
            throw new Error('incomplete');
        }
        p = end;
    }
    throw new Error('incomplete');
}

// Constrained progressive MP4. Validate the container before creating a Blob
// URL. Only the builder may blank identifying metadata. Rewriting boxes to
// same-length padding preserves sample addresses and leaves originals alone.
export function inspectVideo(raw, prepare = false) {
    check(raw instanceof Uint8Array && raw.length <= 24 * MiB);
    let boxes = 0;
    function parse(data, allowed) {
        const rows = [];
        for (let p = 0; p < data.length;) {
            const size = u32(data, p), name = tag(data, p + 4);
            check(++boxes <= 512 && bounded(size, 8, data.length - p));
            const value = data.subarray(p + 8, p + size);
            if (name === 'free' || (prepare && name === 'udta')) {
                if (prepare) {
                    data.set([102,114,101,101], p + 4);
                    value.fill(0);
                }
                check(!value.some(Boolean));
            } else {
                check(allowed.includes(name));
                rows.push([name, value]);
            }
            p += size;
        }
        return rows;
    }
    function one(rows, type, min = 0) {
        const found = rows.filter(([key]) => key === type);
        check(found.length === 1 && found[0][1].length >= min);
        return found[0][1];
    }
    function clear(data, first, end) {
        if (prepare) data.fill(0, first, end);
        check(!data.subarray(first, end).some(Boolean));
    }
    // ISO/IEC 14496-1 descriptors. Do not follow URL flags or accept an
    // unrelated codec under an mp4a sample entry.
    function aac(esds) {
        function descriptor(data, at, type, min) {
            check(data[at++] === type);
            let size = 0, byte;
            for (let i = 0; i < 4; i++) {
                byte = data[at++];
                size = size * 128 + (byte & 127);
                if (!(byte & 128)) break;
            }
            check(!(byte & 128) && bounded(size, min, data.length - at));
            return data.subarray(at, at + size);
        }
        const stream = descriptor(esds, 4, 3, 3);
        check(!(stream[2] & 224));
        const decoder = descriptor(stream, 3, 4, 13);
        check(decoder[0] === 64 && decoder[1] === 21);
        const config = descriptor(decoder, 13, 5, 2);
        const info = u16(config, 0);
        check((info >>> 11) === 2 && bounded(info >>> 7 & 15, 3, 11) && bounded(info >>> 3 & 15, 1, 2));
    }
    const ranges = [];
    function chunks(table, isVideo) {
        const offsets = one(table, 'stco', 12), total = u32(offsets, 4);
        const sizes = one(table, 'stsz', 12), count = u32(sizes, 8);
        const map = one(table, 'stsc', 20), rows = u32(map, 4);
        check(bounded(count, 1, isVideo ? 18000 : 30000) &&
            sizes.length === (u32(sizes,4) ? 12 : 12 + 4 * count));
        check(total <= count && 8 + 4 * total === offsets.length);
        check(map.length === 8 + 12 * rows && u32(map, 8) === 1);
        let sample = 0;
        for (let i = 8; i < map.length; i += 12) {
            const first = u32(map, i), length = u32(map, i+4);
            const end = i + 12 < map.length ? u32(map, i+12) : total + 1;
            check(first < end && end <= total + 1 && length > 0 && u32(map,i+8) === 1);
            for (let n = first; n < end; n++) {
                const pos = u32(offsets, 4 + 4 * n);
                check(sample + length <= count);
                let stop = pos;
                for (let j = 0; j < length; j++, sample++) {
                    const size = u32(sizes, 4) || u32(sizes, 12 + 4 * sample);
                    check(size > 0);
                    stop += size;
                }
                ranges.push([pos,stop]);
            }
        }
        check(sample === count);
    }
    const root = parse(raw, ['ftyp','moov','mdat']);
    check(root.map(r => r[0]).join(',') === 'ftyp,moov,mdat');
    const fileType = one(root, 'ftyp', 12);
    check(['isom','iso2','mp41','mp42','avc1'].includes(tag(fileType, 0)));
    const payload = one(root, 'mdat', 1), start = payload.byteOffset - raw.byteOffset;
    const movie = parse(one(root, 'moov'), ['mvhd','trak']);
    const header = one(movie, 'mvhd', 100);
    check(header[0] === 0);
    clear(header, 4, 12);
    const duration = Math.round(1000 * u32(header, 16) / u32(header, 12));
    check(bounded(duration, 1, 300000));
    let width, height, audio = false;
    for (const [name, bytes] of movie) {
        if (name !== 'trak') continue;
        const tr = parse(bytes, ['tkhd','edts','mdia']);
        const tkhd = one(tr, 'tkhd', 84);
        check(tkhd[0] === 0);
        clear(tkhd, 4, 12);
        const mdia = parse(one(tr, 'mdia'), ['mdhd','hdlr','minf']);
        const mdhd = one(mdia, 'mdhd', 24);
        check(mdhd[0] === 0 && u32(mdhd,12) > 0 && u32(mdhd,16) <= 302 * u32(mdhd,12));
        clear(mdhd, 4, 12);
        const handler = one(mdia, 'hdlr', 24), type = tag(handler, 8);
        const isVideo = type === 'vide';
        check(isVideo ? !width : type === 'soun' && !audio);
        const media = parse(one(mdia, 'minf'), [isVideo ? 'vmhd' : 'smhd','dinf','stbl']);
        const reference = one(parse(one(media, 'dinf'), ['dref']), 'dref', 20);
        // Exactly one self-contained data reference. No file paths or URLs.
        check(reference.length === 20 && u32(reference,4) === 1 && u32(reference,8) === 12 &&
            tag(reference,12) === 'url ' && u32(reference,16) === 1);
        const table = parse(one(media, 'stbl'), ['stsd','stts','ctts','stss','stsc','stsz','stco','sgpd','sbgp','sdtp']);
        chunks(table, isVideo);
        const description = one(table, 'stsd', 24);
        check(u32(description,4) === 1 && u32(description,8) === description.length - 8 &&
            u16(description,22) === 1);
        if (isVideo) {
            check(tag(description,12) === 'avc1' && description.length > 94);
            width = u16(description, 40);
            height = u16(description, 42);
            check(bounded(width, 1, 1920) && bounded(height, 1, 1920) && width*height <= 2073600);
            const config = one(parse(description.subarray(94),
                ['avcC','pasp','btrt','colr','clap','fiel']), 'avcC', 7);
            check(config[0] === 1 && [66,77,100].includes(config[1]) && config[3] <= 42);
        } else {
            audio = true;
            check(tag(description, 12) === 'mp4a' && bounded(u16(description,32), 1, 2) &&
                bounded(u16(description,40), 8000, 48000));
            aac(one(parse(description.subarray(44), ['esds','btrt']), 'esds', 12));
        }
    }
    // Both tracks must partition the local payload. Reject overlapping,
    // out-of-bounds or unreferenced media bytes.
    let next = start;
    for (const [pos,stop] of ranges.sort((a,b) => a[0] - b[0])) {
        check(pos === next);
        next = stop;
    }
    check(width && height && next === start + payload.length);
    return [width, height, duration];
}


export async function validateMedia(asset, raw) {
    try {
        check(raw instanceof Uint8Array && raw.length > 0 && asset[2] === raw.length);
        const [, kind, , , detail] = asset;
        if (kind === 'mp3') {
            const verifier = mp3Verifier(asset);
            verifier.push(raw);
            verifier.finish();
        } else if (kind === 'mp4') {
            const actual = inspectVideo(raw);
            check(actual.every((v,i) => v === detail[i]));
        } else if (kind === 'text') {
            check(detail === null && raw.length <= MiB);
            const text = new TextDecoder('utf-8', {fatal: true, ignoreBOM: true}).decode(raw);
            check(!/[\x00-\x08\x0b-\x1f]/.test(text));
        } else if (kind === 'jpeg' || kind === 'png') {
            const [w, h] = detail;
            check(raw.length <= 8 * MiB && bounded(w, 1, 4096) && bounded(h, 1, 4096) && w * h <= 8388608);
            if (kind === 'png') await png(raw, w, h);
            else jpeg(raw, w, h);
        } else {
            throw new Error('incomplete');
        }
    } catch {
        throw new Error('incomplete');
    }
}
