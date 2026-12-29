"""Independent Format 1.0 wire checks for ephemeral conformance fixtures only.

No HomeServer imports or I/O, no trusted-user input or production issuance.
This small comparison reader supports the synthetic subset used by the test
suite. It never returns a content key or grants playback to an application.
"""
import base64
from dataclasses import dataclass
from hashlib import sha256
import io
import re
import struct
import zlib

from Cryptodome.Cipher import AES
from Cryptodome.Protocol import DH, HPKE
from Cryptodome.Signature import eddsa


def check(ok, why="invalid"):
    if not ok:
        raise ValueError(why)


def sha(data):
    return sha256(data).digest()


def cbor(value):
    if value is None:
        return b"\xf6"
    if isinstance(value, list):
        kind, n, data = 4, len(value), b"".join(cbor(item) for item in value)
    elif isinstance(value, int):
        kind, n, data = 0, value, b""
    else:
        kind = 2 if isinstance(value, bytes) else 3
        data = value if kind == 2 else value.encode()
        n = len(data)
    if n < 24:
        return bytes([kind*32+n])+data
    for i, size in enumerate((1, 2, 4, 8)):
        if n < 256**size:
            return bytes([kind*32+24+i])+n.to_bytes(size, "big")+data
    raise ValueError("invalid")


def parse(data):
    reader = io.BytesIO(data)
    count = 0

    def take(n):
        check(n <= len(data)-reader.tell())
        return reader.read(n)

    def field(level):
        nonlocal count
        count += 1
        check(level <= 20 and count <= 262144)
        tag = take(1)[0]
        if tag == 246:
            return None
        kind, n = tag >> 5, tag & 31
        check(n <= 27 and kind in (0, 2, 3, 4))
        if n >= 24:
            n = int.from_bytes(take((1, 2, 4, 8)[n-24]), "big")
        if kind == 0:
            check(n <= 2**53-1)
            return n
        if kind == 4:
            check(n <= 262144-count)
            return [field(level+1) for _ in range(n)]
        if kind == 2:
            return take(n)
        check(1 <= n <= 4096)
        value = take(n).decode("utf-8")
        check(not re.search(r"[\x00-\x08\x0b-\x1f]", value))
        return value

    item = field(1)
    check(cbor(item) == data)
    return item


def decrypt(key, nonce, payload, aad):
    check(len(key) == 32 and len(nonce) == 12 and len(payload) >= 16)
    cipher = AES.new(key, AES.MODE_GCM, nonce=nonce)
    cipher.update(aad)
    return cipher.decrypt_and_verify(payload[:-16], payload[-16:])


def verify(pk, message, signature):
    check(len(pk) == 32 and len(signature) == 64)
    eddsa.new(eddsa.import_public_key(pk), mode="rfc8032").verify(message, signature)


def signed(record, kind, pk):
    label, kid, body, sig = record
    check(label == kind and kid == sha(pk)[:16] and body[0] == 1)
    verify(pk, cbor(["VP3/1/record", kind, kid, body]), sig)
    return body


def authority(f):
    _, seq, stamp, entries = signed(parse(f.snapshot), "trust", f.root)
    check(seq > 0 and stamp >= 0 and 1 <= len(entries) <= 4096)
    keys = {}
    for kid, pk, role, space, state in entries:
        check(kid == sha(pk)[:16] and kid not in keys and pk != f.root)
        check(state in ("active", "retired", "compromised"))
        check(role in ("evidence", "distribution", "publisher", "purchase"))
        check(valid_id(space) if role in ("publisher", "evidence") else space is None)
        keys[kid] = (pk, role, space, state)

    def lookup(kid, role, namespace=None):
        check(kid in keys, "trust_required")
        public, actual, space, state = keys[kid]
        check((actual, space) == (role, namespace) and state != "compromised", "trust_required")
        return public
    return lookup


def valid_id(val):
    return isinstance(val, bytes) and len(val) == 16 and any(val)


