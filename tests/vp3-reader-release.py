"""Verify one staged private archive against both download gates. PHP CLI only."""
import hashlib
import json
from pathlib import Path
import os
import shutil
import subprocess
import sys
from tempfile import TemporaryDirectory
from zipfile import ZipFile

ROOT = Path(__file__).resolve().parents[1]
peer, staged, expected = Path(sys.argv[1]).resolve(), Path(sys.argv[2]).resolve(), sys.argv[3]
assert staged.name == 'VP3-Reader-Windows-x64.zip'
assert hashlib.sha256(staged.read_bytes()).hexdigest() == expected
with ZipFile(staged) as z:
    manifest = json.loads(z.read('Release.json'))
    assert manifest['audience'] == 'private-test' and manifest['reader'] == 10
    assert manifest['profiles'] == ['VP3M 1.0','VP3M 1.1']
    assert set(z.namelist()) == {'VP3-Reader-Setup-x64.exe','Reader.sig','Reader.pub','Reader.html','Development.crt','Release.json'}
    assert all(hashlib.sha256(z.read(n)).hexdigest() == manifest['sha256'][n] for n in set(z.namelist())-{'Release.json'})
    assert z.read('VP3-Reader-Setup-x64.exe').count(z.read('Reader.html')) == 1
    print('PASS identical signed reader and embedded bytes, installer-only distribution policy')

def serve(repo, name, digest, requested=True):
    command = """register_shutdown_function(static function() {fwrite(STDERR, (string)(http_response_code() ?: 200));});
        if ($argv[1]==='fetch') $_GET['windows']='1';
        require 'vp3-player.php';"""
    result = subprocess.run(['php','-r',command,'fetch' if requested else 'page'],cwd=repo,
        capture_output=True, check=True,env=dict(os.environ, VP3_PUBLIC_READER_ZIP=str(name),
                                                VP3_PUBLIC_READER_SHA256=digest))
    return int(result.stderr), result.stdout

with TemporaryDirectory() as temp:
    folder=Path(temp)
    for repo in (ROOT,peer):
        assert 'VP3 Reader 10 • Development' in (repo/'tools/vp3-reader/main_windows.go').read_text()
        assert 'VP3 Reader 10 - %x' in (repo/'tools/vp3-reader/install.go').read_text()
        assert serve(repo,staged,expected)==(404,b'')
        assert b'?windows=1' not in serve(repo,staged,expected,False)[1]
        # Inert fixture for the HTTP allowlist. No public executable is built.
        public=folder/staged.name
        with ZipFile(public,'w') as z:
            z.writestr('Release.json',json.dumps({'reader':10,'profiles':manifest['profiles'],'audience':'public'}))
            z.writestr('VP3-Reader-Setup-x64.exe', b'MZ'+bytes(4094))
        digest=hashlib.sha256(public.read_bytes()).hexdigest()
        assert serve(repo,public,digest)==(200,public.read_bytes())
        assert b'?windows=1' in serve(repo,public,digest,False)[1]
        assert serve(repo,public,'0'*64)==(404,b'')
        wrong=folder/'VP3-Reader-8.zip'
        shutil.copyfile(public,wrong)
        assert serve(repo,wrong,digest)==(404,b'')
        with ZipFile(public,'a') as z:
            z.writestr('Examples/backup.vp3b',b'placeholder')
        assert serve(repo,public,hashlib.sha256(public.read_bytes()).hexdigest())==(404,b'')
        print('PASS', repo.name, 'Reader 10 labels, pin, basename, private kit refusal, extra file refusal')
