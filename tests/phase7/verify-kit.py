"""Score six testing tools on a completed short, controlled rehearsal."""
import argparse
import json
import os
import subprocess
import tempfile
import threading
from collections import Counter
from pathlib import Path

import dashboard
from phase7 import watch
from phase7.score import TEAM, Book, projected, percentile

T = dashboard.TRIAL


def rejects(fn, kind=(ValueError, RuntimeError, FileExistsError)):
    try:
        fn()
    except kind:
        return True
    return False


def isolation(root, cfg, result, temp):
    frozen=root/'source'
    unit=(frozen/'tests/phase7/vp3-rehearsal@.service').read_text()
    scratch=temp/'copy'
    scratch.mkdir()
    file=scratch/'test.php'
    file.write_bytes(b'control')
    manifest={'test.php':T['digest'](file.read_bytes())}
    T['verify_copy'](scratch,manifest)
    file.write_bytes(b'changed')
    changed=rejects(lambda:T['verify_copy'](scratch,manifest))
    file.write_bytes(b'control')
    (scratch/'extra').touch()
    extra=rejects(lambda:T['verify_copy'](scratch,manifest))
    from unittest.mock import patch
    with patch.dict(os.environ,{'DATABASE_URL':'dummy','OPENAI_API_KEY':'dummy','ANTHROPIC_API_KEY':'dummy','VP3_IMAGE_TEST_DSN':'dummy'}):
        env=T['clean_env'](scratch)
    host=cfg['preflight']['host']
    return {
        'Clean, complete source snapshot':not cfg['code']['absent'] and len(cfg['code']['files'])>0,
        'Source edits rejected':changed,
        'Extra files rejected':extra,
        'Private permissions':all((p.stat().st_mode&0o077)==0 for p in (root,root/'trial.json',root/'events.jsonl')),
        'Private PHP and browser startup':bool(host['php'] and host['chromium'] and host['database']=='private SQLite'),
        'Separate homes and temporary storage':env['HOME']==env['TMPDIR']==str(scratch.resolve()) and
            (root/'primary-private').is_dir() and (root/'preflight-private').is_dir(),
        'Cloud secrets excluded':not any(k in env for k in ('DATABASE_URL','OPENAI_API_KEY','ANTHROPIC_API_KEY','VP3_IMAGE_TEST_DSN')),
        'No overwrite of an existing run':rejects(lambda:T['run'](scratch,True),FileExistsError),
        'Service configured for isolated networking and no restart':all(x in unit for x in ('PrivateNetwork=true','Restart=no','ProtectSystem=strict',' rehearse ')),
        'Short recordings refused by day verifier':rejects(lambda:T['review'](root,live=False))
    }


def monitoring(root, cfg, first, temp):
    run=T['digest']((root/'trial.json').read_bytes())
    start=watch.make_pulse(None,first,T['digest'](T['dump'](first).encode()),cfg)
    mirror=temp/'mirror'/'pulse.json'
    state=temp/'observer'
    now=watch.iso(start['started'])
    def observe(offset):
        return watch.record(mirror,state,run,now+offset)
    missing=observe(0)
    mirror.parent.mkdir()
    absent=observe(0)
    mirror.write_text('invalid')
    broken=observe(0)
    fake=dict(start,run='0'*64)
    T['save'](mirror,fake)
    wrong=observe(0)
    T['save'](mirror,start)
    live=observe(60)
    stale=observe(61)
    repeat=observe(66)
    after=watch.make_pulse(start,dict(kind='fixture'),'x',cfg)
    turn=dict(start,turns=1,heartbeat=start['started'],state='recording',sequence=1)
    T['save'](mirror,turn)
    observe(0)
    T['save'](mirror,start)
    back=observe(1)
    gap=watch.classify(dict(turn,max_gap=61),run,now)
    aborted=watch.classify(dict(turn,state='aborted'),run,now)
    closure=watch.classify(dict(turn,state='end',closed=start['started']),run,now)
    cli=subprocess.run(['python3','-B',str(dashboard.DIR/'watch.py'),str(root/'pulse.json'),
                        '--run-id',run,'--state',str(temp/'remote'),'--once'],capture_output=True,text=True,timeout=20)
    return {
        'Independent observer process':cli.returncode==0 and json.loads(cli.stdout)['status']=='rehearsal ended',
        'Workspace distinguished from missing file':missing['status']=='workspace unavailable' and absent['status']=='evidence missing',
        'Malformed pulse refused':broken['status']=='invalid evidence',
        'Different recording refused':wrong['status']=='wrong run',
        '60 seconds accepted and 61 flagged':not live['incident'] and stale['status']=='stale heartbeat',
        'Duplicate incident suppressed':stale['changed'] and not repeat['changed'],
        'Scenario traffic cannot refresh heartbeat':after==start,
        'Observed gap survives a later pulse':gap=='heartbeat gap',
        'Sequence rollback detected':back['status']=='recording regressed',
        'Aborts and false closures rejected':aborted=='worker aborted' and closure=='invalid closure'
    }


