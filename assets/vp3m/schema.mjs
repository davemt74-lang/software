// VP3M 1.0 §§3–10. This module validates decoded, positional records. It
// never resolves a URL, opens a file, trusts a signature or decodes audio.
const MiB = 1048576;
const encoder = new TextEncoder();
const images = ['jpeg', 'png'];
const samples = detail => detail[2] * 1152 - detail[3] - detail[4];

function check(ok) {
    if (!ok) throw new Error('invalid_root');
}

function supported(ok) {
    if (!ok) throw new Error('unsupported');
}

function list(value, min, max = min) {
    check(Array.isArray(value) && value.length >= min && value.length <= max);
    return value;
}

function integer(n, min = 0, max = Number.MAX_SAFE_INTEGER) {
    check(Number.isSafeInteger(n) && n >= min && n <= max);
    return n;
}

function version(n) {
    supported(integer(n) === 1);
}

function bytes(value, size) {
    check(value instanceof Uint8Array && value.length === size);
    return value;
}

// A fixed-width binary string is a value key, independent of view identities.
function id(value) {
    check(bytes(value, 16).some(byte => byte !== 0));
    return String.fromCharCode(...value);
}

function triple(content, revision, audio) {
    return id(content) + id(revision) + id(audio);
}

function unique(set, key) {
    check(!set.has(key));
    set.add(key);
}

function text(value, limit = 4096) {
    check(typeof value === 'string' && value.length && value.length <= limit);
    check(!/[\x00-\x08\x0b-\x1f\ud800-\udfff]/u.test(value));
    check(encoder.encode(value).length <= limit);
    return value;
}

// RFC 5646 syntax, including private use and grandfathered tags. No rewriting
// through Intl, which could omit valid tags or change the signed spelling.
const grandfathered = new Set((
    'en-gb-oed i-ami i-bnn i-default i-enochian i-hak i-klingon i-lux i-mingo i-navajo ' +
    'i-pwn i-tao i-tay i-tsu sgn-be-fr sgn-be-nl sgn-ch-de art-lojban cel-gaulish ' +
    'no-bok no-nyn zh-guoyu zh-hakka zh-min zh-min-nan zh-xiang'
).split(' '));

function language(tag) {
    if (tag === null) return;
    check(/^[a-zA-Z]{1,8}(-[a-zA-Z0-9]{1,8})*$/.test(text(tag, 63)));
    const lower = tag.toLowerCase();
    if (grandfathered.has(lower)) return;
    const [base, ...subtags] = lower.split('-');
    if (base === 'x') return check(subtags.length > 0);
    check(base.length >= 2);
    let i = 0;
    if (base.length <= 3) while (i < 3 && /^[a-z]{3}$/.test(subtags[i] ?? '')) i++;
    if (/^[a-z]{4}$/.test(subtags[i] ?? '')) i++;
    if (/^([a-z]{2}|[0-9]{3})$/.test(subtags[i] ?? '')) i++;
    const seen = new Set();
    while (/^([0-9][a-z0-9]{3}|[a-z0-9]{5,8})$/.test(subtags[i] ?? '')) unique(seen, subtags[i++]);
    while (i < subtags.length && subtags[i] !== 'x') {
        check(subtags[i].length === 1);
        unique(seen, subtags[i++]);
        check(subtags[i]?.length >= 2);
        while (subtags[i]?.length >= 2) i++;
    }
    check(i === subtags.length || i + 1 < subtags.length);
}

