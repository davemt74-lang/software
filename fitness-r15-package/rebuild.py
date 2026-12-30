"""Build the flat Fitness site ZIP from the verified public R14 ZIP and source changes."""
import sys, zlib, json, hashlib
from pathlib import Path
from zipfile import ZipFile, ZipInfo, ZIP_DEFLATED
target=sys.argv[1]
assert hashlib.sha256(Path('r14.zip').read_bytes()).hexdigest()=='aca1c4cb8c750e639416b2ca10aebfcffac8c9e6f694bf1b2efc9819fe19d409'
changes=json.loads(zlib.decompress(Path(sys.argv[2]).read_bytes()))
with ZipFile('r14.zip') as old, ZipFile(target,'w',ZIP_DEFLATED,compresslevel=7) as new:
    items=old.namelist()+['fitness-body.php','body15.css','body15.js','progress15.js','capture15.js','capture15.css']
    assert set(changes)<=set(items)
    for n in items:
        data=old.read(n) if n in old.namelist() else b''
        if n in changes:
            lines=data.decode('utf8').splitlines(keepends=True)
            for i,j,insert in reversed(changes[n]):
                lines[i:j]=[insert]
            data=''.join(lines).encode('utf8')
        info=ZipInfo(n,(2026,12,30,12,0,0))
        info.external_attr=0o100644<<16
        new.writestr(info,data,compress_type=ZIP_DEFLATED,compresslevel=7)
with ZipFile(target) as check:
    assert not check.testzip()
    assert len(check.namelist())==27 and all('/' not in n for n in check.namelist())
    assert {'index.html','.htaccess','studio.html','fitness-body.php','body15.js','progress15.js','capture15.js'}<=set(check.namelist())
print('All 27 files verified on Python',sys.version,'with zlib',zlib.ZLIB_RUNTIME_VERSION)