def participants(cfg, report):
    cards=report['cards']
    people=[c for r,c in cards.items() if r!='ob1']
    executive=cards['ob1']
    # Probe missing-window logic without creating a recording or using any day command.
    book=Book(cfg['cases'],T['BOUNDS'],T['LIMITS'])
    book.cells['tasks'][0].update(observed=1,ready=1,accepted=1)
    problems=Counter()
    book.finish(21601,False,{r:0 for r in cards},[],problems,set())
    return {
        '28 individual specialists plus OB1':len(people)==28 and set(cards)==set(cfg['runtime']['ready'])|{'ob1'},
        'Ten evidence checks on each card':all(len(c['checks'])==10 for c in cards.values()),
        '203 distinct window cells':sum(len(c['windows']) for c in cards.values())==203,
        'Every specialist inspected while OB1 was busy':cfg['preflight']['busy_ack']==28 and len(cfg['preflight']['inspection'])==28,
        '28 original receipts linked to assessments':len({c['original']['id'] for c in people})==28 and
            all(c['original']['assessment'] and c['checks']['Opening handoff']=='pass' for c in people),
        'Executive credit matched to native assessments':executive['reads']==report['assessment_count']>0 and
            executive['accepted']==sum(c['accepted'] for c in people),
        'Behavioral fixture linked for every participant':all(c['case_ids'] and c['checks']['Matched behavior']=='pass' for c in cards.values()),
        'Opening input limits preserved':all(cards[r]['original']['status']=='limited' for r in ('profile','marketing','github','brainstorm')),
        'Later missed window blocks earlier credit':problems['window 2h tasks']==1 and not problems['window 0h tasks'],
        'No short-run participant certification':all(c['earned']<10 and c['checks']['Unbroken day']=='pending'
            and all(w['state']=='pending' for w in c['windows'][1:]) for c in cards.values())
    }


def teamwork(report):
    case=next(x for x in report['scenarios'] if x['case']=='agent-team-decisions-v7')
    proof=case.get('details',{})
    labels=['Joint decision and travel deadline','All six arrival orders','Missing decisive inputs',
            'Independent notification permissions','Copied findings cannot vote twice','Contradictory venue reports',
            'Retired dispute clears correctly','Correction withdraws the conclusion','Competing calendar commitments',
            'An urgent hold removes the last valid hour']
    return {label:case['rc']==0 and key in proof.get('checks',[]) and (key!='order' or proof.get('orders')==6)
            for label,key in zip(labels,TEAM)}