def owner(f, h, binding):
    backup = f.backup
    check(36 < len(backup) <= 512 and backup[:8] == b"VP3B\x01\0\0\0")
    secret = base64.urlsafe_b64decode(f.password+b"=")
    check(base64.urlsafe_b64encode(secret) == f.password+b"=")
    v, listener, serial, sk, pk = parse(decrypt(secret, backup[8:20], backup[20:], b"VP3/1/backup"+backup[:20]))
    check(v == 1 and valid_id(listener) and serial >= 1)
    recipient = DH.import_x25519_private_key(sk)
    check(recipient.public_key().export_key(format="raw") == pk)

    def unseal(data, prefix, kind):
        check(data[:8] == prefix)
        context = HPKE.new(receiver_key=recipient, aead_id=HPKE.AEAD.AES256_GCM,
                           info=b"VP3/1/"+kind+binding, enc=data[8:40])
        return context.unseal(data[40:], auth_data=prefix+h)

    return listener, serial, pk, unseal


def purchase(f, h, binding, key):
    check(f.media[-65536:-65528] == b"VP3L\x01\0\0\0")
    try:
        listener, serial, pk, unseal = owner(f, h, binding)
        clear = unseal(f.media[-65536:], b"VP3L\x01\0\0\0", b"license")
    except (TypeError, ValueError, IndexError, KeyError) as exc:
        raise ValueError("locked") from exc
    n, = struct.unpack_from(">I", clear)
    check(len(clear) == 65480 and 1 <= n <= 65476 and not any(clear[4+n:]))
    record = parse(clear[4:4+n])
    grant = signed(record, "license", key(record[1], "purchase"))
    check(len(grant) == 14 and all(valid_id(grant[i]) for i in (1, 2, 3, 4, 8)))
    check(all(isinstance(grant[i], bytes) and len(grant[i]) == 32 for i in (5, 6, 7, 10, 13)))
    check(grant[9] == serial and grant[11] == 3 and grant[6] == binding)
    check(sha(cbor(["VP3/1/holder", grant[2], grant[8], serial, pk])) == grant[10])
    return grant, listener, unseal


def validate_index(body, children, unit, root, extras):
    kind, tracks, assets = body[4], body[6], body[8]
    check(kind in ("single", "album", "ep") and 1 <= len(tracks) <= 40)
    check(len(children) == (0 if kind == "single" else len(tracks)))
    check(kind != "single" or len(tracks) == 1)
    check(len(extras) <= 16)
    last = ""
    for tag, value in extras:
        check(tag > last and re.fullmatch("[a-z0-9.-]{1,64}", tag) and isinstance(value, bytes)
              and len(value) <= 4096)
        last = tag
    wrappers, order, expected = {root}, [], {}
    inventory = {entry[0]: entry[1] for entry in assets}
    check(1 <= len(inventory) == len(assets) <= 1024)
    references = set()
    tab_count = 0
    for i, row in enumerate(tracks):
        occurrence, content, revision, disc, number, title, version, audio, tabs = row
        check(all(valid_id(val) for val in (occurrence, content, revision, audio)))
        check(occurrence not in order and 0 < disc <= 255 and 0 < number <= 255)
        check(title and inventory.get(audio) == "mp3")
        order.append(occurrence)
        expected.setdefault((content, revision, audio), []).append(occurrence)
        references.add(audio)
        if children:
            node = children[i][1]
            check(valid_id(node) and node not in wrappers)
            check(children[i] == [1, node, root, unit, occurrence, 3])
            wrappers.add(node)
    for i, tabs in enumerate([body[7]] + [row[8] for row in tracks]):
        tab_count += len(tabs)
        check(len(tabs) <= 32 and tab_count <= 256)
        for kind, label, language, target in tabs:
            check(kind in ("notes", "credits", "lyrics", "custom", "photos"), "unsupported")
            if kind == "custom":
                continue
            if kind == "photos":
                references.update(target)
            else:
                check(inventory.get(target) == "text" or
                      (i and kind == "lyrics" and inventory.get(target) == "cues"))
                references.add(target)
    references.update(v for v in body[5][6:8] if v is not None)
    for version, content, revision, audio, state, seq, parts in body[9]:
        check(version == 1 and expected.pop((content, revision, audio), None) == seq)
        check(parts and state in ("complete", "partial", "unknown"))
    check(not expected)
    for _, key in body[10]:
        check(key not in references and inventory[key] == "fact")
        references.add(key)
    check(references == set(inventory))
    return order


