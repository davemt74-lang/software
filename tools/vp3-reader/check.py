"""Verify a development reader offline. Independent archive digest still required."""
from hashlib import sha256
from pathlib import Path
import struct
import subprocess
import sys
from tempfile import TemporaryDirectory


def verify(folder):
    exe = folder / 'VP3-Reader-Setup-x64.exe'
    page = folder / 'Reader.html'
    sig = folder / 'Reader.sig'
    html = page.read_bytes()
    binary = exe.read_bytes()
    pe = struct.unpack_from('<I', binary, 60)[0]
    if not html or binary.count(html) != 1 or binary.count(sig.read_bytes()) != 1:
        raise ValueError('Missing or ambiguous resource')
    if binary[pe:pe+6] != b'PE\x00\x00\x64\x86' or struct.unpack_from('<H', binary, pe+92)[0] != 2:
        raise ValueError('Expected an x64 Windows GUI executable')
    position = binary.index(html)
    identity = ['osslsigncode', 'verify', '-CAfile', folder / 'Development.crt', '-in']
    contents = ['openssl', 'pkeyutl', '-verify', '-rawin', '-pubin', '-inkey',
                folder / 'Reader.pub', '-sigfile', sig, '-in']
    with TemporaryDirectory() as tmp:
        for command, file, data, offset in [(identity, exe, binary, position), (contents, page, html, 0)]:
            subprocess.run([*command, file], check=True, stdout=subprocess.DEVNULL)
            changed = Path(tmp) / file.name
            changed.write_bytes(data[:offset] + bytes([data[offset] ^ 1]) + data[offset+1:])
            result = subprocess.run([*command, changed], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
            if result.returncode == 0:
                raise ValueError('Damaged copy accepted')
            print('PASS signed original and tamper refusal', file.name, sha256(data).hexdigest())


if __name__ == '__main__':
    verify(Path(sys.argv[1]).resolve())