def resources(report,turns):
    r=report['resources']
    p=r['projection']
    timed=[t['worker_ms'] for t in turns]
    return {
        'CPU changes measured':r['cpu_seconds']>0 and r['cpu_p95_pct'] is not None,
        'Peak allocated memory measured':r['peak_bytes']==max(t['peak_bytes'] for t in turns)>0,
        'SQLite page allocation recorded':r['db_peak_bytes']==max(t['db_bytes'] for t in turns)>0,
        'Probe latency verified':r['db_p95_ms']==percentile([t['db_probe_ms'] for t in turns]) and r['db_max_ms']>0,
        'Worker duration verified':r['worker_p95_ms']==percentile(timed) and r['worker_max_ms']==max(timed),
        'Calls reconciled to the owner budget':0<r['calls']<=r['budget']==6000 and 'fixture cost discrepancy' not in report['faults'],
        'Both directions metered':p['input_bytes']>=sum(e['provider']['bytes'] for t in turns for e in t['executive'])>0 and p['output_bytes']>0,
        'Rate calculation and rounding':projected(5,8,(2,10))['estimated_usd']==0.000024,
        'Invalid rates rejected':all(rejects(lambda:projected(4,8,q)) for q in ((-1,1),(1,float('inf')),(1,float('nan')))),
        'No paid usage or assumed price':p['estimated_usd'] is None and not r['spent_usd'] and not r['external_calls']
    }


def web(root,temp,screenshot):
    output=temp/'snapshot.html'
    dashboard.export(root,output)
    with dashboard.server(root) as server:
        t=threading.Thread(target=server.serve_forever,daemon=True)
        t.start()
        try:
            cmd=['node',str(dashboard.DIR/'dashboard-test.mjs'),'http://127.0.0.1:'+str(server.server_port),
                 str(output)]+([str(screenshot)] if screenshot else [])
            data=subprocess.check_output(cmd,text=True,timeout=150,env=T['clean_env'](temp))
            return json.loads(data)
        finally:
            server.shutdown()
            t.join()


def main():
    parser=argparse.ArgumentParser(description=__doc__)
    parser.add_argument('directory',type=Path)
    parser.add_argument('output',type=Path)
    parser.add_argument('--screenshots',type=Path)
    args=parser.parse_args()
    os.umask(0o077)
    root=args.directory.resolve()
    for dest in (args.output,args.screenshots):
        if dest and (root in dest.resolve().parents or dashboard.DIR.parents[1] in dest.resolve().parents):
            raise ValueError('Store audit artifacts outside the run and checkout')
    cfg=json.loads((root/'trial.json').read_bytes())
    report=T['review'](root,live=True)
    if cfg['mode']!='rehearsal' or report['elapsed_cases']!=report['expected_cases']:
        raise SystemExit('Requires a full short suite')
    events=[json.loads(line) for line in (root/'events.jsonl').read_bytes().splitlines()]
    turns=[e['data'] for e in events if e['kind']=='turn']
    with tempfile.TemporaryDirectory() as scratch:
        tmp=Path(scratch)
        features={'Dedicated test environment':isolation(root,cfg,report,tmp),
                  'Independent monitoring':monitoring(root,cfg,events[0],tmp),
                  'Participant scorecards':participants(cfg,report),
                  'Collaboration scenarios':teamwork(report),
                  'Resource and cost monitoring':resources(report,turns),
                  'Interactive dashboard':web(root,tmp,args.screenshots)}
    end=T['review'](root,live=True)
    if end['last_digest']!=report['last_digest']:
        raise SystemExit('Recording changed')
    scenarios_passed=not report['faults'] and report['state']=='rehearsal complete'
    tooling_passed=True
    for group,checks in features.items():
        count=sum(v is True for v in checks.values())
        print(group,count,'/ 10',*[k for k,v in checks.items() if v is not True])
        tooling_passed=tooling_passed and count==len(checks)==10
    passed=tooling_passed and scenarios_passed
    result=dict(features=features,passed=passed,tooling_passed=tooling_passed,scenarios_passed=scenarios_passed,
                run=report['pulse']['run'],digest=report['last_digest'],
                tree=report['tree'],faults=report['faults'])
    with args.output.open('x') as stream:
        stream.write(json.dumps(result,indent=2)+'\n')
    if not passed:
        raise SystemExit('Review failed checks or native scenarios')


if __name__=='__main__':
    main()
