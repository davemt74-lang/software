"""Build the flat Fitness site ZIP from the verified public R18 ZIP and source changes."""
import sys, zlib, json, hashlib
from pathlib import Path
from zipfile import ZipFile, ZipInfo, ZIP_DEFLATED
target=sys.argv[1]
assert hashlib.sha256(Path('VP3-Fitness-R18-Full-Install-1f59263.zip').read_bytes()).hexdigest()=='eb9d63e0240a60a4b72f5bf2534976f1df70ff5802481097f89ff9e717347821'
stamp,changes=json.loads(zlib.decompress(Path(sys.argv[2]).read_bytes()))
with ZipFile('VP3-Fitness-R18-Full-Install-1f59263.zip') as old, ZipFile(target,'w',ZIP_DEFLATED,compresslevel=7) as new:
    stamp=tuple(stamp)
    assert stamp>old.getinfo("index.html").date_time
    items=old.namelist()
    assert set(changes)<=set(items)
    for n in items:
        data=old.read(n) if n in old.namelist() else b''
        if n in changes:
            lines=data.decode('utf8').splitlines(keepends=True)
            for i,j,insert in reversed(changes[n]):
                lines[i:j]=[insert]
            data=''.join(lines).encode('utf8')
        info=ZipInfo(n,stamp)
        info.external_attr=0o100644<<16
        new.writestr(info,data,compress_type=ZIP_DEFLATED,compresslevel=7)
with ZipFile(target) as check:
    assert not check.testzip()
    assert len(check.namelist())==38 and all('/' not in n for n in check.namelist())
    assert {'index.html','.htaccess','studio.html','phone.html','install.php','fitness-installer.php','fitness-schema.php','fitness-storage.php'}<=set(check.namelist())
print('All 38 files verified on Python',sys.version,'with zlib',zlib.ZLIB_RUNTIME_VERSION)
