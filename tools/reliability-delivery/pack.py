from pathlib import Path
from zipfile import ZipInfo,ZipFile,ZIP_DEFLATED
import os,subprocess,json,hashlib
source=os.environ['SOURCE']
sha=lambda data:hashlib.sha256(data).hexdigest()
manifest=json.loads(Path('tested.json').read_bytes())
assert source==manifest['source']
assert sha(Path('tested.json').read_bytes())==os.environ['INDEX']
paths=manifest['files']
assert len(paths)==4444
package=os.environ['PACKAGE']
with ZipFile(package,'w') as z,subprocess.Popen(['git','cat-file','--batch'],stdin=subprocess.PIPE,stdout=subprocess.PIPE) as git:
    for name,expected in paths.items():
        assert not name.startswith('/') and '..' not in name.split('/') and not any(c in name for c in '\n\r\\')
        if name=='VP3_RELEASE.json':
            body=Path(name).read_bytes()
            assert json.loads(body)['commit']==source
        else:
            git.stdin.write(f'{source}:{name}\n'.encode());git.stdin.flush()
            _,kind,length=git.stdout.readline().split()
            assert kind==b'blob'
            body=git.stdout.read(int(length))
            assert git.stdout.read(1)==b'\n'
        assert sha(body)==expected,name
        entry=ZipInfo(name,(2026,12,30,0,0,0))
        entry.external_attr=0o100644<<16
        z.writestr(entry,body,compress_type=ZIP_DEFLATED,compresslevel=6)
    git.stdin.close()
with ZipFile(package) as z:
    assert z.namelist()==list(paths)
    for name,expected in paths.items():assert sha(z.read(name))==expected,name
print('All 4444 paths and content hashes match the tested development package.')
