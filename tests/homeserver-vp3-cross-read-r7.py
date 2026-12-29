"""Two-source, offline Format 1.0 cross-read, using synthetic signals only.

Run with an explicit trusted HomeServer source checkout. Logs only case names,
dispositions, counts, digests and decoder results. No files or keys accepted.
"""
import argparse
from dataclasses import replace
import hashlib
import io
import json
from pathlib import Path
import sys

import numpy as np
from PIL import Image

import vp3_reference_reader as ref
from vp3_reference_audio import sequential


def equal(left, right, label):
    if left != right:
        raise AssertionError(label)


def category(reader):
    try:
        view = reader()
    except ValueError as exc:
        name = str(exc)
        return (name if name in ("unsupported", "locked", "claim_needed", "trust_required")
                else "invalid"), None
    if view.damaged:
        return "incomplete", view
    return "usable", view


def change(row, pos, value):
    return row[:pos]+[value]+row[pos+1:]


def flip(data, pos):
    pos %= len(data)
    return data[:pos]+bytes([data[pos] ^ 1])+data[pos+1:]


def edition_with_image(kind, width=16, height=12):
    def insert(body, children, storage, parts, extras):
        buffer = io.BytesIO()
        Image.new("RGB", (16, 12), "blue").save(buffer, kind.upper())
        raw = buffer.getvalue()
        item = new_id()
        body[8].append([item, kind, len(raw), ref.sha(raw), [width, height, "Fixture", None]])
        body[5][6] = item
        body[7].append(["photos", "Cover", "en", [item]])
        storage.append([item, 0, len(raw), [ref.sha(raw)]])
        parts.append(raw)
    return insert


def malformed_notes(body, children, storage, parts, extras):
    parts[1] = flip(parts[1], -1)
    storage[1][3] = [ref.sha(parts[1])]


def fork(history, sign):
    history.append(sign(change(history[0][2], 8, "disputed")))


def origin_with_layers(body, children, storage, parts, extras):
    origin = body[9][0]
    layer = [new_id(), new_id(), "tone", "synth", "documented", 44100, 5000, [],
             [[0, 5000, 0, 5000, "left"]], ["generated marker"]]
    origin[4] = "partial"
    origin[6][0][3] = "mix"
    origin[6][0][7] = [layer[:2]]
    origin[6].append(layer)


