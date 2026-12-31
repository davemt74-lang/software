"""Build one private Windows rehearsal kit and verify both storefront sources.
No web root, certificate store, production key or network service is modified.
"""
import argparse
from hashlib import sha256
import json
import os
from pathlib import Path
import subprocess
from tempfile import TemporaryDirectory
import zipfile

from build import build
from check import verify

ROOT = Path(__file__).resolve().parents[2]
FILES = ('Reader.html', 'Reader.sig', 'Reader.pub', 'VP3-Reader-Setup-x64.exe', 'Development.crt')
NAME = 'VP3-Reader-Windows-x64.zip'


def paired(peer):
    for rel in ['tools/vp3-reader', 'assets/vp3-player', 'assets/vp3m']:
        def inventory(root):
            return {p.relative_to(root): p.read_bytes() for p in (root/rel).rglob('*')
                    if p.is_file() and '__pycache__' not in p.parts}
        if not inventory(ROOT) or inventory(ROOT) != inventory(peer):
            raise ValueError('The reviewed reader sources differ in ' + rel)
    for file in ['vp3-player.php', 'assets/vp3m-guest.mjs']:
        if (ROOT/file).read_bytes() != (peer/file).read_bytes():
            raise ValueError('The two reader entry points differ')


def stage(peer, public, dest):
    if ROOT == peer or any(dest.is_relative_to(p) for p in [ROOT, peer]):
        raise ValueError('Supply the other checkout and a private directory outside both sites')
    paired(peer)
    dest.mkdir(mode=0o700, parents=True, exist_ok=False)
    with TemporaryDirectory(dir=dest) as folder:
        work = Path(folder)
        kit = work/'private'
        build(public, kit)
        verify(kit)
        page = subprocess.check_output(['php', '-r', '$_GET["offline"]=1;require "vp3-player.php";'],
            cwd=peer, env=dict(os.environ, VP3_READER_HISTORY=str(kit/'Public')))
        if page != (kit/'Reader.html').read_bytes():
            raise ValueError('Reader bytes differ between the two storefronts')
        payload = {f: (kit/f).read_bytes() for f in FILES}
        manifest = dict(audience='private-test', reader=10, profiles=['VP3M 1.0', 'VP3M 1.1'],
                        sha256={f: sha256(data).hexdigest() for f, data in payload.items()})
        archive = work/NAME
        with zipfile.ZipFile(archive, 'x', compression=zipfile.ZIP_DEFLATED) as z:
            for f, data in payload.items():
                z.writestr(f, data)
            z.writestr('Release.json', json.dumps(manifest, sort_keys=True))
        with zipfile.ZipFile(archive) as z:
            if z.testzip() or any(z.read(f) != data for f, data in payload.items()):
                raise ValueError('Failed to verify staged reader')
        digest = sha256(archive.read_bytes()).hexdigest()
        archive.rename(dest/NAME)
        (dest/'SHA256SUMS.txt').write_text(digest + '  ' + NAME + '\n')
        print('PASS one private Reader 10 build and identical storefront HTML', digest)


if __name__ == '__main__':
    cli = argparse.ArgumentParser(description=__doc__)
    cli.add_argument('peer', type=Path)
    cli.add_argument('public_test_history', type=Path)
    cli.add_argument('destination', type=Path)
    args = cli.parse_args()
    stage(args.peer.resolve(), args.public_test_history.resolve(), args.destination.resolve())
