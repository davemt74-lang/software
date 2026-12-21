#!/usr/bin/env python3
"""Phase 7. Use run NEW_DIRECTORY on a clean isolated checkout or verify DIRECTORY.
There is no speed control, continuation mode or way to count a rehearsal as a day.
"""
import argparse
import fcntl
import hashlib
import json
import os
import selectors
import shutil
import statistics
import subprocess
import sys
import tempfile
import time
from collections import Counter, defaultdict
from datetime import datetime, timezone
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
DAY = 86400
PERIOD = 30
BOUNDS = (0, 2, 6, 10, 14, 18, 22, 24)
LIMITS = dict(normal_s=300, attempt_gap_s=360, recovery_s=120, worker_s=24, first_ob1_s=120,
              explore_s=360, oldest_due_s=60, heartbeat_gap_s=60, max_clock_drift_s=5,
              owner_calls=6000, external_calls=0, provider_cost=0, urgent_fixture_s=30,
              batch=6, lease_s=90, retry_s=[30, 60, 120, 240, 300], load_ms=2000)
# Standalone native cases never receive primary-owner inspection credit.
EVENTS = {
    0: ['agent-specialist-isolation-v2', 'agent-role-continuity-v3', 'agent-handoff-v7',
        'agent-source-recovery-v7', 'agent-trial-inputs-v7', 'agent-integrated-coverage-v7', 'agent-github-specialist-v1'],
    2: ['agent-ob1-commitments-v4', 'agent-ob1-callback-v4', 'agent-ob1-tasks-v4',
        'agent-ob1-list-pipeline-v4', 'agent-initiative-followups-v1'],
    6: ['agent-group-b-evidence-v5', 'agent-initiative-brainstorm-specialist-v1',
        'agent-ob1-executive-v1', 'agent-research-rotation-v5', 'agent-existing-app-v5'],
    10: ['autonomous-fault-v7 timestamp', 'agent-specialist-isolation-v2'],
    11: ['autonomous-fault-v7 late', 'agent-initiative-followthrough-v1'],
    12: ['autonomous-fault-v7 model', 'agent-initiative-worker-v1'],
    13: ['agent-ob1-commitments-v4 --crash-boundaries', 'agent-initiative-runtime-v1'],
    14: ['autonomous-fault-v7 grant', 'agent-group-b-evidence-v5', 'agent-group-g-connected-v5',
         'agent-group-e-business-v5', 'agent-group-f-delivery-v5', 'agent-group-f-github-v5'],
    16: ['phone-notification-audit-v1', 'phone-push-worker-v1', 'agent-initiative-voice-v1'],
    18: ['cognitive-budget-governance-v2560', 'agent-inference-budget-v1',
         'cloud-session-recovery-v1.mjs --phase7', 'chat-ddd-live-browser-v1.mjs',
         'chat-history-slow-browser-v1.mjs', 'chat-startup-recovery-browser-v1.mjs'],
    22: ['agent-initiative-learning-v1', 'agent-ob1-commitments-v4',
         'agent-initiative-brainstorm-specialist-v1', 'agent-group-f-missions-v5'],
    23: ['autonomous-policies-v7', 'agent-role-continuity-v3'],
}


def require(ok, why):
    if not ok:
        raise RuntimeError(why)


def dump(data):
    return json.dumps(data, separators=(',', ':'), sort_keys=True, allow_nan=False)


def stamp():
    return datetime.now(timezone.utc).isoformat(timespec='milliseconds')


def save(path, data):
    tmp = path.with_suffix('.tmp')
    with tmp.open('w') as stream:
        stream.write(dump(data) + '\n')
        stream.flush()
        os.fsync(stream.fileno())
    tmp.replace(path)


def digest(data):
    return hashlib.sha256(data).hexdigest()


