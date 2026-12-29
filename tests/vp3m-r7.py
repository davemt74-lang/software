"""Compare two product readers with the frozen, independent R7 QA implementations.

Run from VP3 using trusted software (b497ae022683) and Otro (2fda24eb9b1f)
R7 checkouts. Install the HomeServer test dependencies and libmpg123.so.0.

python3 -B tests/vp3m-r7.py /path/cloud-r7 /path/home-r7 /path/stoneward --limits

Only disposable fixture material belongs here. --input accepts a *test* packager
output directory in the vp3m-check.mjs layout. No network or live issuer.
"""
import argparse
import gc
from dataclasses import replace
from hashlib import sha256
import importlib.util
import json
from pathlib import Path
import subprocess
import sys
import tempfile
from unittest.mock import patch


VP3 = Path(__file__).resolve().parents[1]
FIELDS = {"media": "media.vp3", "backup": "backup.vp3b", "password": "secret",
          "root": "root", "snapshot": "snapshot.vp3t"}
MIB = 1 << 20


def load_suite(cloud, home):
    sys.dont_write_bytecode = True
    sys.path[:0] = [str(home / "tests"), str(cloud / "tests")]
    from owned_music_r7 import issue, new_id
    from reader_corpus_r7 import edition

    spec = importlib.util.spec_from_file_location(
        "vp3m_cross", cloud / "tests/homeserver-vp3-cross-read-r7.py")
    suite = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(suite)
    suite.issue, suite.new_id, suite.edition = issue, new_id, edition
    return suite


def official(suite, brand):
    # Observe the comparison reader's inputs without changing any disposition.
    # Reuse the exact bytes read by both original parsers, including malformed files.
    samples = []
    original = suite.ref.read

    def observe(sample):
        samples.append(sample)
        return original(sample)

    with patch.object(suite.ref, "read", observe):
        cases = suite.verify(brand)
    if len(cases) != 110:
        raise AssertionError("Unexpected R7 corpus revision")
    for (name, record), sample in zip(cases.items(), samples, strict=True):
        if sha256(sample.media).hexdigest() != record["sha256"]:
            raise AssertionError("R7 corpus order changed")
        # Phase 2 compares the portable file only. Optional .vp3u sidecar
        # histories were exercised separately inside the unchanged R7 suite.
        yield name, replace(sample, corrections=None), record["result"]

    image = suite.issue(seconds=1, prepare=suite.edition_with_image("png"))
    yield "localized-photo", replace(image, media=suite.flip(image.media, -65537)), "incomplete"


def expected(suite, sample, wanted):
    outcome, album = suite.category(sample.open)
    suite.equal(outcome, wanted, f"native {outcome}, expected {wanted}")
    result = {"status": outcome}
    if album:
        result.update(unit=album.unit.hex(), order=[t[0].hex() for t in album.tracks], rights=3,
                      damaged=sorted(k.hex() for k in album.damaged),
                      digests={k.hex(): a.fingerprint.hex() for k, a in album.assets.items()
                               if k not in album.damaged},
                      cues={k.hex(): album._small(a) for k, a in album.assets.items()
                            if a.kind == "cues" and k not in album.damaged})
    if len(sample.media) <= 8*MIB:
        status, view = suite.category(lambda: suite.ref.read(sample))
        suite.equal(status, outcome, f"Cloud R7 {status}, native {outcome}")
        if view:
            suite.equal(view.unit, album.unit, "R7 unit")
            suite.equal(view.order, [t[0] for t in album.tracks], "R7 track order")
            suite.equal(view.damaged, album.damaged, "R7 damage")
            suite.equal({k.hex(): sha256(raw).hexdigest() for k, raw in view.assets.items()},
                        result["digests"], "R7 decoded digests")
            for key, cues in result["cues"].items():
                suite.equal(suite.ref.parse(view.assets[bytes.fromhex(key)]), cues, "R7 cues")
    return result


def stage(folder, sample):
    folder.mkdir(mode=0o700)
    for field, name in FIELDS.items():
        (folder / name).write_bytes(getattr(sample, field))


def compare(label, want, got):
    if got.get("status") != want["status"]:
        raise AssertionError(f"{label}: expected {want['status']}, observed {got.get('status')}")
    for key in want:
        value = got.get(key)
        if key == "damaged" and isinstance(value, list):
            value = sorted(value)
        if value != want[key]:
            raise AssertionError(f"{label}: differing {key}")


