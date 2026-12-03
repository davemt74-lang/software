#!/usr/bin/env python3
"""Bind an existing production package to its exact committed source. Never build or execute application code."""
from __future__ import annotations
import argparse
import hashlib
import json
import os
from pathlib import Path
import re
import stat
import subprocess

CONTRACT = 'vp3.release.package.v1'
MANIFEST = 'VP3_RELEASE_MANIFEST.json'
GENERATED = {MANIFEST, 'VP3_RELEASE.json'}
EXCLUDED_DIRECTORIES = {'.git', '.github', 'private', 'uploads', 'tests', 'tools', 'artifacts', '_deploy'}


def eligible(name: str) -> bool:
    parts = name.split('/')
    if any(part in EXCLUDED_DIRECTORIES for part in parts[:-1]):
        return False
    return not any(part in {'.git', '.gitignore', 'config.php', '.env'} or part.startswith('.env.') or part.endswith(('.md', '.zip')) for part in parts)


def git(root: Path, *arguments: str) -> bytes:
    return subprocess.check_output(['git', '-C', str(root), *arguments], stderr=subprocess.PIPE)


def main() -> None:
    parser = argparse.ArgumentParser()
    parser.add_argument('--source', type=Path, required=True)
    parser.add_argument('--directory', type=Path, required=True)
    parser.add_argument('--repository', required=True)
    parser.add_argument('--commit', required=True)
    parser.add_argument('--run-id', type=int, required=True)
    parser.add_argument('--run-attempt', type=int, required=True)
    args = parser.parse_args()
    if not 0 < args.run_id <= 9007199254740991 or not 0 < args.run_attempt <= 9999:
        raise ValueError('Bind the manifest to an exact producer run and attempt.')
    source = args.source.resolve(strict=True)
    package = args.directory.resolve(strict=True)
    if source == package or not package.is_dir() or not re.fullmatch(r'[A-Za-z0-9-]+/[A-Za-z0-9_.-]+', args.repository) or not re.fullmatch('[a-f0-9]{40}', args.commit):
        raise ValueError('Choose an exact repository, committed source and separate package directory.')
    if git(source, 'rev-parse', 'HEAD').decode().strip() != args.commit:
        raise ValueError('The source checkout does not match the package commit.')
    policy_path = source / 'VP3_RELEASE_POLICY.json'
    policy_bytes = policy_path.read_bytes()
    policy = json.loads(policy_bytes)
    if policy.get('contract') != 'vp3.release.policy.v1' or policy.get('product') != 'cloud' or policy.get('artifact_kind') != 'full_source_zip' or policy.get('packaging_rules') != 'vp3-cloud-rsync-v1':
        raise ValueError('The Cloud source packager requires its reviewed Cloud packaging policy.')
    tree = git(source, 'rev-parse', 'HEAD^{tree}').decode().strip()
    tracked = {}
    for row in git(source, 'ls-tree', '-rz', '--full-tree', args.commit).split(b'\0'):
        if not row:
            continue
        meta, path = row.split(b'\t', 1)
        mode, kind, digest = meta.decode().split(' ')
        name = path.decode('utf-8', errors='strict')
        if name in GENERATED or not eligible(name):
            continue
        if kind != 'blob' or mode not in {'100644', '100755'}:
            raise ValueError('Symlinks, submodules and non-files are not complete deploy source: ' + name)
        tracked[name] = digest
    expected = set(tracked) | {'VP3_RELEASE.json'}
    found = set()
    files = []
    total = 0
    for parent, directories, names in os.walk(package, followlinks=False):
        for directory in directories:
            if (Path(parent) / directory).is_symlink():
                raise ValueError('Package directories may not be symlinks.')
        for name in names:
            path = Path(parent) / name
            relative = path.relative_to(package).as_posix()
            if relative == MANIFEST:
                continue
            if relative not in expected or path.is_symlink() or not stat.S_ISREG(path.stat().st_mode):
                raise ValueError('Unexpected or non-regular deploy file: ' + relative)
            size = path.stat().st_size
            if size > 64 * 1024 * 1024:
                raise ValueError('A deploy file exceeds the bounded verification limit.')
            sha256 = hashlib.sha256()
            blob = hashlib.sha1(('blob ' + str(size) + '\0').encode())
            prefix = b''
            read = 0
            with path.open('rb') as stream:
                for chunk in iter(lambda: stream.read(65536), b''):
                    if len(prefix) < 160:
                        prefix += chunk[:160-len(prefix)]
                    read += len(chunk)
                    sha256.update(chunk)
                    blob.update(chunk)
            if read != size or prefix.startswith(b'version https://git-lfs.github.com/spec/v1'):
                raise ValueError('A deploy file changed or contains an unresolved LFS pointer: ' + relative)
            if relative in tracked and blob.hexdigest() != tracked[relative]:
                raise ValueError('The package differs from its committed source: ' + relative)
            files.append({'path': relative, 'bytes': size, 'sha256': sha256.hexdigest(), 'git_blob_sha1': tracked.get(relative)})
            found.add(relative)
            total += size
    if found != expected or len(files) > 20000 or total > 256 * 1024 * 1024:
        raise ValueError('The production package does not contain every eligible committed source file within its limits.')
    if not set(policy.get('required_files', [])).issubset(found):
        raise ValueError('A required production entry point is missing.')
    marker = json.loads((package / 'VP3_RELEASE.json').read_bytes())
    if marker.get('commit') != args.commit:
        raise ValueError('The installed release marker does not match the package source.')
    files.sort(key=lambda row: row['path'])
    manifest = {'contract': CONTRACT, 'product': 'cloud', 'artifact_kind': 'full_source_zip', 'repository': args.repository,
                'commit': args.commit, 'tree_sha': tree, 'producer_run_id': args.run_id, 'producer_run_attempt': args.run_attempt, 'policy_blob_sha1': tracked['VP3_RELEASE_POLICY.json'],
                'requires_database_upgrade': policy['requires_database_upgrade'], 'database_rollback_verified': policy['database_rollback_verified'],
                'files': files, 'file_count': len(files), 'total_bytes': total}
    payload = json.dumps(manifest, ensure_ascii=False, sort_keys=True, separators=(',', ':')).encode('utf-8') + b'\n'
    if len(payload) > 4 * 1024 * 1024 or total + len(payload) > 256 * 1024 * 1024:
        raise ValueError('The package manifest exceeds its verification budget.')
    (package / MANIFEST).write_bytes(payload)
    print('VP3_RELEASE_MANIFEST_V1=PASS ' + str(len(files)) + ' source/generated files; ' + hashlib.sha256(payload).hexdigest())


if __name__ == '__main__':
    main()
