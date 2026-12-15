#!/usr/bin/env python3
"""Check the downloaded Cloud artifact against the producer and the Git checkout."""
import argparse
import hashlib
import json
from pathlib import Path
import shutil
import stat
import subprocess
import sys
import tempfile
import zipfile

MIB = 1024 * 1024
MANIFEST = 'VP3_RELEASE_MANIFEST.json'
MARKER = 'VP3_RELEASE.json'


def verify(archive, sha256, staged, source, repository, commit, run_id, run_attempt):
    if not 0 < archive.stat().st_size <= 128 * MIB:
        raise ValueError('Archive exceeds the Cloud download limit')
    digest = hashlib.sha256()
    with archive.open('rb') as stream:
        for block in iter(lambda: stream.read(65536), b''):
            digest.update(block)
    if digest.hexdigest() != sha256.removeprefix('sha256:'):
        raise ValueError('Downloaded ZIP does not match the uploaded artifact digest')

    # Only allow exact files and sizes from the producer. Never use the ZIP's
    # own manifest to authorize a path, an extraction size or a command.
    original = (staged / MANIFEST).read_bytes()
    expected = {row['path']: row['bytes'] for row in json.loads(original)['files']}
    expected[MANIFEST] = len(original)
    if not {'.htaccess', MARKER, 'VP3_RELEASE_POLICY.json'} <= expected.keys():
        raise ValueError('Required deployment controls missing')
    if len(expected) > 20001 or sum(expected.values()) > 256 * MIB:
        raise ValueError('Expanded archive exceeds the Cloud verification limit')

    with tempfile.TemporaryDirectory(prefix='vp3-cloud-verify-') as tmp:
        target = Path(tmp)
        with zipfile.ZipFile(archive) as package:
            seen = set()
            for entry in package.infolist():
                name = entry.filename
                if (entry.orig_filename != name or '\\' in name or ':' in name
                        or any(part in ('', '.', '..') for part in name.split('/'))
                        or name.casefold() in seen or name not in expected
                        or entry.flag_bits & 1 or stat.S_IFMT(entry.external_attr >> 16) not in (0, stat.S_IFREG)
                        or entry.file_size != expected[name] or entry.file_size > 64 * MIB):
                    raise ValueError('Invalid, duplicate or unexpected deploy entry: ' + repr(name))
                seen.add(name.casefold())
            if len(seen) != len(expected):
                raise ValueError('Incomplete deployment archive')
            for entry in package.infolist():
                path = target / entry.filename
                path.parent.mkdir(parents=True, exist_ok=True)
                with package.open(entry) as src, path.open('xb') as dest:
                    shutil.copyfileobj(src, dest)
                if path.stat().st_size != entry.file_size:
                    raise ValueError('Truncated deploy entry')

        if (target / MANIFEST).read_bytes() != original or (target / MARKER).read_bytes() != (staged / MARKER).read_bytes():
            raise ValueError('Release metadata changed in transit')
        marker = json.loads((target / MARKER).read_bytes())
        if (marker.get('commit') != commit or marker.get('repository') != repository
                or marker.get('workflow_run_id') != str(run_id) or marker.get('build') != 'vp3-cloud-main-' + commit[:12]):
            raise ValueError('Release marker is for a different build')

        # Rebuild from the extracted bytes using the checked-out verifier.
        # This also checks every eligible Git blob, the policy and the producer attempt.
        subprocess.run([sys.executable, Path(__file__).with_name('github-release-manifest-v1.py'),
                        '--source', source, '--directory', target, '--repository', repository,
                        '--commit', commit, '--run-id', str(run_id), '--run-attempt', str(run_attempt)], check=True)
        if (target / MANIFEST).read_bytes() != original:
            raise ValueError('Manifest differs from the extracted package and exact Git tree')
    print(f'Cloud ZIP verified for {commit} · {len(expected):,} files · SHA-256 {digest.hexdigest()}')


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    for key in ('archive', 'staged', 'source'):
        parser.add_argument('--' + key, required=True, type=Path)
    for key in ('sha256', 'repository', 'commit', 'run-id', 'run-attempt'):
        parser.add_argument('--' + key, required=True)
    verify(**vars(parser.parse_args()))
