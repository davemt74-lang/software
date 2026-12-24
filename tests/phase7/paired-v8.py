"""Short, offline Phase 7 comparison. No service, live credentials or day mode."""
import argparse
import concurrent.futures
import json
import os
from pathlib import Path
import runpy
import sqlite3
import subprocess
import tempfile
import time

ROOT = Path(__file__).resolve().parents[2]
TRIAL = runpy.run_path(str(ROOT / 'tests/autonomous-trial-v7.py'))
check, digest, save = (TRIAL[k] for k in ('require', 'digest', 'save'))
FAMILY = ('quiet', 'delivery')
CHAT = ('open', 'closed')


def reconcile(db, spec, data, roles):
    """Independently count stored evidence after the PHP process has exited."""
    check(db.execute('PRAGMA quick_check').fetchone()[0]=='ok','Database damage')
    marker = db.execute('SELECT ticket FROM rehearsal_origin_v8').fetchall()
    check(marker==[(spec['ticket'],)], 'Foreign or repeated store')
    check((data['open'], data['delivery']) == (spec['chat']=='open',spec['population']=='delivery'),
          'Wrong case')
    counts = db.execute('SELECT COUNT(*) FROM chat_messages').fetchone()[0]
    check(counts==data['baseline']+spec['posts'], 'Missing or unexpected Chat write')
    rows = db.execute("""SELECT role_id,entry_key,status,run_id,ob1_epoch,observed_epoch,original_epoch
        FROM vp3_role_journal_v3 WHERE owner_id=1 AND agent_id=17 AND chat_id=170 AND policy_revision=?
        AND kind='inspection' ORDER BY id""",(data['revision'],)).fetchall()
    history = {}
    for role,key,status,run,ack,seen,due in rows:
        check(run==data['run'] and ack>0 and seen>0 and due>0,'Missing acknowledgement')
        history.setdefault(role,[]).append(dict(id=key,state=status,observed=seen,original=due,ack=ack))
    check(len(rows)==len({r[1] for r in rows})==data['receipts']==data['turns'][-1]['inspections'],
          'Wrong receipt cardinality')
    check(set(history)==roles-{'ob1'} and all(h[-1]['state']=='ready' for h in history.values()),
          'Missing or incomplete inspection')
    check({key:[role,status] for role,key,status,*_ in rows}==data.pop('pending'),
          'Acknowledgements differ from the original set')
    check(all(t['open']==data['open'] and t['attempt']==i for i,t in enumerate(data['turns'],1))
          and data['turns'][-1]['ready']==28, 'Heartbeat mismatch')
    check(all(0<=b['elapsed']-a['elapsed']<=TRIAL['LIMITS']['heartbeat_gap_s']
              for a,b in zip(data['turns'],data['turns'][1:])), 'Missing rehearsal turn')
    check(any(r['state']=='limited' for r in history['brainstorm']) and
          any(r['state']=='limited' for r in history['commerce']), 'Missing partial page')
    check(db.execute("""SELECT COUNT(*) FROM agent_workflow_runs w
        JOIN agent_workflow_actions a ON w.id=a.run_id AND w.owner_user_id=a.owner_user_id
        JOIN agent_workflow_receipts r ON r.run_id=w.id AND r.action_id=a.id AND r.owner_user_id=w.owner_user_id
            AND r.result_json=a.result_json AND r.attempt_no=a.attempt_count
        WHERE w.id=? AND w.capability_key='initiative.plan' AND w.owner_user_id=1 AND w.agent_id=17
            AND w.status='completed' AND a.status='completed' AND r.status='completed'""",
        (data['run'],)).fetchone()[0]==1,'OB1 has no unique completed receipt')
    delivered = db.execute("""SELECT m.id,m.message,m.context_json,d.decision_id,d.role_id,a.deadline_epoch,e.id
        FROM vp3_owner_decisions_v6 d JOIN vp3_report_attention_v8 a ON a.decision_id=d.decision_id
        JOIN chat_messages m ON m.id=d.message_id AND m.conversation_id=d.chat_id
        JOIN vp3_specialist_events_v1 e ON e.message_id=m.id AND e.owner_id=d.owner_id
          AND e.agent_id=d.agent_id AND e.chat_id=d.chat_id AND e.specialist=d.role_id
          AND e.policy_revision=d.policy_revision AND e.source_key=d.report_id
        WHERE d.owner_id=1 AND d.agent_id=17 AND d.chat_id=170 AND d.run_id=?
          AND m.user_id IS NULL AND m.role='assistant' AND a.disposition='posted' AND e.state='posted'""",
        (data['run'],)).fetchall()
    check(len(delivered)==spec['posts'],'Wrong number of linked decisions')
    for mid,body,raw,decision,role,due,event in delivered:
        ctx=json.loads(raw)
        check(role==spec['role'] and due==data['due'] and mid==data['message']
              and ctx.get('owner_decision_id')==decision and ctx.get('specialist_event_id')==event
              and 'PRIVATE BRIEF' not in body and 'who can take it?' in body,
              'Stale, unlinked or incorrect decision')
    check(not db.execute('SELECT 1 FROM chat_messages WHERE id>? AND conversation_id<>170',
                         (data['cursor'],)).fetchone(),'Unexpected sibling message')
    data.update(history=history, expected=spec, posts=len(delivered))
    return data