def revision_copy(root):
    def git(*args):
        return subprocess.check_output(['git', *args], cwd=ROOT)
    branch = git('branch', '--show-current').decode().strip()
    require(branch in ('phase2/specialist-isolation','phase7/ob1-specialist-handoffs','phase7/cloud-integration'), 'Use the isolated branch')
    require(not git('status', '--porcelain'), 'Commit the exact work under test first')
    revision = git('rev-parse', 'HEAD').decode().strip()
    manifest, absent = {}, 0
    for entry in git('ls-files', '-sz').split(b'\0'):
        if not entry:
            continue
        meta, name = entry.decode().split('\t', 1)
        mode, oid, stage = meta.split()
        src = ROOT / name
        if not src.is_file():
            require(name.startswith(('tests/', 'docs/', '.github/', 'tools/', 'integrations/')),
                    'Missing runtime file ' + name)
            absent += 1
            continue
        require(mode in ('100644', '100755') and stage == '0' and not src.is_symlink(), name)
        blob = src.read_bytes()
        actual = hashlib.sha1(b'blob ' + str(len(blob)).encode() + b'\0' + blob).hexdigest()
        require(oid == actual, 'Source moved during freeze ' + name)
        dest = root / name
        dest.parent.mkdir(parents=True, exist_ok=True)
        dest.write_bytes(blob)
        dest.chmod(0o555 if mode == '100755' else 0o444)
        manifest[name] = digest(blob)
    require(git('rev-parse', 'HEAD').decode().strip() == revision, 'Revision changed during freeze')
    return dict(branch=branch, revision=revision, tree=git('rev-parse', revision+'^{tree}').decode().strip(),
                files=manifest, absent=absent)


def verify_copy(root, files):
    for name, checksum in files.items():
        path = root / name
        require(path.is_file() and not path.is_symlink() and digest(path.read_bytes()) == checksum,
                'Changed trial file ' + name)
    extra = [str(p.relative_to(root)) for p in root.rglob('*')
             if (p.is_file() or p.is_symlink()) and str(p.relative_to(root)) not in files]
    require(not extra, 'Unexpected trial files ' + repr(extra[:3]))


def clean_env(private=None):
    names = ['PATH', 'LD_LIBRARY_PATH', 'PLAYWRIGHT_BROWSERS_PATH', 'PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH',
             'QAHOME', 'VP3_CHROMIUM', 'VP3_CHROMIUM_EXECUTABLE']
    env = {**{key: os.environ[key] for key in names if key in os.environ},
           'TZ': 'UTC', 'LANG': 'C.UTF-8', 'PYTHONDONTWRITEBYTECODE': '1'}
    if private is not None:
        private = Path(private).resolve()
        env.update(HOME=str(private), TMPDIR=str(private))
        env.setdefault('PLAYWRIGHT_BROWSERS_PATH', str(Path.home()/'.cache/ms-playwright'))
    return env


class Worker:
    def __init__(self, root, out, label):
        private = out / (label + '-private')
        private.mkdir(mode=0o700)
        self.errors = (out / (label + '.err')).open('xb')
        self.p = subprocess.Popen(['php', '-d', 'display_errors=stderr', 'tests/autonomous-worker-v7.php', '--stdio'],
                                  cwd=root, stdin=subprocess.PIPE, stdout=subprocess.PIPE, stderr=self.errors, env=clean_env(private))

    def request(self, command=None):
        if command:
            self.p.stdin.write((command + '\n').encode())
            self.p.stdin.flush()
        with selectors.DefaultSelector() as ready:
            ready.register(self.p.stdout, selectors.EVENT_READ)
            require(ready.select(LIMITS['worker_s']), 'Primary worker missed deadline')
        line = self.p.stdout.readline()
        require(line, 'Worker ended early. See private error log.')
        return json.loads(line)

    def close(self):
        if self.p.poll() is None:
            self.p.stdin.write(b'close\n')
            self.p.stdin.flush()
            self.p.wait(timeout=10)
        self.errors.close()
        require(self.p.returncode == 0, 'Worker exited abnormally')


def command(case):
    name, *args = case.split()
    if name.endswith('.mjs'):
        return ['node', 'tests/' + name, *args]
    return ['php', 'tests/' + name + '.php', *args]


def schedule(roles):
    cases = list(dict.fromkeys(v['matched_test'][:-4] for v in roles.values()))
    return [(hour * 3600, case) for hour, batch in EVENTS.items()
            for case in dict.fromkeys(batch + (cases if hour == 0 else []))]


