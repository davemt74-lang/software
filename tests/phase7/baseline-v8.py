"""Run each of the 75 original register entries once on the checked-out revision."""
import argparse
import concurrent.futures
import hashlib
import json
import os
from pathlib import Path
import re
import subprocess
import tempfile
import time

ROOT = Path(__file__).resolve().parents[2]
MYSQL = {
    'agent-specialist-work-cycle-mysql-v1', 'agent-group-e-refund-mysql-v5',
    'agent-operator-owner-email-v1', 'agent-specialist-gmail-v1',
    'agent-connection-gmail-inbox-v1', 'agent-specialist-invitations-v1',
    # Its shared setup defaults to SQLite, but invitation routing also exercises MODIFY.
    'specialist-invitations-pipeline-v1',
    'phone-agent-workspace-sources-v1', 'agent-reminders-mysql', 'agent-initiative-delivery-mysql',
}
ROTATION = 'tests/agent-team-rotation-v7.php'


def exercise(case, out, revision, port):
    env = {k: os.environ[k] for k in ('PATH', 'LD_LIBRARY_PATH') if k in os.environ}
    driver = 'sqlite'
    if Path(case).stem in MYSQL:
        driver = 'mariadb'
        dsn = f'mysql:host=127.0.0.1;port={port};charset=utf8mb4'
        env.update(VP3_TEST_MYSQL_DSN=dsn, VP3_TEST_MYSQL_USER='root', VP3_TEST_MYSQL_PASS='disposable',
                   VP3_SECTION7_MYSQL_DSN=dsn, VP3_SECTION7_MYSQL_PASSWORD='disposable')
    start = time.monotonic()
    with tempfile.TemporaryDirectory(dir=out) as private:
        env.update(HOME=private, TMPDIR=private, TZ='UTC', LANG='C.UTF-8')
        try:
            p = subprocess.run(['php', '-d', 'allow_url_fopen=0', case], cwd=ROOT, env=env,
                               stdout=subprocess.PIPE, stderr=subprocess.STDOUT, timeout=540)
            rc, data = p.returncode, p.stdout
        except subprocess.TimeoutExpired as error:
            rc, data = 124, error.stdout or b''
    log = data.decode('utf-8', 'replace')
    ok = rc == 0 and bool(log.strip()) and not re.search(
        r'^\s*(?:(?:[A-Z0-9_]+=)?(?:SKIP(?:PED)?|FAIL(?:ED)?)\b|(?:PHP )?(?:Fatal error|Parse error|Warning|Notice):)', log, re.M | re.I)
    row = dict(test=case, revision=revision, driver=driver, elapsed_ms=round((time.monotonic()-start)*1000),
               rc=rc, ok=ok, sha256=hashlib.sha256(data).hexdigest())
    with (out/(Path(case).stem+'.json')).open('x') as stream:
        json.dump(row, stream, sort_keys=True)
    print('BASELINE7', json.dumps(row), flush=True)
    if not ok:
        print(log[-1600:], flush=True)
    return ok


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('output', type=Path)
    parser.add_argument('--disposable-mariadb-port', type=int, required=True)
    args = parser.parse_args()
    cases = Path(__file__).with_name('baseline-v8.txt').read_text().splitlines()
    if not (1 <= args.disposable_mariadb_port <= 65535 and len(set(cases)) == len(cases) == 75
            and MYSQL.issubset({Path(c).stem for c in cases}) and ROTATION in cases
            and all(re.fullmatch(r'tests/[a-z0-9-]+\.php', c) and (ROOT/c).is_file() for c in cases)):
        raise ValueError('Invalid baseline or disposable database port')
    revision = subprocess.check_output(['git','rev-parse','HEAD'], cwd=ROOT, text=True).strip()
    out = args.output.resolve()
    if out.is_relative_to(ROOT):
        raise ValueError('Keep test evidence outside the checkout')
    out.mkdir(parents=True, mode=0o700, exist_ok=False)
    # The paginated rotation waits on real timers. All remaining test files
    # run one at a time, including the historical concurrent writer failure.
    with concurrent.futures.ThreadPoolExecutor(max_workers=1) as pool:
        rotation = pool.submit(exercise, ROTATION, out, revision, args.disposable_mariadb_port)
        results = [exercise(c,out,revision,args.disposable_mariadb_port) for c in cases if c != ROTATION]
        results.append(rotation.result())
    subprocess.run(['git','diff','--exit-code',revision,'--'],cwd=ROOT,check=True)
    print(f'BASELINE_V8 passed={sum(results)} total={len(results)} revision={revision}')
    return 0 if all(results) else 1


if __name__ == '__main__':
    raise SystemExit(main())