// This predicate gates new interactive links at creation and on use.
// Legacy custom fields remain readable even when an action is unavailable.
export function artistDestination(raw) {
    // No credentials, literal addresses, local hosts, tracking query or fragment.
    if(!/^https:\/\//i.test(raw)||/[\s\\?#\u0000-\u001f\u007f-\u009f]/u.test(raw)||raw.length>2048) return null
    try {
        const url=new URL(raw)
        const host=url.hostname
        if(url.protocol!=='https:'||url.username||url.password||url.port||
            !/^(?:[a-z0-9-]+\.)+[a-z]{2,63}$/.test(host)||
            /\.(?:local|localhost|internal|invalid|test|home|lan|onion|arpa)$/.test(host)||
            /(?:^|\.)xn--/i.test(host)) return null
        return url
    } catch {return null}
}

function custom(pairs) {
    const names = new Set();
    for (const row of list(pairs, 0, 64)) {
        const [name, value] = list(row, 2);
        unique(names, text(name, 128));
        text(value);
    }
}

function audioDetail(detail, size) {
    const [rate, channels, frames, start, end, seeks] = list(detail, 6);
    check(rate === 44100 || rate === 48000);
    integer(channels, 1, 2);
    integer(frames, 1, 300016);
    integer(start, 0, 8192);
    integer(end, 0, 8192);
    integer(samples(detail), 1, rate * 7200);
    let lastFrame = -1, lastOffset = -1;
    for (const seek of list(seeks, 1, frames)) {
        const [frame, offset] = list(seek, 2);
        integer(frame, lastFrame + 1, frames - 1);
        integer(offset, lastOffset + 1, size - 1);
        check(lastFrame < 0 ? frame === 0 && offset === 0 : frame - lastFrame <= 400);
        lastFrame = frame;
        lastOffset = offset;
    }
    check(frames - lastFrame <= 400);
}

// Resolve the complete storage geometry before reading the first asset.
function inventory(assets, storage, factoryLength, cursor) {
    integer(factoryLength, 1, 256 * MiB - 65536);
    integer(cursor, 129, 4 * MiB + 128);
    list(storage, list(assets, 1, 1024).length);
    const byId = new Map();
    let blocks = 0, raw = 0, audio = 0, videos = 0, pictures = 0, pixels = 0, words = 0, facts = 0;
    for (const [i, row] of assets.entries()) {
        const [asset, type, size, digest, detail] = list(row, 5);
        const [storedId, method, length, hashes] = list(storage[i], 4);
        const key = id(asset);
        check(!byId.has(key) && key === id(storedId));
        byId.set(key, row);
        bytes(digest, 32);
        raw += integer(size, 1, 272 * MiB);
        check(raw <= 272 * MiB);
        integer(length, 1, size);
        if (method === 1) {
            check((type === 'text' || type === 'cues') && length < size && size <= length * 64);
        } else {
            check(method === 0 && length === size);
        }
        const count = Math.ceil(length / 262144);
        cursor += length + 16 * count;
        blocks += count;
        check(cursor <= factoryLength && blocks <= 2048);
        for (const digest of list(hashes, count)) bytes(digest, 32);

        if (type === 'mp3') {
            check(++audio <= 40);
            audioDetail(detail, size);
        } else if (images.includes(type)) {
            const [width, height, alt, caption] = list(detail, 4);
            const area = integer(width, 1, 4096) * integer(height, 1, 4096);
            pixels += area;
            check(++pictures <= 128 && size <= 8 * MiB && area <= 8388608 && pixels <= 134217728);
            text(alt);
            if (caption !== null) text(caption);
        } else if (type === 'text' || type === 'cues') {
            words += size;
            check(detail === null && size <= MiB && words <= 8 * MiB);
        } else if (type === 'mp4') {
            const [width, height, duration, alt, captions] = list(detail, 5);
            check(++videos <= 4 && size <= 24 * MiB);
            check(integer(width, 1, 1920) * integer(height, 1, 1920) <= 2073600);
            integer(duration, 1, 300000);
            text(alt, 512);
            let previous = 0;
            for (const line of list(captions, 0, 512)) {
                const [start, end, content] = list(line, 3);
                interval(start, end, duration);
                check(start >= previous);
                text(content, 512);
                previous = end;
            }
        } else if (type === 'fact') {
            facts += size;
            check(detail === null && size <= 65536 && facts <= 8 * MiB);
        } else {
            supported(false);
        }
    }
    check(cursor === factoryLength);
    return byId;
}

function releaseFields(release, ref) {
    const [title, artist, variant, date, lang, explicit, cover, description, fields] = list(release, 9);
    text(title);
    text(artist);
    if (variant !== null) text(variant);
    if (date !== null) {
        check(typeof date === 'string' && /^[0-9]{4}-[0-9]{2}-[0-9]{2}$/.test(date) && !date.startsWith('0000'));
        const parsed = new Date(date + 'T00:00:00Z');
        check(Number.isFinite(parsed.getTime()) && parsed.toISOString().slice(0, 10) === date);
    }
    language(lang);
    integer(explicit, 0, 1);
    if (cover !== null) ref(cover, images);
    if (description !== null) ref(description, ['text']);
    custom(fields);
}

function tabs(rows, ref, track = false) {
    for (const row of list(rows, 0, 32)) {
        const [type, label, lang, value] = list(row, 4);
        text(label, 128);
        language(lang);
        switch (type) {
            case 'photos':
                for (const key of list(value, 1, 128)) ref(key, images);
                break;
            case 'video': {
                check(!track);
                const detail = ref(value, ['mp4']);
                if (detail[4].length) check(lang !== null);
                break;
            }
            case 'credits':
            case 'notes': ref(value, ['text']); break;
            case 'lyrics': ref(value, track ? ['text', 'cues'] : ['text']); break;
            case 'custom': custom(value); break;
            default: supported(false);
        }
    }
    return rows.length;
}

function interval(start, end, limit) {
    integer(start, 0, limit - 1);
    integer(end, start + 1, limit);
}

function provenance(origins, expected) {
    const partIds = new Set();
    let mappings = 0;
    for (const row of list(origins, expected.size)) {
        const [v, content, revision, audio, completeness, occurrences, parts] = list(row, 7);
        version(v);
        const key = triple(content, revision, audio);
        const group = expected.get(key);
        check(group && expected.delete(key));
        check(['complete', 'partial', 'unknown'].includes(completeness));
        list(occurrences, group.ids.length).forEach((item, i) => check(id(item) === group.ids[i]));
        const graph = new Map();
        for (const record of list(parts, 1, 128)) {
            const [part, rev, role, source, status, rate, count, parents, maps, actions] = list(record, 10);
            const name = id(part);
            unique(partIds, name);
            check(partIds.size <= 2048);
            text(role, 128);
            check(['capture', 'import', 'sample', 'synth', 'generated', 'mix', 'unknown'].includes(source));
            check(['documented', 'declared', 'unresolved', 'unknown'].includes(status));
            if (rate !== null || count !== null) {
                integer(rate, 1, 384000);
                integer(count, 1);
            }
            const edges = new Map();
            for (const parent of list(parents, 0, 32)) {
                const [p, r] = list(parent, 2);
                const parentId = id(p);
                check(!edges.has(parentId));
                edges.set(parentId, id(r));
            }
            graph.set(name, {revision: id(rev), edges});
            if (maps !== null) {
                check(rate !== null);
                for (const mapping of list(maps, 1, 256)) {
                    const [a, b, c, d, route] = list(mapping, 5);
                    check(++mappings <= 8192);
                    interval(a, b, count);
                    interval(c, d, group.duration);
                    text(route, 128);
                }
            }
            for (const action of list(actions, 0, 64)) text(action, 256);
        }
        // Parents can occur later in the array, but never in another Origin.
        const active = new Set(), visited = new Set();
        function visit(name) {
            if (visited.has(name)) return;
            unique(active, name);
            for (const [parent, revision] of graph.get(name).edges) {
                check(graph.get(parent)?.revision === revision);
                visit(parent);
            }
            active.delete(name);
            visited.add(name);
        }
        for (const name of graph.keys()) visit(name);
    }
}

export function validateIndex(index, factoryLength, mediaStart) {
    const [v, unit, root, children, signed, storage, extensions] = list(index, 7);
    version(v);
    const unitId = id(unit), rootId = id(root);
    check(rootId !== unitId);
    const [kind, kid, edition, signature] = list(signed, 4);
    supported(kind === 'edition');
    bytes(kid, 16);
    bytes(signature, 64);
    const [format, publisher, editionId, time, type, release, tracks, albumTabs, assets, origins, findings] = list(edition, 11);
    version(format);
    id(publisher);
    id(editionId);
    integer(time);
    check(['single', 'ep', 'album'].includes(type));
    let previous = '';
    for (const extension of list(extensions, 0, 16)) {
        const [name, value] = list(extension, 2);
        check(typeof name === 'string' && /^[a-z0-9.-]{1,64}$/.test(name) && name > previous);
        check(value instanceof Uint8Array && value.length <= 4096);
        previous = name;
    }

    const byId = inventory(assets, storage, factoryLength, mediaStart);
    const referenced = new Set();
    function ref(key, types) {
        const name = id(key);
        const row = byId.get(name);
        check(row && types.includes(row[1]));
        referenced.add(name);
        return row[4];
    }

    releaseFields(release, ref);
    let tabCount = tabs(albumTabs, ref);
    list(tracks, 1, type === 'single' ? 1 : 40);
    list(children, type === 'single' ? 0 : tracks.length);
    const occurrences = new Set(), fileIds = new Set([rootId, unitId]), expected = new Map();
    let ticks = 0;
    for (const [i, row] of tracks.entries()) {
        const [occurrence, content, revision, disc, number, title, variant, audio, rows] = list(row, 9);
        const current = id(occurrence);
        unique(occurrences, current);
        integer(disc, 1, 255);
        integer(number, 1, 255);
        text(title);
        if (variant !== null) text(variant);
        const detail = ref(audio, ['mp3']);
        // 7,056,000 Hz represents both sample rates exactly. Count every repeat.
        const duration = samples(detail);
        ticks += duration * (7056000 / detail[0]);
        check(ticks <= 28800 * 7056000);
        tabCount += tabs(rows, ref, true);
        check(tabCount <= 256);
        const key = triple(content, revision, audio);
        if (!expected.has(key)) expected.set(key, {ids: [], duration});
        expected.get(key).ids.push(current);
        if (children.length) {
            const [versionId, file, parent, owner, member, rights] = list(children[i], 6);
            version(versionId);
            unique(fileIds, id(file));
            check(id(parent) === rootId && id(owner) === unitId && id(member) === current && rights === 3);
        }
    }
    provenance(origins, expected);
    const statements = new Set();
    for (const finding of list(findings, 0, 512)) {
        const [statement, asset] = list(finding, 2);
        unique(statements, id(statement));
        check(!referenced.has(id(asset)));
        ref(asset, ['fact']);
    }
    check(referenced.size === byId.size);
    return {assets, storage, tracks, edition, origins, findings, release};
}

// Called only after validateIndex. A cue asset can be reused by tracks with
// different trims. The shortest playable timeline is the binding one.
export function validateCues(cues, index, assetId) {
    const edition = index[4][2], key = id(assetId);
    const limits = new Map(edition[8].filter(asset => asset[1] === 'mp3').map(asset => [id(asset[0]), samples(asset[4])]));
    let limit = Infinity, previousEnd = 0;
    for (const track of edition[6]) {
        if (track[8].some(tab => tab[0] === 'lyrics' && id(tab[3]) === key)) {
            limit = Math.min(limit, limits.get(id(track[7])));
        }
    }
    check(Number.isFinite(limit) && edition[8].some(asset => asset[1] === 'cues' && id(asset[0]) === key));
    for (const cue of list(cues, 1, 4096)) {
        const [start, end, line] = list(cue, 3);
        interval(start, end, limit);
        check(start >= previousEnd);
        text(line);
        previousEnd = end;
    }
    return cues;
}

// Fact errors suppress an optional statement. The caller independently
// verifies the evidence signature and the issuer's trusted namespace.
export function validateFact(body, index, assetId) {
    const [v, statement, issuer, editionId, content, revision, audio, digest, part, partRevision,
        scope, result, role, credit, method, policy, time, exclusions] = list(body, 18);
    version(v);
    id(issuer);
    const edition = index[4][2];
    const key = id(assetId), name = id(statement);
    check(id(editionId) === id(edition[2]) && edition[10].some(row => id(row[0]) === name && id(row[1]) === key));
    const group = triple(content, revision, audio);
    const origin = edition[9].find(row => triple(row[1], row[2], row[3]) === group);
    const asset = edition[8].find(row => id(row[0]) === id(audio));
    check(origin && asset && bytes(digest, 32).every((value, i) => value === asset[3][i]));
    if (part !== null || partRevision !== null) {
        const partKey = id(part), rev = id(partRevision);
        check(origin[6].some(row => id(row[0]) === partKey && id(row[1]) === rev));
    }
    check(['declared', 'captured', 'matched'].includes(result));
    if (result === 'matched') check(origin[4] === 'complete');
    if (scope === null) {
        check(result === 'declared');
    } else {
        let previousEnd = 0;
        for (const row of list(scope, 1, 256)) {
            const [start, end] = list(row, 2);
            interval(start, end, samples(asset[4]));
            check(start >= previousEnd);
            previousEnd = end;
        }
    }
    text(role);
    if (credit !== null) text(credit);
    text(method);
    text(policy);
    integer(time);
    for (const exclusion of list(exclusions, 0, 32)) text(exclusion);
    return body;
}
