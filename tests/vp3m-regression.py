"""Test both live working trees against disposable inputs, with optional R7 checkouts."""
import argparse
from pathlib import Path
import subprocess
import sys
from tempfile import TemporaryDirectory

cloud = Path(__file__).resolve().parents[1]
parser = argparse.ArgumentParser(description=__doc__)
parser.add_argument('store', type=Path)
parser.add_argument('--r7', nargs=2, type=Path, metavar=('CLOUD', 'NATIVE'))
parser.add_argument('--limits', action='store_true')
parser.add_argument('--phase1', action='store_true')
args = parser.parse_args()
if args.limits and not args.r7:
    parser.error('Pass both R7 checkouts with --limits.')
if not __debug__:
    parser.error('Use Python with assertions enabled.')
store = args.store.resolve()


def run(repo, *command):
    print(repo.name, *command, flush=True)
    subprocess.run(command, cwd=repo, check=True, timeout=600)


for repo in [cloud, store]:
    run(repo, 'git', 'rev-parse', 'HEAD')
for name in (cloud / 'assets/vp3m').rglob('*'):
    if name.is_file() and name.read_bytes() != (store / name.relative_to(cloud)).read_bytes():
        sys.exit('Reader difference at '+name.name)
if args.phase1:
    run(cloud, sys.executable, '-B', 'tests/vp3-ownership-regression.py', store)
if args.limits:
    run(cloud, 'node', '--max-old-space-size=128', 'tests/vp3m-pair.mjs', store, '--writer-limits')
with TemporaryDirectory(prefix='vp3m-pair-') as tmp:
    examples, archive = Path(tmp)/'examples', Path(tmp)/'archive.html'
    run(cloud, 'node', 'tests/vp3m-pair.mjs', store, examples)
    for repo in [cloud, store]:
        for label in ['schema','stream-hash','prepare']:
            run(repo, 'node', f'tests/vp3m-{label}.mjs')
        run(repo, 'node', 'tests/vp3m-media.mjs', '--timing')
        run(repo, sys.executable, '-B', 'tests/vp3m-pilot-ui.py')
        for brand in ['vp3','stoneward']:
            run(repo, sys.executable, '-B', 'tests/vp3m-reader-ui.py', '--input', examples/(brand+'-2'))
    run(cloud, 'node', 'tests/vp3m-pair.mjs', store, '--demo', archive)
    run(cloud, sys.executable, '-B', 'tests/vp3m-archive-ui.py', archive)
    if args.r7:
        samples = [a for folder in sorted(examples.iterdir()) for a in ['--input',folder]]
        run(cloud, sys.executable, '-B', 'tests/vp3m-r7.py', *(r.resolve() for r in args.r7),
            store, *samples, *(['--limits'] if args.limits else []))
print('PASS Phase 2 pair', 'R7' if args.r7 else 'local only', 'large files' if args.limits else 'small files')