def frames(raw, info):
    rate, channels, count, start, end, table = info
    check(rate in (44100, 48000) and channels in (1, 2) and 0 <= start <= 8192 and 0 <= end <= 8192)
    check(0 < count*1152-start-end <= rate*7200 and table and table[0] == [0, 0])
    check(all(0 < b[0]-a[0] <= 400 and a[1] < b[1] for a, b in zip(table, table[1:])))
    check(1 <= count-table[-1][0] <= 400)
    offsets = dict(table)
    pos = 0
    for i in range(count):
        header, = struct.unpack_from(">I", raw, pos)
        check(header >> 17 == 0x7ffd and header & 3 != 2)
        bitrate = (0, 32, 40, 48, 56, 64, 80, 96, 112, 128, 160, 192, 224, 256, 320, 0)[(header >> 12) & 15]
        check(bitrate and (header >> 10) & 3 == int(rate == 48000))
        check(channels == (1 if (header >> 6) & 3 == 3 else 2))
        if i in offsets:
            side = pos+(4 if header & 0x10000 else 6)
            check(offsets[i] == pos and struct.unpack_from(">H", raw, side)[0] < 128)
        pos += 144000*bitrate//rate + ((header >> 9) & 1)
    check(pos == len(raw))


def unpack(raw, meta, method):
    key, kind, n, fingerprint, info = meta
    if method:
        inflater = zlib.decompressobj()
        raw = inflater.decompress(raw, n+1)
        check(inflater.eof and not inflater.unused_data and not inflater.unconsumed_tail)
    check(len(raw) == n and sha(raw) == fingerprint)
    if kind == "mp3":
        frames(raw, info)
    elif kind == "cues":
        cues = parse(raw)
        check(1 <= len(cues) <= 4096)
        previous = 0
        for begin, stop, line in cues:
            check(previous <= begin < stop and isinstance(line, str))
            previous = stop
    elif kind == "text":
        check(not re.search(r"[\x00-\x08\x0b-\x1f]", raw.decode()))
    return raw


def evidence(claims, unseal, key, binding, manifest, raw):
    """Independently walk the signed correction chains in the synthetic fixture."""
    if not manifest[10]:
        return {}
    check(claims and len(claims) <= 1 << 20)
    version, target, updates = parse(unseal(claims, b"VP3U\x01\0\0\0", b"update"))
    check(version == 1 and binding == target and 0 < len(updates) <= 64)
    records = {}
    for item in updates:
        row = signed(item, "update", key(item[1], "evidence", item[2][1]))
        old = records.setdefault((row[3], row[5]), item)
        check(old == item)
    output = {}
    for statement, asset in manifest[10]:
        original = parse(raw[asset])
        fact = signed(original, "fact", key(original[1], "evidence", original[2][2]))
        check(fact[1] == statement and fact[3] == manifest[2] and fact[7] == sha(raw[fact[6]]))
        previous = first = sha(raw[asset])
        state = "confirmed"
        sequence = sorted(index for source, index in records if source == statement)
        for i, index in enumerate(sequence, 1):
            item = records.pop((statement, index))
            _, who, edition, subject, anchor, serial, parent, when, state, newer, reason = item[2]
            check(i == index and anchor == first and parent == previous and who == fact[2] and edition == fact[3])
            check(state in ("corrected", "confirmed", "withdrawn", "disputed"))
            if state == "corrected":
                replacement = signed(newer, "fact", key(newer[1], "evidence", who))
                check(replacement[2:13] == fact[2:13] and replacement[1] != fact[1])
                fact = replacement
            else:
                check(newer is None)
            previous = sha(cbor(item))
        if state in ("confirmed", "corrected"):
            for track in manifest[6]:
                if track[1:3] == fact[4:6] and track[7] == fact[6]:
                    output[track[0]] = fact[13]
    check(not records)
    return output


