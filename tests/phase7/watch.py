"""Small read-only observer. The observer only needs a mirror of pulse.json."""
import argparse
import fcntl
import json
import math
import os
import re
import time
from datetime import datetime
from pathlib import Path

HEX = re.compile('[0-9a-f]{64}')
LIMIT = 60


def iso(value):
    dt = datetime.fromisoformat(value)
    if dt.tzinfo is None:
        raise ValueError('timezone required')
    return dt.timestamp()


def make_pulse(old, event, fingerprint, config):
    kind = event['kind']
    # Case completion, polling and log traffic must never refresh the worker clock.
    if kind not in ('start', 'turn', 'end', 'rehearsal_end', 'aborted'):
        return old
    if kind == 'start':
        return dict(run=event['data'], revision=config['code']['revision'], tree=config['code']['tree'],
                    mode=config['mode'], started=event['time'], heartbeat=None, elapsed=0,
                    sequence=0, turns=0, max_gap=0, state='starting', digest=fingerprint)
    p = dict(old)
    gap = max(event['seconds'] - p['elapsed'],
              iso(event['time']) - iso(p['heartbeat'] or p['started']))
    p.update(sequence=event['sequence'], max_gap=round(max(p['max_gap'], gap), 3), digest=fingerprint)
    if kind == 'turn':
        p.update(state='recording', turns=p['turns']+1, heartbeat=event['time'], elapsed=event['seconds'])
    else:
        p.update(state=kind, closed=event['time'])
    return p


def classify(p, run, now, prior=None):
    if not isinstance(p, dict) or p.get('run') != run:
        return 'wrong run'
    if not all(re.fullmatch('[a-f0-9]{40}', p[k]) for k in ('tree', 'revision')) or not HEX.fullmatch(p['digest']):
        return 'invalid evidence'
    if p['state'] not in ('starting','recording','end','aborted','rehearsal_end') or p['mode'] not in ('day','rehearsal'):
        return 'invalid evidence'
    if any(type(p[k]) not in (int,float) or not math.isfinite(p[k]) or p[k] < 0
           for k in ('max_gap','elapsed','sequence','turns')):
        return 'invalid evidence'
    if (type(p['turns']) is not int or type(p['sequence']) is not int or p['turns'] > p['sequence']
            or bool(p['turns']) != bool(p['heartbeat']) or (p['state']=='recording' and not p['turns'])):
        return 'invalid evidence'
    started = iso(p['started'])
    beat = iso(p['heartbeat']) if p['heartbeat'] else started
    if beat > now+5 or abs(beat-started-p['elapsed']) > 5:
        return 'clock mismatch'
    if prior:
        if any(p[k]!=prior[k] for k in ('tree','revision','started','mode')):
            return 'identity changed'
        if (any(p[k]<prior[k] for k in ('sequence','turns','elapsed','max_gap'))
                or (p['sequence']==prior['sequence'] and p!=prior)
                or (prior['state'] in ('end','aborted','rehearsal_end') and prior!=p)):
            return 'recording regressed'
    if p['state']=='aborted':
        return 'worker aborted'
    if p['max_gap'] > LIMIT:
        return 'heartbeat gap'
    if p['state'] in ('end','rehearsal_end'):
        closed = iso(p['closed'])
        if not beat <= closed <= now+5 or closed-beat > LIMIT:
            return 'invalid closure'
        if p['state']=='rehearsal_end' and p['mode']=='rehearsal':
            return 'rehearsal ended'
        if p['state']!='end' or p['mode']!='day' or p['turns']!=2880 or closed-started<86400:
            return 'invalid closure'
        return 'closed for review'
    if now-beat>LIMIT:
        return 'stale heartbeat'
    return p['state']


OK = {'starting','recording','rehearsal ended','closed for review'}


def read_pulse(path, run, prior=None, now=None):
    try:
        with path.open('rb') as src:
            p = json.loads(src.read(4097))
        status = classify(p, run, time.time() if now is None else now, prior)
        if status in OK | {'worker aborted','stale heartbeat','heartbeat gap'}:
            return status, p
        return status, prior
    except FileNotFoundError:
        return ('workspace unavailable' if not path.parent.exists() else 'evidence missing'), prior
    except OSError:
        return 'evidence inaccessible', prior
    except (TypeError,ValueError,KeyError,OverflowError,AttributeError):
        return 'invalid evidence', prior


def record(path, state, run, now=None):
    path, state = path.resolve(), state.resolve()
    if not HEX.fullmatch(run) or path.parent==state or path.parent in state.parents:
        raise ValueError('Use a pinned run and a separate private observer directory')
    state.mkdir(mode=0o700, parents=True, exist_ok=True)
    with (state/(run+'.jsonl')).open('a+',encoding='utf-8') as journal:
        fcntl.flock(journal, fcntl.LOCK_EX)
        journal.seek(0)
        previous = None
        for line in journal:
            previous = json.loads(line)
        prior = previous['pulse'] if previous else None
        status, pulse = read_pulse(path, run, prior, now)
        changed = not previous or previous['status']!=status
        incident = status not in OK
        if changed or prior!=pulse:
            entry = dict(observed=time.time() if now is None else now, status=status, pulse=pulse,
                         incident=incident, changed=changed)
            journal.write(json.dumps(entry,allow_nan=False)+'\n')
            journal.flush()
            os.fsync(journal.fileno())
        return dict(run=run, status=status, incident=incident, changed=changed,
                    turns=pulse['turns'] if pulse else None)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('pulse', type=Path)
    parser.add_argument('--state', type=Path, required=True)
    parser.add_argument('--run-id', required=True)
    parser.add_argument('--once', action='store_true')
    args = parser.parse_args()
    os.umask(0o077)
    while True:
        outcome = record(args.pulse, args.state, args.run_id)
        if outcome['changed'] or args.once:
            print(json.dumps(outcome), flush=True)
        if args.once:
            return 2 if outcome['incident'] else 0
        time.sleep(15)


if __name__=='__main__':
    raise SystemExit(main())
