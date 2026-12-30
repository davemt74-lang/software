"""Build the flat Fitness site ZIP from the verified public R16 ZIP and source changes."""
import sys, zlib, json, hashlib
from pathlib import Path
from zipfile import ZipFile, ZipInfo, ZIP_DEFLATED
target=sys.argv[1]
assert hashlib.sha256(Path('r16.zip').read_bytes()).hexdigest()=='ad65472f4004f0d6b36cc116156a1cd956b5e622e044569462e97f9987182adb'
changes=json.loads(zlib.decompress(Path(sys.argv[2]).read_bytes()))
with ZipFile('r16.zip') as old, ZipFile(target,'w',ZIP_DEFLATED,compresslevel=7) as new:
    items=old.namelist()+['fitness-phone.php','phone.html','peer17.js','phone17.js','phone-motion.js']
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
    assert len(check.namelist())==32 and all('/' not in n for n in check.namelist())
    assert {'index.html','.htaccess','studio.html','fitness-body.php','body15.js','progress15.js','capture15.js'}<=set(check.namelist())
print('All 32 files verified on Python',sys.version,'with zlib',zlib.ZLIB_RUNTIME_VERSION)

# Validate all 32 root entries including phone and studio on the lightweight runner.