@dataclass
class View:
    unit: bytes
    listener: bytes
    order: list
    assets: dict
    damaged: set
    credits: dict
    gap: bool


def read(f):
    check(48 < len(f.media) <= 8 << 20)  # bounded in-memory test reader
    key = authority(f)
    h = f.media[:48]
    magic, version, flags, d, end, kid, reserved = struct.unpack(">8sHHIQ16s8s", h)
    check((magic, version, flags, reserved) == (b"VP3M\r\n\x1a\n", 256, 0, bytes(8)), "unsupported")
    check(17 <= d <= (4 << 20)+16 and 112+d < end <= 268369920)
    check(len(f.media)-end in (0, 65536))
    index, seal = f.media[48:48+d], f.media[48+d:112+d]
    verify(key(kid, "distribution"), b"VP3/1/seal"+h+index, seal)
    check(len(f.media) != end, "claim_needed")
    binding = sha(h+index+seal)
    grant, listener, unseal = purchase(f, h, binding, key)
    content_key = grant[-1]
    v, unit, root, children, edition, storage, extras = parse(decrypt(content_key, bytes(12), index, b"VP3/1/index"+h))
    check(v == 1 and [unit, root] == grant[2:4] and unit != root and grant[5] == sha(cbor(edition)))
    body = signed(edition, "edition", key(edition[1], "publisher", edition[2][1]))
    check(body[2] == grant[4] and len(body) == 11)
    order = validate_index(body, children, unit, root, extras)
    check(len(body[8]) == len(storage))
    raw, damaged = {}, set()
    pos, serial, localized = 112+d, 0, False
    for asset, row in zip(body[8], storage):
        name, kind, size, digest, info = asset
        identifier, method, length, hashes = row
        check(identifier == name and valid_id(name) and method in (0, 1))
        check(0 < length <= size <= 8 << 20 and len(hashes) == (length+262143)//262144)
        check((method == 0 and size == length) or
              (method == 1 and kind in ("text", "cues") and length < size <= length*64))
        check(kind in ("mp3", "text", "cues", "fact", "png", "jpeg"), "unsupported")
        if kind == "mp3":
            check(0 <= info[3] <= 8192 and 0 <= info[4] <= 8192)
            check(info[5] and info[5][0] == [0, 0] and 1 <= info[2]-info[5][-1][0] <= 400)
            check(0 < info[2]*1152-info[3]-info[4] <= info[0]*7200)
        if kind in ("png", "jpeg"):
            check(1 <= info[0] <= 4096 and 1 <= info[1] <= 4096 and info[0]*info[1] <= 8388608)
        data = bytearray()
        for i, fingerprint in enumerate(hashes):
            n = min(262144, length-i*262144)
            serial += 1
            check(serial <= 2048 and pos+n+16 <= end and len(fingerprint) == 32)
            try:
                part = decrypt(content_key, serial.to_bytes(12, "big"), f.media[pos:pos+n+16],
                               b"VP3/1/block"+binding+struct.pack(">II", serial, n))
                check(sha(part) == fingerprint)
                data.extend(part)
            except ValueError:
                damaged.add(name)
                localized = True
            pos += n+16
        if name not in damaged:
            try:
                raw[name] = unpack(bytes(data), asset, method)
            except (ValueError, zlib.error, struct.error):
                damaged.add(name)
    check(pos == end and (localized or sha(f.media[:end]) == grant[7]))
    try:
        credits = evidence(f.corrections, unseal, key, binding, body, raw)
    except (ValueError, KeyError, TypeError, IndexError):
        credits = None
    return View(unit, listener, order, raw, damaged, credits or {}, credits is None)