def run_checks(adapters, cases, stream):
    failures = []
    for name, script in adapters:
        args = ["node", "--max-old-space-size=96", str(script)]
        if stream:
            inputs = "".join(str(folder)+"\n" for _, folder, _ in cases)
            output = subprocess.run(args+["--stream"], input=inputs, text=True, check=True,
                                    stdout=subprocess.PIPE, timeout=240).stdout.splitlines()
        else:
            output = [subprocess.check_output(args+[str(folder)], text=True, timeout=180)
                      for _, folder, _ in cases]
        for (label, _, want), line in zip(cases, output, strict=True):
            try:
                compare(f"{name}/{label}", want, json.loads(line))
            except AssertionError as exc:
                failures.append(str(exc))
    if failures:
        raise AssertionError("\n".join(failures))


def small(suite, adapters, brand):
    with tempfile.TemporaryDirectory(prefix="vp3m-cross-") as temp:
        cases = []
        for label, sample, wanted in official(suite, brand):
            folder = Path(temp) / label
            stage(folder, sample)
            cases.append((label, folder, expected(suite, sample, wanted)))
        run_checks(adapters, cases, stream=True)
    print(f"PASS {brand} synthetic publisher, {len(cases)} cases per product against both R7 readers", flush=True)


def large(suite, adapters, size):
    from app.services.vp3_reader_r7 import Album, Trust
    from owned_music_limits_r7 import boundary

    with tempfile.TemporaryDirectory(prefix="vp3m-limits-") as temp:
        folder = Path(temp) / "signed"
        sample = boundary(size)
        want = expected(suite, sample, "usable")
        credentials = (sample.backup, sample.password, Trust(sample.root, sample.snapshot))
        stage(folder, sample)
        del sample  # release the 256 MiB fixture before running either product
        gc.collect()
        run_checks(adapters, [(str(size), folder, want)], stream=False)
        # Preserve the signed length in the header and test an extra and missing
        # byte on disk. The independently signed limit-minus-one file is valid.
        path = folder / FIELDS["media"]
        for change in (1, -1):
            with path.open("r+b") as media:
                media.truncate(size+change)
                status, _ = suite.category(lambda: Album(media, *credentials))
                suite.equal(status, "invalid", "native accepted a length mismatch")
            run_checks(adapters, [(f"{size} {change:+d}", folder, {"status": "invalid"})], stream=False)
    print(f"PASS {size} signed bytes, native R7 and both products, adjacent lengths rejected by both products",
          flush=True)


def writer_input(suite, adapters, folder):
    from owned_music_r7 import Copy

    caps = dict(media=8*MIB, backup=512, password=43, root=32, snapshot=MIB)
    for key, name in FIELDS.items():
        path = folder / name
        if not path.is_file() or path.is_symlink() or not 0 < path.stat().st_size <= caps[key]:
            raise ValueError(f"Expected a small synthetic {name} fixture")
    sample = Copy(**{field: (folder / name).read_bytes() for field, name in FIELDS.items()}, offset=0)
    want = expected(suite, sample, "usable")
    run_checks(adapters, [("packager", folder, want)], stream=False)
    print("PASS packager fixture opened by native R7, Cloud R7 and both products", flush=True)


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    for name in ("cloud_r7", "home_r7", "stoneward"):
        parser.add_argument(name, type=Path)
    parser.add_argument("--limits", action="store_true")
    sizes = (64*MIB, 256*MIB-1, 256*MIB)
    parser.add_argument("--limit-bytes", type=int, choices=sizes, help=argparse.SUPPRESS)
    parser.add_argument("--input", action="append", type=Path, default=[])
    args = parser.parse_args()
    products = [(name, repo / "tests/vp3m-check.mjs")
                for name, repo in (("vp3", VP3), ("stoneward", args.stoneward.resolve()))]
    if args.limits:
        # The native generator holds the signed fixture in memory. Give each size
        # a clean process and release the buffers before loading any other corpus.
        for target in sizes:
            subprocess.run([sys.executable, "-B", __file__, args.cloud_r7, args.home_r7,
                            args.stoneward, "--limit-bytes", str(target)], check=True, timeout=360)
    qa = load_suite(args.cloud_r7.resolve(), args.home_r7.resolve())
    if args.limit_bytes is not None:
        large(qa, products, args.limit_bytes)
        sys.exit(0)
    for publisher in ("vp3", "stoneward"):
        small(qa, products, publisher)
    for directory in args.input:
        writer_input(qa, products, directory.resolve())