def run_case(root, out, index, case):
    log = out / ('case-%03d.log' % index)
    begin = time.monotonic()
    with log.open('xb') as stream, tempfile.TemporaryDirectory(dir=out) as scratch:
        # Browser fixtures add gates and save screenshots. Isolate all their writes
        # in a fresh disposable copy of the same primary revision.
        work = root
        if '.mjs' in case:
            work = shutil.copytree(root, Path(scratch)/'web', copy_function=shutil.copyfile)
        try:
            rc = subprocess.run(command(case), cwd=work, stdout=stream, stderr=subprocess.STDOUT,
                                env=clean_env(scratch), timeout=480).returncode
        except subprocess.TimeoutExpired:
            rc = 124
    data = log.read_bytes()
    lines = data.decode(errors='replace').splitlines()
    result = dict(case=case, index=index, rc=rc, ms=round((time.monotonic()-begin)*1000),
                  file=log.name, sha256=digest(data), lines=len(lines))
    if case.endswith('--phase7'):
        starts = [line.split() for line in lines if line.startswith('COLD7 ')]
        result['starts'] = {w: [int(x[3]) for x in starts if x[1] == w] for w in ('1280','390')}
        result['pages'] = {p: [int(x.split()[2]) for x in lines if x.startswith('PAGE7 ' + p + ' ')]
                           for p in ('Upgrade', 'DDD')}
        result['stall'] = next((int(x.split()[1]) for x in lines if x.startswith('STALL7 ')), 0)
    for line in lines:
        if line.startswith(('RECOVERY7 ', 'FAULT7 ', 'POLICY7 ')):
            result['details'] = json.loads(line.split(' ', 1)[1])
    return result


def host_probe(root, out):
    # Prove that the copied tree can start the same PHP CLI and local browser
    # the scheduled cases will use, before accepting any elapsed time.
    with tempfile.TemporaryDirectory(dir=out) as private:
        env = clean_env(private)
        probe = """
            if (PHP_SAPI!=='cli'||ini_get('auto_prepend_file')||ini_get('auto_append_file')
                ||realpath(sys_get_temp_dir())!==realpath(getenv('TMPDIR')))exit(1);
            foreach(['pdo_sqlite','mbstring','openssl','sodium','dom','curl','fileinfo','pcntl'] as $ext){
                if(!extension_loaded($ext)){fwrite(STDERR,'Missing PHP extension '.$ext.PHP_EOL);exit(1);}
            }
            $db=new PDO('sqlite:'.sys_get_temp_dir().'/probe.sqlite');
            $db->exec('CREATE TABLE probe(id INTEGER PRIMARY KEY)');
            echo PHP_VERSION;
        """
        php = subprocess.check_output(['php', '-r', probe], cwd=root, env=env, timeout=20, text=True)
        smoke = """
            import {chromium} from 'playwright';
            const browser=await chromium.launch({headless:true,
                executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined});
            try {
                const page=await browser.newPage();
                await page.setContent('<title>isolated</title>');
                if(await page.title()!=='isolated')throw new Error('Browser unavailable');
                console.log(browser.version());
            } finally { await browser.close(); }
        """
        chrome = subprocess.check_output(['node', '--input-type=module', '-e', smoke],
                                         cwd=root, env=env, timeout=60, text=True)
    return dict(php=php.strip(), chromium=chrome.strip(), database='private SQLite', free_bytes=shutil.disk_usage(out).free)


def preflight(root, out, roles):
    host = host_probe(root, out)
    sample = Worker(root, out, 'preflight')
    try:
        config = sample.request()
        require(set(config['ready']) == set(roles) - {'ob1'}, 'Unexpected roster')
        turns = [sample.request('turn') for _ in range(9)]
    finally:
        sample.close()
    primary = turns[0]['primary']
    require(len(primary)==28 and turns[0]['busy'] and turns[1]['opening_ack']==28, 'Lost initial receipt')
    require(all(e['ok'] and e['native'] and (e['assessment'] if e['lane']=='ob1' else
                e['lane']=='app_suggestions' and not e['assessment'] and not e['read'])
                for t in turns for e in t['executive']), 'Unconfirmed planning receipt')
    require(all(e['ok'] for t in turns for e in t['private']), 'Unconfirmed preparation')
    require(not any(t['chat_open'] for t in turns), 'Browser dependency')
    require(config['baseline'][1]==turns[-1]['totals'][1],'Unexpected primary message')
    require(max(t['worker_ms'] for t in turns) < LIMITS['worker_s'] * 1000, 'Insufficient headroom')
    policy = run_case(root, out, 999, 'autonomous-policies-v7')
    require(policy['rc']==0 and policy['details']['selection']=='full_when_due','Policy replay failed')
    return dict(inspection={r['role']: r['status'] for r in primary}, busy_ack=turns[1]['opening_ack'],
                read_slots=len(primary)+len(turns[0]['secondary']), worker_ms=[t['worker_ms'] for t in turns],
                policy=policy, schema=config['schema'], host=host)