def verify(brand):
    rows = {}

    def compare(name, sample, expected="usable", *, gap=False, credit=None):
        if name in rows:
            raise AssertionError("duplicate case: "+name)
        result, native = category(sample.open)
        other, comparison = category(lambda: ref.read(sample))
        equal((result, other), (expected, expected), f"{name}: native {result}, reference {other}, expected {expected}")
        row = dict(result=result, sha256=hashlib.sha256(sample.media).hexdigest())
        rows[name] = row
        if native is None:
            return
        equal(native.unit, comparison.unit, name+" unit")
        equal(native.listener, comparison.listener, name+" listener")
        equal([r[0] for r in native.tracks], comparison.order, name+" order")
        equal(native.damaged, comparison.damaged, name+" dependent damage")
        equal(native.evidence_gap, gap, name+" native evidence")
        equal(comparison.gap, gap, name+" reference evidence")
        wanted = {key: credit for key in comparison.order} if credit else {}
        equal({k: v[0]["credit"] for k, v in native.evidence.items()}, wanted, name+" credit")
        equal(comparison.credits, wanted, name+" reference credit")
        equal(set(native.assets)-native.damaged, set(comparison.assets), name+" inventory")
        for key, plain in comparison.assets.items():
            asset = native.assets[key]
            equal(ref.sha(plain), asset.fingerprint, name+" plain hash")
            if asset.kind in ("text", "cues"):
                decoded = plain.decode() if asset.kind == "text" else ref.parse(plain)
                equal(native._small(asset), decoded, name+" tab")
            elif asset.kind in ("png", "jpeg"):
                with Image.open(io.BytesIO(native._small(asset))) as img:
                    equal(img.size, (16, 12), name+" picture")
        row.update(assets=len(comparison.assets), occurrences=len(comparison.order), gap=gap)
        return native, comparison

    def generated(**kw):
        def name(m, c, s):
            m[5][0] = brand + " test edition"
        return issue(seconds=1, edit=name, **kw)

    for count in (0, 1, 2, 40, 41):
        sample, expected = edition(brand, count)
        if count in (0, 41):
            compare("tracks-"+str(count), sample, "invalid")
        else:
            _, view = compare("tracks-"+str(count), sample, credit="Correction")
            equal(view.order, expected["order"], "issued order")
            equal(view.unit, expected["unit"], "issued unit")

    for rate, channels, variable in ((44100, 1, False), (48000, 2, True)):
        label = "vbr" if variable else "cbr"
        sample, _ = edition(brand, 2, rate, channels, variable, seconds=16)
        native, view = compare(label, sample, credit="Correction")
        asset = native.audio(0)
        raw = view.assets[asset.name]
        gold = sequential(raw, asset.detail)
        if len(raw) <= 262144:
            raise AssertionError("fixture lacks second encrypted block")
        offset, frame = 0, 0
        while offset < 262144:
            code = raw[offset+2]
            bitrate = {10: 160, 11: 192, 9: 128}[code >> 4]
            offset += 144000*bitrate//rate+((code >> 1) & 1)
            frame += 1
        block = frame*1152-asset.detail[3]
        seek = asset.detail[5][1][0]*1152-asset.detail[3]
        positions = [0, 1, seek-1, seek, seek+1, block-1152, block-1, block, block+1, len(gold)-1]
        peak = 0
        for i, start in enumerate(positions):
            actual = np.frombuffer(b"".join(native.pcm(i % 2, start)), dtype="<i2").reshape(-1, channels)
            expected = gold[start:]
            equal(actual.shape, expected.shape, label+" decoded length")
            peak = max(peak, int(np.abs(actual-expected).max()))
            if start == 0:
                equal(np.abs(actual.astype(np.int32)).argmax(axis=0).tolist(),
                      np.abs(gold).argmax(axis=0).tolist(), label+" marker locations")
        if peak > 2:
            raise AssertionError("PCM disagreement above two signed-16 levels")
        rows[label].update(samples=len(gold), max_delta=peak, seek_positions=positions)

    sample, foreign = generated(), generated()
    raw = sample.media
    for name, other, expected in (
        ("factory", raw[:-65536], "claim_needed"),
        ("short", raw[:-1], "invalid"), ("long", raw+b"!", "invalid"),
        ("double-license", raw+raw[-65536:], "invalid"),
        ("wrong-envelope", raw[:-65536]+foreign.media[-65536:], "locked"),
        ("factory-short", raw[:-65537], "invalid"), ("empty", b"", "invalid"),
        ("pilot-magic", b"VP3P"+raw[4:], "unsupported"), ("zip", b"PK\x03\x04"+raw[4:], "unsupported"),
        ("wrong-magic", flip(raw, 7), "unsupported"), ("major", flip(raw, 8), "unsupported"),
        ("minor", flip(raw, 9), "unsupported"), ("feature", flip(raw, 11), "unsupported"),
        ("reserved", flip(raw, 45), "unsupported"), ("short-index", raw[:12]+bytes(4)+raw[16:], "invalid"),
        ("long-index", raw[:12]+(4194321).to_bytes(4, "big")+raw[16:], "invalid"),
        ("long-factory", raw[:16]+(268369921).to_bytes(8, "big")+raw[24:], "invalid"),
        ("identity", flip(raw, 24), "trust_required"), ("seal", flip(raw, sample.offset-1), "invalid"),
        ("index", flip(raw, 49), "invalid"), ("audio-damage", flip(raw, sample.offset), "incomplete"),
        ("cue-damage", flip(raw, -65537), "incomplete"), ("envelope-prefix", flip(raw, -65536), "invalid"),
        ("envelope-tag", flip(raw, -1), "locked"),
    ):
        pair = compare(name, replace(sample, media=other), expected)
        if name == "audio-damage":
            native, _ = pair
            for row in (0, 1):
                try:
                    next(native.pcm(row))
                except ValueError as exc:
                    equal(str(exc), "damaged_track", name)
                else:
                    raise AssertionError("damaged occurrence played")
        if name == "cue-damage":
            equal(next(pair[0].pcm(0)), next(sample.open().pcm(0)), "independent audio")

    for name, kwargs in (
        ("wrong-backup", dict(backup=foreign.backup)),
        ("wrong-secret", dict(password=foreign.password)),
        ("other-listener", dict(backup=foreign.backup, password=foreign.password)),
        ("owner-tag", dict(backup=flip(sample.backup, -1))),
        ("owner-prefix", dict(backup=flip(sample.backup, 0))),
        ("owner-secret-padding", dict(password=sample.password+b"=")),
        ("no-backup", dict(backup=b"")), ("no-secret", dict(password=b"")),
    ):
        compare(name, replace(sample, **kwargs), "locked")
    compare("wrong-root", replace(sample, root=foreign.root), "invalid")
    compare("trust-signature", replace(sample, snapshot=flip(sample.snapshot, -1)), "invalid")
    compare("other-archive", replace(sample, root=foreign.root, snapshot=foreign.snapshot), "trust_required")
    for idx, value, label in (
        (2, new_id(), "unit"), (3, new_id(), "root"), (4, new_id(), "edition"),
        (5, bytes(32), "inventory"), (6, bytes(32), "binding"), (7, bytes(32), "factory"),
        (8, new_id(), "holder"), (9, 2, "version"), (10, bytes(32), "recipient"),
        (11, 0, "none"), (11, 1, "play-only"), (11, 2, "copy-only"), (11, 7, "extra-rights"),
    ):
        altered = generated(change_grant=lambda row: row.__setitem__(idx, value))
        compare("grant-"+label, altered, "invalid")
    for key, modify in (
        ("nonzero-padding", lambda p: p[:-1]+b"1"),
        ("empty-grant", lambda p: bytes(4)+p[4:]),
        ("oversize-grant", lambda p: (65477).to_bytes(4, "big")+p[4:]),
    ):
        compare(key, generated(change_plain=modify), "invalid")

    for name, change_fields, result in (
        ("ep", lambda m, c, s, p, e: m.__setitem__(4, "ep"), "usable"),
        ("opaque-extension", lambda m, c, s, p, e: e.append(["qa", bytes(4096)]), "usable"),
        ("oversize-extension", lambda m, c, s, p, e: e.append(["qa", bytes(4097)]), "invalid"),
        ("extension-order", lambda m, c, s, p, e: e.extend([["b", b""], ["a", b""]]), "invalid"),
        ("extension-duplicate", lambda m, c, s, p, e: e.extend([["x", b""], ["x", b""]]), "invalid"),
        ("extension-limit", lambda m, c, s, p, e: e.extend([[str(i+10), b""] for i in range(17)]), "invalid"),
        ("extra-depth", lambda m, c, s, p, e: c[0].append(c[1]), "invalid"),
        ("detached", lambda m, c, s, p, e: c.pop(), "invalid"),
        ("foreign-root", lambda m, c, s, p, e: c[1].__setitem__(2, new_id()), "invalid"),
        ("foreign-unit", lambda m, c, s, p, e: c[0].__setitem__(3, new_id()), "invalid"),
        ("duplicate-wrapper", lambda m, c, s, p, e: c[1].__setitem__(1, c[0][1]), "invalid"),
        ("child-rights", lambda m, c, s, p, e: c[0].__setitem__(5, 1), "invalid"),
        ("wrapper-order", lambda m, c, s, p, e: c.reverse(), "invalid"),
        ("duplicate-occurrence", lambda m, c, s, p, e: m[6][0].__setitem__(0, m[6][1][0]), "invalid"),
        ("orphan", lambda m, c, s, p, e: m[6][1][8].clear(), "invalid"),
        ("wrong-audio", lambda m, c, s, p, e: m[6][1].__setitem__(7, m[8][1][0]), "invalid"),
        ("no-origin", lambda m, c, s, p, e: m[9].clear(), "invalid"),
        ("origin-order", lambda m, c, s, p, e: m[9][0][5].reverse(), "invalid"),
        ("mixed-sources", origin_with_layers, "usable"),
        ("unknown-tab", lambda m, c, s, p, e: m[7].append(["script", "unsafe", None, None]), "unsupported"),
        ("album-cues", lambda m, c, s, p, e: m[7].append(["lyrics", "wrong", None, m[8][2][0]]), "invalid"),
        ("tab-limit", lambda m, c, s, p, e: m[7].extend(m[6][1][8]*33), "invalid"),
        ("storage-order", lambda m, c, s, p, e: s.reverse(), "invalid"),
        ("extra-hash", lambda m, c, s, p, e: s[0][3].append(bytes(32)), "invalid"),
        ("bad-hash", lambda m, c, s, p, e: s[0][3].__setitem__(0, bytes(32)), "incomplete"),
        ("audio-compressed", lambda m, c, s, p, e: s[0].__setitem__(1, 1), "invalid"),
        ("bad-zlib", malformed_notes, "incomplete"),
        ("check-raw-digest", lambda m, c, s, p, e: m[8][1].__setitem__(3, bytes(32)), "incomplete"),
        ("empty-timeline", lambda m, c, s, p, e: m[8][0][4].__setitem__(2, 1), "invalid"),
        ("seek-origin", lambda m, c, s, p, e: m[8][0][4][5][0].__setitem__(1, 2), "invalid"),
        ("false-offset", lambda m, c, s, p, e: m[8][0][4][5].append([5, 8]), "incomplete"),
        ("png", edition_with_image("png"), "usable"),
        ("jpeg", edition_with_image("jpeg"), "usable"),
        ("oversize-picture", edition_with_image("png", 4097), "invalid"),
        ("pixel-limit", edition_with_image("png", 4096, 2049), "invalid"),
    ):
        compare(name, generated(prepare=change_fields), result)
    for idx, title in ((3, "start"), (4, "end")):
        for n in (0, 8191, 8192, 8193):
            case = generated(prepare=lambda m, c, s, p, e: m[8][0][4].__setitem__(idx, n))
            result = compare("trim-"+title+"-"+str(n), case, "usable" if n <= 8192 else "invalid")
            if result:
                native, view = result
                track = native.audio(0)
                gold = sequential(view.assets[track.name], track.detail)
                data = np.frombuffer(b"".join(native.pcm(0)), dtype="<i2").reshape(-1, 2)
                equal(data.shape, gold.shape, "trim length")
                if int(np.abs(data-gold).max()) > 2:
                    raise AssertionError("trim disagreement")
    for states, credit in ((("corrected",), "Correction"), (("withdrawn",), None),
                           (("disputed",), None), (("corrected", "disputed", "confirmed"), "Correction")):
        compare("evidence-"+"-".join(states), generated(states=states), credit=credit)
    for scenario, args in (
        ("fork", dict(states=("confirmed",), change_updates=fork)),
        ("gap", dict(states=("corrected", "confirmed"), change_updates=lambda rows, _: rows.__delitem__(slice(1, None)))),
        ("unrelated-recording", dict(states=("confirmed",), change_fact=lambda row: row.__setitem__(7, bytes(32)))),
    ):
        compare(scenario, generated(**args), gap=True)
    package = generated(states=("corrected",))
    compare("truncated-correction", replace(package, corrections=package.corrections[:-1]), gap=True)
    compare("no-correction", replace(package, corrections=None), gap=True)
    return rows


if __name__ == "__main__":
    parser = argparse.ArgumentParser()
    parser.add_argument("native", type=Path, help="trusted HomeServer source checkout")
    args = parser.parse_args()
    sys.path.insert(0, str(args.native.resolve()/"tests"))
    from owned_music_r7 import issue, new_id
    from reader_corpus_r7 import edition

    for publisher in ("vp3", "stoneward"):
        observed = verify(publisher)
        print(json.dumps(dict(profile="VP3M 1.0", synthetic_publisher=publisher, cross_reads=len(observed),
                              cases=observed, production_authorized=False, product_certification=False,
                              actual_store_used=False, physical_device=False)), flush=True)
