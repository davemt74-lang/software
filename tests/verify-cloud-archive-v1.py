#!/usr/bin/env python3
"""Exercise the producer's read-back check with a real temporary Git repository."""
import hashlib
import json
from pathlib import Path
import runpy
import subprocess
import sys
import tempfile
import unittest
import warnings
import zipfile

ROOT = Path(__file__).resolve().parents[1]
FIXTURE = runpy.run_path(str(ROOT / 'tests/github-release-manifest-v1.py'))
VERIFY = ROOT / 'tools/verify-cloud-archive-v1.py'


class ArchiveTest(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory(prefix='vp3-archive-test-')
        self.addCleanup(tmp.cleanup)
        data = FIXTURE['fixture'](tmp.name)
        self.staged = data['directory']
        self.archive = Path(tmp.name) / 'production.zip'
        self.args = [sys.executable, VERIFY, '--staged', self.staged, '--archive', self.archive,
                     '--source', data['source'], '--commit', data['commit'], '--repository', data['repository'],
                     '--run-id', '501', '--run-attempt', '2']
        (self.staged / 'VP3_RELEASE.json').write_text(json.dumps({
            'commit': data['commit'], 'repository': data['repository'], 'workflow_run_id': '501',
            'build': 'vp3-cloud-main-' + data['commit'][:12]}))
        FIXTURE['build'](data)
        self.files = {p.relative_to(self.staged).as_posix(): p.read_bytes()
                      for p in self.staged.rglob('*') if p.is_file()}

    def check_zip(self, valid=False, *, extra=None, digest=None, attempt=None):
        with zipfile.ZipFile(self.archive, 'w', zipfile.ZIP_DEFLATED) as out:
            for name, content in self.files.items():
                out.writestr(name, content)
            if extra:
                with warnings.catch_warnings():
                    warnings.simplefilter('ignore', UserWarning)
                    out.writestr(extra, b'x')
        sha = digest or 'sha256:' + hashlib.sha256(self.archive.read_bytes()).hexdigest()
        args = self.args + ['--sha256', sha]
        if attempt:
            args[args.index('--run-attempt') + 1] = attempt
        result = subprocess.run(args, capture_output=True, text=True)
        self.assertEqual(result.returncode == 0, valid, result.stderr or result.stdout)
        if valid:
            self.assertIn(sha.split(':')[-1], result.stdout)

    def test_complete(self):
        self.check_zip(True)

    def test_digest_and_producer_binding(self):
        self.check_zip(digest='0' * 64)
        self.check_zip(attempt='3')

    def test_same_size_edit(self):
        original = self.files['index.php']
        self.files['index.php'] = original.replace(b'index', b'other')
        self.check_zip()

    def test_missing_hidden_control(self):
        del self.files['.htaccess']
        self.check_zip()

    def test_unsafe_and_extra_entries(self):
        for name in ('index.php', 'INDEX.php', 'config.php', 'private/data', '../escape', '/rooted', 'x\\y'):
            with self.subTest(name=name):
                self.check_zip(extra=name)
        link = zipfile.ZipInfo('index.php')
        link.external_attr = 0o120777 << 16
        del self.files['index.php']
        self.check_zip(extra=link)

    def test_changed_metadata(self):
        for name in ('VP3_RELEASE.json', 'VP3_RELEASE_MANIFEST.json'):
            with self.subTest(name=name):
                original = self.files[name]
                self.files[name] = original.replace(b'501', b'502', 1)
                self.check_zip()
                self.files[name] = original


if __name__ == '__main__':
    unittest.main()