class Evidence:
    def __init__(self, out):
        self.out = out
        self.log = (out/'events.jsonl').open('xb')
        self.count, self.previous = 0, '0'*64
        self.t0 = time.monotonic()

    def add(self, kind, payload):
        record = dict(sequence=self.count, time=stamp(), seconds=round(time.monotonic()-self.t0,3),
                      previous=self.previous, kind=kind, data=payload)
        encoded = dump(record).encode()
        self.log.write(encoded + b'\n')
        self.log.flush()
        os.fsync(self.log.fileno())
        self.count += 1
        self.previous = digest(encoded)
        save(self.out/'latest.json', dict(sequence=self.count-1, time=record['time'], seconds=record['seconds'],
                                          kind=kind, last=self.previous))


def review(out, live=False):
    config = json.loads((out/'trial.json').read_bytes())
    require(not (out/'DISCARDED').exists(),'Discarded run')
    root = out/'source'
    verify_copy(root, config['code']['files'])
    prev, total = '0'*64, 0
    first, end, opening, current_ack = None, None, None, None
    replacements = Counter()
    outstanding, original_ids, verified_opening = set(), set(), set()
    latest_details = {}
    input_events, scoped = Counter(), {}
    first_receipts = {}
    site_reads = []
    independent_plans = 0
    faults, active, seen, remaining = Counter(), {}, {}, set()
    rows, phases, samples, timings, matches = {}, {}, [], {}, {}
    roles = config['cases']
    secondary = set(config['runtime']['secondary'])
    windows = {str(w):{r:Counter() for r in roles} for w in BOUNDS[:-1]}
    secondary_times = defaultdict(list)
    calls = completed = 0
    workflow, timings_ms, db_ms = {}, [], []
    latest_cpu = peak = 0
    latest = None
    kind = None
    last_t = -1
    with (out/'events.jsonl').open('rb') as f:
        for raw in f:
            if live and not raw.endswith(b'\n'):
                break
            event = json.loads(raw)
            require(event['previous']==prev and event['sequence']==total,'Broken evidence chain')
            prev, total = digest(raw.rstrip(b'\n')), total+1
            t, kind, value = event['seconds'], event['kind'], event['data']
            latest = event['time']
            require(t>=last_t,'Non-monotonic event')
            last_t=t
            if kind=='start':
                require(total==1 and value==digest((out/'trial.json').read_bytes()),'Configuration changed')
                first = datetime.fromisoformat(latest).timestamp()
            require(first is not None,'Missing start')
            if abs(datetime.fromisoformat(latest).timestamp()-first-t)>LIMITS['max_clock_drift_s']:
                faults['clock discontinuity']+=1
            w = str(max(h for h in BOUNDS[:-1] if t>=h*3600))
            if kind=='turn':
                samples.append(t)
                if value['chat_open']: faults['primary Chat activated']+=1
                if 'opening_ack' in value:
                    opening=value['opening_ack']
                    current_ack=value.get('opening_current_ack')
                    if t>LIMITS['first_ob1_s']:faults['late first acknowledgment']+=1
                if value.get('schedule',{}).get('failed'): faults['scheduler failure']+=1
                scheduler=value.get('schedule',{})
                if scheduler.get('attempted',0)!=scheduler.get('observed',0):faults['unaccounted scheduled read']+=1
                if value['worker_ms']>=LIMITS['worker_s']*1000: faults['slow worker']+=1
                if value['totals'][1]!=config['runtime']['baseline'][1]: faults['unplanned post']+=1
                phases.update(value['arrivals'])
                for name in value['inputs']:
                    require(name in ('profile_event','marketing_catalog','watch_observation','github_inventory'),'Unexpected test input')
                    delay = {'profile_event':7245,'marketing_catalog':7305,'watch_observation':45,'github_inventory':7365}[name]
                    if value['elapsed']<delay or (not input_events[name] and value['elapsed']>delay+LIMITS['heartbeat_gap_s']):
                        faults['mistimed input '+name]+=1
                    input_events[name]+=1
                for v in value['primary']+value['secondary']:
                    owner, r, status = v['owner'],v['role'],v['status']
                    if v['due']>v['attempt'] or v['attempt']-v['due']>LIMITS['oldest_due_s']:
                        faults['deadline '+str(owner)+' '+r]+=1
                    if owner==2:
                        require(r in secondary,'Unauthorized secondary claim')
                        secondary_times[r].append(t)
                        continue
                    require(owner==1 and r in roles and r!='ob1','Out-of-scope receipt')
                    if len(samples)==1:
                        original_ids.add(v['receipt'])
                        first_receipts[r]=v
                    # Count positive work on a limited source separately. It cannot
                    # supply a missing complete read or bypass an acknowledgment.
                    detail=v.get('detail',{})
                    if r in ('profile','marketing') and status=='ready' and v['count']:
                        name='profile_event' if r=='profile' else 'marketing_catalog'
                        if not input_events[name]:faults['credit before import '+r]+=1
                        elif first_receipts[r]['status']=='limited' and first_receipts[r]['source']!=v['source']:
                            scoped.setdefault(name,v['receipt'])
                    if r=='github' and detail.get('watch')=='observed_current':
                        if not input_events['watch_observation'] or status!='limited' or detail.get('catalog')!='limited':
                            faults['watch scope']+=1
                        elif value.get('exact_watch') and first_receipts[r]['detail'].get('watch')=='awaiting_first_observation':
                            scoped.setdefault('exact_watch',v['receipt'])
                    if r=='github' and status=='ready':
                        if input_events['github_inventory']<2 or not value.get('inventory_confirmed') or not value.get('exact_watch'):
                            faults['unconfirmed GitHub inventory']+=1
                        else:
                            scoped.setdefault('github_inventory',v['receipt'])
                    if r=='brainstorm' and status=='ready':
                        if input_events['github_inventory']<2 or not v['count']:
                            faults['unconfirmed complete briefs']+=1
                        else:
                            scoped.setdefault('complete_briefs',v['receipt'])
                    if r=='brainstorm' and detail.get('briefs')=='reviewed' and v['count'] and status=='limited':
                        scoped.setdefault('available_briefs',v['receipt'])
                    if v['status']=='ready':latest_details.pop(r,None)
                    else:latest_details[r]=v.get('detail',{})
                    cell=windows[w][r]
                    cell['attempts']+=1
                    cell[status]+=1
                    if v['count']:cell['nonempty']+=1
                    if not v['count'] and status=='ready':cell['quiet']+=1
                    if v['changed']:cell['changed']+=1
                    require(v['receipt'] not in seen,'Reused receipt')
                    seen[v['receipt']]=r
                    if status!='unavailable':
                        remaining.add(v['receipt'])
                    rows.setdefault(r,[]).append(t)
                for link in value.get('replacements',[]):
                    prior, successor, role = link['old'], link['new'], link['role']
                    require(seen.get(prior)==role and seen.get(successor)==role and prior<successor,
                            'Invalid replacement chain')
                    if prior in remaining:
                        outstanding.add(prior)
                        replacements['same_revision' if link['same_revision'] else 'changed_revision']+=1
                        windows[w][role]['replaced_before_review']+=1
                for e in value['executive']:
                    calls+=int(bool(e['provider']))
                    bound=(e['ok'] and e['native'] and isinstance(e['provider'],dict)
                           and e['provider'].get('participants')==29 and e['provider'].get('offered')==e['read'])
                    if e['lane']=='app_suggestions':
                        if not bound or e['assessment'] or e['read'] or e['provider']['history']:
                            faults['unverified App Suggestions plan']+=1
                        else:
                            independent_plans+=1
                        continue
                    if (not bound or e['lane']!='ob1' or not e['assessment'] or
                            {r:len(ids) for r,ids in (e['read'] or {}).items()}!=(e['provider']['history'] or {})):
                        faults['unverified OB1 assessment']+=1
                        continue
                    completed+=1
                    rows.setdefault('ob1',[]).append(t)
                    windows[w]['ob1']['assessments']+=1
                    for r, ids in (e['read'] or {}).items():
                        for ident in ids:
                            if seen.get(ident)!=r or ident not in remaining:
                                faults['invalid or repeated handoff']+=1
                                continue
                            remaining.remove(ident)
                            if ident in original_ids and t<=LIMITS['first_ob1_s']:verified_opening.add(ident)
                            outstanding.discard(ident)
                            windows[w][r]['read']+=1
                for x in value['private']:
                    calls+=x['calls']
                    if not x['ok']:faults['unconfirmed '+x['tool']]+=1
                    elif x['tool']=='connected-sites.scan':site_reads.append(t)
                if calls!=value['fixture_calls']:faults['fixture cost discrepancy']+=1
                for entry in value['reconcile']:workflow[entry['id']]=entry['status']
                if len(workflow)!=value['workflow_count']:faults['unexplained workflow removal']+=1
                active={item['id']:item for item in value['queue']}
                if set(active)!={k for k,v in workflow.items() if v not in ('completed','failed','cancelled')}:
                    faults['workflow balance']+=1
                timings_ms.append(value['worker_ms'])
                db_ms.append(value['db_probe_ms'])
                latest_cpu=value['cpu_seconds']
                peak=max(peak,value['peak_bytes'])
            elif kind=='case':
                targets=config['cases_due']
                idx=value['index']
                start,name=targets[idx]
                require(idx not in matches and name==value['case'],'Wrong matched scenario')
                require(value['sha256']==digest((out/value['file']).read_bytes()),'Changed case log')
                matches[idx]=value
                if value['rc'] or not value['lines'] or not start<=t<start+3600:faults['scenario '+name]+=1
                if name.endswith('--crash-boundaries'):
                    details=value.get('details',{})
                    if details.get('effects')!=1 or details.get('ms',float('inf'))>=LIMITS['urgent_fixture_s']*1000:
                        faults['uncertain dispatch']+=1
                if 'starts' in value:
                    for width, values in value['starts'].items():
                        if len(values)!=10 or max(values)>=LIMITS['load_ms']:faults['cold '+width]+=1
                        if values: timings[width]=dict(median=statistics.median(values),worst=max(values),all=values)
                    for page,values in value['pages'].items():
                        if len(values)!=3 or max(values)>=LIMITS['load_ms']:faults[page]+=1
                        timings[page]=values
                    if value['stall']<125000:faults['short stall']+=1
            elif kind=='end':
                end=t
                v=value['views']
                if value['before']!=value['after'] or len(v)!=4 or v[:2]!=v[2:] or v[1]['roles']!=29 or any(x['state']!='ready' for x in v):
                    faults['reopen']+=1
            elif kind=='aborted':faults['aborted']+=1
    elapsed=end if end else (samples[-1] if samples else 0)
    if not live:
        if not samples or samples[0]>LIMITS['worker_s'] or len(samples)!=DAY//PERIOD:faults['turn count']+=1
        if any(s=='failed' for s in workflow.values()):faults['failed primary workflow']+=1
        require(end and end>=DAY and kind=='end','Missing 24-hour closure')
        require(len(samples)==DAY//PERIOD,'Missing a scheduled turn')
        require(json.loads((out/'latest.json').read_bytes())['last']==prev,'Missing final digest')
        require(config['limits']==LIMITS,'Limits do not match')
        require(config['preflight']['policy']['sha256']==digest((out/'case-999.log').read_bytes()),'Changed preflight')
        require(sorted(tuple(x) for x in config['cases_due'])==sorted(schedule(roles)),'Changed case list')
        if len(matches)!=len(config['cases_due']):faults['missing scenarios']+=1
        if set(phases)!={'mail','secondary_backlog','calendar_change','correction','mail_access_withdrawn'}:
            faults['missing event']+=1
        if input_events['profile_event']!=1 or input_events['marketing_catalog']!=1 or not input_events['watch_observation']:
            faults['source arrival']+=1
        if set(scoped)!={'profile_event','marketing_catalog','exact_watch','available_briefs','github_inventory','complete_briefs'}:
            faults['unverified scoped review']+=1
        if any(x['status']!='approval_pending' for x in active.values()):faults['unexpected unfinished work']+=1
        if remaining:faults['unread handoffs']+=len(remaining)
        if outstanding:faults['unreviewed prior revisions']+=len(outstanding)
    if (not live or elapsed>LIMITS['first_ob1_s']) and (opening!=28 or len(verified_opening)!=28):
        faults['initial backlog']+=1
    if calls>LIMITS['owner_calls']:faults['cost ceiling']+=1
    def gap(series):
        points=[0,*series,elapsed]
        return round(max(b-a for a,b in zip(points,points[1:])),3)
    if gap(samples)>LIMITS['heartbeat_gap_s']:faults['lost heartbeat']+=1
    if gap(site_reads)>LIMITS['attempt_gap_s']:faults['missed connected site scan']+=1
    gaps={r:gap(rows.get(r,[])) for r in roles}
    for r,g in gaps.items():
        if g>LIMITS['attempt_gap_s']:faults['role gap '+r]+=1
    for r in secondary:
        if gap(secondary_times[r])>LIMITS['attempt_gap_s']:faults['second owner '+r]+=1
    observed=sum(bool(c) for cells in windows.values() for c in cells.values())
    if not live and observed!=203:faults['incomplete window coverage']+=1
    missing=[r for r in roles if r!='ob1' and not any(c[r]['ready'] for c in windows.values())]
    # Timed coverage is never a substitute for user-level positive or semantic proof.
    state='in progress' if live else ('failed' if faults or missing else 'elapsed, individual acceptance review required')
    return dict(state=state,revision=config['code']['revision'],tree=config['code'].get('tree'),
                through=latest,seconds=elapsed,turns=len(samples),source_arrivals=input_events,
                scoped_reviews={name:dict(receipt=ident,acknowledged=ident not in remaining) for name,ident in scoped.items()},
                oldest_heartbeat_gap=gap(samples),assessment_count=completed,opening_ack=opening,
                opening_latest_ack=current_ack, superseded_before_read=replacements,
                superseded_unread=sorted(outstanding), app_suggestion_plans=independent_plans,
                workflow_balance=Counter(workflow.values()),max_worker_ms=max(timings_ms,default=0),
                max_db_probe_ms=max(db_ms,default=0),peak_bytes=peak,cpu_seconds=latest_cpu,role_gaps=gaps,
                secondary_gaps={r:gap(s) for r,s in secondary_times.items()},attempts=len(seen),unread=sorted(remaining),
                missing_complete_read=missing,coverage_details=latest_details,approved_or_pending=active,provider_fixture_calls=calls,external_spend=0,
                verified_site_scans=len(site_reads),max_site_gap=gap(site_reads),
                observations=observed,expected=203,elapsed_cases=len(matches),faults=faults,cold=timings,
                windows=windows,last_digest=prev)


def run(out, rehearse=False):
    os.umask(0o077)
    out = out.resolve()
    for path in (ROOT, out):
        require(not set(part.lower() for part in path.parts).intersection({'public_html','htdocs','www','wwwroot','httpdocs'}),
                'Use a private directory outside the web server')
    require(ROOT not in out.parents and out != ROOT,'Evidence belongs outside the checkout')
    out.parent.mkdir(parents=True, exist_ok=True)
    # One supervisor per evidence parent. Never resume or overwrite old runs.
    lock = os.open(out.parent, os.O_RDONLY | os.O_DIRECTORY)
    try:
        try:
            fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except BlockingIOError as error:
            raise RuntimeError('There is already an active trial in this evidence parent') from error
        run_isolated(out, rehearse)
    finally:
        os.close(lock)


def run_isolated(out, rehearse):
    from concurrent.futures import ThreadPoolExecutor
    out.mkdir(mode=0o700, exist_ok=False)
    source = out/'source'
    code = revision_copy(source)
    verify_copy(source,code['files'])
    roles = json.loads((source/'tests/fixtures/autonomous-cases-v7.json').read_bytes())
    entries = schedule(roles)
    require(len(roles)==29 and all((source/command(name)[1]).is_file() for _,name in entries),'Missing test files')
    print('Frozen',code['revision'],len(code['files']),flush=True)
    bench = preflight(source, out, roles)
    save(out/'preflight.json',bench)
    verify_copy(source,code['files'])
    print('Preflight completed',bench['busy_ack'],flush=True)
    if rehearse:
        return
    worker = Worker(source,out,'primary')
    config = worker.request()
    require(config['schema']==bench['schema'],'Schema inconsistent across owners')
    save(out/'trial.json',dict(code=code, runtime=config, cases=roles, limits=LIMITS, preflight=bench,
         platform={'server':'isolated CLI SQLite and local HTTP PHP workers','timer':'monotonic',
                   'period':PERIOD,'browser_timezone':'America/Phoenix','duration':DAY,'batches':5,
                   'model':'controlled read-only responses','live_connections':False,
                   'python':sys.version.split()[0],'node':subprocess.check_output(['node','-v'],text=True).strip(),
                   'cpus':len(os.sched_getaffinity(0)),'free_bytes':shutil.disk_usage(out).free}, cases_due=entries))
    evidence = Evidence(out)
    evidence.add('start',digest((out/'trial.json').read_bytes()))
    start=evidence.t0
    print('Day started',stamp(),flush=True)
    last, pending, launched = start, {}, set()
    try:
        with ThreadPoolExecutor(max_workers=1) as tasks:
            for slot in range(DAY//PERIOD):
                require(not (out/'DISCARDED').exists(),'Abandoned test directory')
                target=start+slot*PERIOD
                time.sleep(max(0,target-time.monotonic()))
                require(time.monotonic()-last<LIMITS['heartbeat_gap_s'],'Continuity interrupted')
                if slot and slot%10==0:verify_copy(source,code['files'])
                turn=worker.request('turn')
                now=time.monotonic()
                evidence.add('turn',turn)
                require(now-last<LIMITS['heartbeat_gap_s'],'Lost a heartbeat during the worker call')
                last=now
                for idx,(due,case) in enumerate(entries):
                    if idx not in launched and now-start>=due:
                        launched.add(idx)
                        pending[idx]=tasks.submit(run_case,source,out,idx,case)
                for idx in list(pending):
                    if pending[idx].done():
                        evidence.add('case',pending.pop(idx).result())
                if slot%120==0 or slot==1:
                    print('Worker turn',slot,stamp(),'primary reads',len(turn['primary']),
                          'initial ack',turn.get('opening_ack'),'cases queued',len(pending),flush=True)
            require(len(launched)==len(entries) and not pending,'Unfinished matched cases')
            time.sleep(max(0,start+DAY+10-time.monotonic()))
            require(time.monotonic()-last<LIMITS['heartbeat_gap_s'],'No final heartbeat')
            verify_copy(source,code['files'])
            result=worker.request('reopen')
            worker.close()
            evidence.add('end',result)
        score=review(out)
        save(out/'result.json',score)
        print('Trial closed',score['state'],score['observations'],flush=True)
    except BaseException as e:
        evidence.add('aborted',{'type':type(e).__name__,'reason':str(e)[:180]})
        raise
    finally:
        evidence.log.close()
        if worker.p.poll() is None:
            worker.p.terminate()
            worker.p.wait(timeout=5)


if __name__=='__main__':
    parser=argparse.ArgumentParser(description=__doc__)
    parser.add_argument('action',choices=['run','preflight','status','verify'])
    parser.add_argument('directory',type=Path)
    options=parser.parse_args()
    path=options.directory.resolve()
    if options.action in ('run','preflight'):
        run(path,options.action=='preflight')
    else:
        report=review(path,options.action=='status')
        if options.action=='status':
            age=time.time()-datetime.fromisoformat(report['through']).timestamp()
            if age>LIMITS['heartbeat_gap_s']:report['state']='stale or ended, verify closure'
        print(json.dumps(report,indent=2))
