"""Produce a Windows x64 *development* reader from retained PUBLIC test history.
Use a fresh output directory. No releases, trust store writes or network calls.
"""
from pathlib import Path
import argparse
import hashlib
import os
import shutil
import subprocess
from tempfile import TemporaryDirectory

TOOLS = Path(__file__).resolve().parent
REPO = TOOLS.parents[1]


def run(*args, **opts):
    return subprocess.run(list(map(str, args)), check=True, **opts)


def build(public, dest):
    # Parse the same signed history as both readers before embedding anything.
    check = """
    import {readFileSync as read} from 'node:fs'
    import {recoveryTrust} from './assets/vp3m/recovery-trust.mjs'
    const get=k=>read(process.argv[1]+'/'+k)
    console.log('Trust', await recoveryTrust({root:get('root'),
      snapshot:get('snapshot.vp3t'),current:get('current.vp3t')}))
    """
    run('node', '--input-type=module', '-e', check, public, cwd=REPO)
    dest.mkdir(mode=0o700, parents=True, exist_ok=False)
    history = dest / 'Public'
    history.mkdir()
    for file in ['root', 'snapshot.vp3t', 'current.vp3t', 'incident']:
        src = public / file
        if file == 'incident' and not src.exists():
            continue
        if src.is_symlink() or not src.is_file() or not 0 < src.stat().st_size <= 1048576:
            raise ValueError('Invalid public record')
        shutil.copyfile(src, history / file)
    env = dict(os.environ, VP3_READER_HISTORY=str(history), GOPROXY='off',
               GOTOOLCHAIN='local', CGO_ENABLED='0')
    page = dest / 'Reader.html'
    with page.open('xb') as out:
        run('php', '-r', '$_GET["offline"]=1;require "vp3-player.php";',
            cwd=REPO, env=env, stdout=out)
    html = page.read_bytes()
    if not html.startswith(b'<!doctype html>') or b"connect-src 'none'" not in html or b'installDecoder(' not in html:
        raise ValueError('Incomplete reader')
    with TemporaryDirectory() as tmp:
        work = Path(tmp)
        for file in [TOOLS / 'go.mod', *TOOLS.glob('*.go')]:
            shutil.copy(file, work)
        payload = work / 'payload'
        payload.mkdir()
        shutil.copy(page, payload)
        # Throwaway developer identities. The published checksums must come
        # through an independent channel. Do not import the certificate.
        key = work / 'resource.pem'
        run('openssl', 'genpkey', '-algorithm', 'ED25519', '-out', key)
        run('openssl', 'pkey', '-in', key, '-pubout', '-out', dest / 'Reader.pub')
        raw = run('openssl', 'pkey', '-in', key, '-pubout', '-outform', 'DER',
                  stdout=subprocess.PIPE).stdout
        if len(raw) != 44 or raw[:12].hex() != '302a300506032b6570032100':
            raise ValueError('Unexpected public key')
        sig = dest / 'Reader.sig'
        run('openssl', 'pkeyutl', '-sign', '-rawin', '-inkey', key, '-in', page, '-out', sig)
        run('openssl', 'pkeyutl', '-verify', '-rawin', '-pubin', '-inkey', dest / 'Reader.pub',
            '-in', page, '-sigfile', sig)
        shutil.copy(sig, payload)
        run('go', 'test', '-count=1', '-v', '.', cwd=work, env=env)
        binary = work / 'reader.exe'
        run('go', 'build', '-buildvcs=false', '-trimpath',
            '-ldflags=-s -w -H=windowsgui -X main.pin=' + raw[12:].hex(),
            '-o', binary, '.', cwd=work, env=dict(env, GOOS='windows', GOARCH='amd64'))
        cert = dest / 'Development.crt'
        private = work / 'development.pem'
        run('openssl', 'req', '-x509', '-nodes', '-newkey', 'rsa:3072', '-sha256',
            '-days', '365', '-subj', '/CN=VP3 Phase 10 Development ONLY',
            '-addext', 'basicConstraints=critical,CA:FALSE', '-addext', 'keyUsage=critical,digitalSignature',
            '-addext', 'extendedKeyUsage=codeSigning', '-keyout', private, '-out', cert,
            stderr=subprocess.DEVNULL)
        signed = dest / 'VP3-Reader-Setup-x64.exe'
        run('osslsigncode', 'sign', '-h', 'sha256', '-certs', cert, '-key', private,
            '-n', 'VP3 Reader 10 development', '-in', binary, '-out', signed)
        run('osslsigncode', 'verify', '-CAfile', cert, '-in', signed)
        if signed.read_bytes().count(html) != 1:
            raise ValueError('Reader and installer differ')
    print('Development reader', hashlib.sha256(html).hexdigest())


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('public_history', type=Path)
    parser.add_argument('destination', type=Path)
    args = parser.parse_args()
    build(args.public_history.resolve(), args.destination.resolve())