def exercise(source, out, spec, roles):
    label=spec['population']+'-'+spec['chat']
    log=out/(label+'.log')
    with tempfile.TemporaryDirectory(dir=out) as private:
        env=TRIAL['clean_env'](private)
        env['VP3_REHEARSAL_TICKET']=spec['ticket']
        start=time.monotonic()
        with log.open('xb') as stream:
            result=subprocess.run(['php','-d','allow_url_fopen=0','tests/agent-team-rotation-v7.php',
                '--phase2','--paired','--'+spec['population'],'--'+spec['chat']],
                env=env,cwd=source,stdout=stream,stderr=subprocess.STDOUT,timeout=540)
        content=log.read_bytes()
        if result.returncode:
            print(label,content[-1600:].decode(errors='replace'),flush=True)
            raise RuntimeError(label+' failed')
        messages=[line[7:] for line in content.splitlines() if line.startswith(b'PROOF8 ')]
        check(len(messages)==1,'Missing closure')
        path=Path(private)/'snapshot.sqlite'
        with sqlite3.connect(path.as_uri()+'?mode=ro&immutable=1',uri=True) as db:
            # The same successful store must fail for a mismatched recipient,
            # lost acknowledgement or an opposite delivery expectation.
            for fault in ('store','receipt','post'):
                wrong=dict(spec)
                candidate=json.loads(messages[0])
                if fault=='store':
                    wrong['ticket']='unrelated'
                elif fault=='receipt':
                    candidate['pending'].pop(next(iter(candidate['pending'])))
                else:
                    wrong['posts']=1-spec['posts']
                try:
                    reconcile(db,wrong,candidate,roles)
                except RuntimeError:
                    continue
                raise RuntimeError('Accepted corrupt evidence: '+fault)
            data=reconcile(db,spec,json.loads(messages[0]),roles)
        db.close()
        restore=subprocess.run(['php','-d','allow_url_fopen=0','tests/phase7/restore-v8.php'],
            cwd=source,env=env,text=True,stdout=subprocess.PIPE,check=True,timeout=45)
        check(restore.stdout.startswith('RESTORE_V8=PASS'), 'Missing recovery evidence')
        data['recovery']=restore.stdout.strip()
        print(label, data['recovery'],flush=True)
        data.update(elapsed_ms=round((time.monotonic()-start)*1000),log_digest=digest(content))
        save(out/(label+'.json'),data)
        print('PAIRED7',label,'roles=28','ob1=1','ack='+str(data['receipts']),
              'posts='+str(data['posts']),'replayed=0',flush=True)
        return data


def plan(source, code):
    roster=json.loads((source/'tests/fixtures/autonomous-cases-v7.json').read_text())
    windows=json.loads((source/'tests/phase7/windows-v8.json').read_text())
    check(len(roster)==29 and 'ob1' in roster and set(windows)==set(roster)
          and all(len(w)==7 and all(w) for w in windows.values()), 'Incomplete role/window plan')
    specs=[dict(population=population,chat=chat,ticket=os.urandom(16).hex(),
                posts=int(population=='delivery'),role='production' if population=='delivery' else None)
           for population in FAMILY for chat in CHAT]
    return dict(mode='rehearsal',revision=code['revision'],tree=code['tree'],limits=TRIAL['LIMITS'],
                day_credit_seconds=0, live_endpoints=False, cases=specs, windows=windows, roles=list(roster))


def run(out):
    os.umask(0o077)
    check(ROOT not in out.parents and out!=ROOT and not {p.lower() for p in out.parts}.intersection(
        {'public_html','htdocs','www','wwwroot','httpdocs'}),'Use a private directory outside the checkout')
    out.mkdir(mode=0o700,parents=True,exist_ok=False)
    source=out/'source'
    code=TRIAL['revision_copy'](source)
    check(not code['absent'] and code['branch']=='vp3-specialist-remediation','Wrong branch or incomplete checkout')
    verify=lambda:TRIAL['verify_copy'](source,code['files'])
    verify()
    expected=plan(source,code)
    save(out/'expected.json',expected)
    frozen=digest((out/'expected.json').read_bytes())
    print('Frozen',expected['revision'],frozen,flush=True)
    with concurrent.futures.ThreadPoolExecutor(max_workers=4) as pool:
        jobs=[pool.submit(exercise,source,out,spec,set(expected['roles'])) for spec in expected['cases']]
        results=[job.result() for job in jobs]
    verify()
    check(frozen==digest((out/'expected.json').read_bytes()),'Expected results changed')
    check(len({r['expected']['ticket'] for r in results})==4 and len({r['schema'] for r in results})==1,
          'Copied store or unequal schemas')
    for population in FAMILY:
        a,b=[r for r in results if r['expected']['population']==population]
        check(a['posts']==b['posts'] and set(a['history'])==set(b['history']),'Open/closed mismatch')
    bounds=TRIAL['BOUNDS']
    entries=[dict(role=role,population=pop,hours=bounds[i:i+2],state='pending',requirement=goal)
             for role,goals in expected['windows'].items() for i,goal in enumerate(goals) for pop in FAMILY]
    save(out/'window-index.json',entries)
    save(out/'result.json',dict(revision=code['revision'],expected=frozen,mode='rehearsal',day_credit_seconds=0,
        live_devices='unverified',trials=[{k:r[k] for k in ('expected','receipts','posts','elapsed_ms','log_digest')}
                                         for r in results]))
    print('PAIRED_V8=PASS groups=4 stores=4 roles=29 day_credit=0 pending_window_rows='+str(len(entries)))


if __name__=='__main__':
    parser=argparse.ArgumentParser(description=__doc__)
    parser.add_argument('output',type=Path)
    run(parser.parse_args().output.resolve())
