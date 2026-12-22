"""Fold the verified primary evidence. Fixtures can satisfy only the scenario check."""
import math
import re
from collections import Counter
from statistics import median

TEAM = ('decision','order','missing','consent','independence','dispute','resolved',
        'correction','priority','replan')
DELAYED = {'github','brainstorm','profile','marketing'}


def scoped_read(row):
    """A limited read is never promoted to ready, even when expected."""
    details = row.get('detail') or {}
    if row['status']!='limited':
        return False
    return {
        'profile': details.get('catalog')=='limited',
        'marketing': details.get('catalog')=='unconfigured',
        'github': details.get('catalog')=='limited' and details.get('watch')=='observed_current',
        'brainstorm': details.get('briefs')=='reviewed' and bool(row['count'])
    }.get(row['role'], False)


def projected(inputs, outputs, prices=None):
    # This is a byte-based planning assumption for controlled responses only.
    tokens = [math.ceil(n/4) for n in (inputs, outputs)]
    usd = None
    if prices is not None:
        if len(prices)!=2 or not all(math.isfinite(v) and 0<=v<=1e6 for v in prices):
            raise ValueError('Provide two finite nonnegative rates per million tokens')
        usd = round(sum(n*p for n,p in zip(tokens,prices))/1e6, 8)
    return dict(input_bytes=inputs, output_bytes=outputs, input_tokens=tokens[0], output_tokens=tokens[1],
                prices=prices, estimated_usd=usd, bytes_per_token=4)


def percentile(values):
    return sorted(values)[max(0,math.ceil(len(values)*.95)-1)] if values else None


def verdict(ok, failed=False):
    return 'fail' if failed else ('pass' if ok else 'pending')


class Book:
    def __init__(self, roles, bounds, limits):
        self.roles, self.starts, self.limits = roles, bounds[:-1], limits
        self.latest = {}
        self.records = {}
        self.proofs = set()
        self.faults = Counter()
        self.samples = []
        self.cells = {r:{w:Counter() for w in self.starts} for r in roles}
        self.previous = None
        self.deadlines = set()
        self.first = {}

    def turn(self, t, data, window):
        w = int(window)
        values = [data[k] for k in ('cpu_seconds','peak_bytes','db_bytes','db_probe_ms','worker_ms',
                                     'fixture_calls','prompt_bytes','answer_bytes')]
        if not all(type(x) in (int,float) and math.isfinite(x) and x>=0 for x in values):
            raise ValueError('Invalid resource measurement')
        cpu, memory, size, latency, duration, calls, inputs, outputs = values
        last = self.previous
        if last and any(a<b for a,b in zip((cpu,memory,calls,inputs,outputs),last[1:])):
            self.faults['resource counter regressed']+=1
        if size<=0 or memory<=0 or (calls and (not inputs or not outputs)):
            self.faults['incomplete resource measurement']+=1
        if last and calls>last[3] and (inputs==last[4] or outputs==last[5]):
            self.faults['unmetered fixture call']+=1
        utilization = round(100*(cpu-last[1])/(t-last[0]),2) if last and t>last[0] else None
        self.previous = (t,cpu,memory,calls,inputs,outputs)
        self.samples.append(dict(t=t,cpu=cpu,percent=utilization,peak=memory,db=size,
                                 probe=latency,worker=duration,calls=calls))
        for row in data['primary']:
            role, ident = row['role'], row['receipt']
            if row['owner']!=1 or role=='ob1' or role not in self.roles or ident in self.records or ident in self.proofs:
                raise ValueError('Wrong inspection identity')
            cell = self.cells[role][w]
            cell['observed']+=1
            if row['status']=='ready':
                cell['ready']+=1
            elif w==0 and scoped_read(row):
                cell['scoped']+=1
            if row['status']=='unavailable' or not re.fullmatch('[a-f0-9]{64}',row['source'] or ''):
                self.faults['missing source proof '+role]+=1
            if not 0<=row['attempt']-row['due']<=self.limits['oldest_due_s']:
                self.deadlines.add(role)
            receipt = dict(id=ident, time=t, role=role, window=w, status=row['status'], count=row['count'],
                           ack=None, assessment=None, checked=row['checked'], delay=row['attempt']-row['due'])
            self.records[ident] = self.latest[role] = receipt
            self.first.setdefault(role,receipt)

    def assessment(self, t, window, e):
        # Invoked only after the native receipt, lane, offered history and participant checks.
        ident = e['assessment']
        if ident in self.proofs or ident in self.records or type(ident) is not int or ident<=0:
            self.faults['duplicate assessment']+=1
            return
        self.proofs.add(ident)
        cell = self.cells['ob1'][int(window)]
        cell['observed']+=1
        cell['ready']+=1
        count = 0
        for role, ids in (e['read'] or {}).items():
            for key in ids:
                record = self.records.get(key)
                if not record or record['role']!=role or record['ack'] is not None:
                    self.faults['invalid receipt link']+=1
                    continue
                record.update(ack=t,assessment=ident)
                self.cells[role][record['window']]['accepted']+=1
                count+=1
        cell['accepted']+=count
        self.latest['ob1'] = dict(id=ident,time=t,status='verified',count=count,run=e['id'],assessment=ident)
        self.first.setdefault('ob1', self.latest['ob1'])

    def resources(self):
        if not self.samples:
            return {}
        _, cpu, peak, calls, inputs, outputs = self.previous
        def by(key):
            return [x[key] for x in self.samples if x[key] is not None]
        times = by('worker')
        step = max(1,math.ceil(len(times)/120))
        graph = self.samples[::step]
        if graph[-1]!=self.samples[-1]:
            graph.append(self.samples[-1])
        return dict(cpu_seconds=round(cpu,4), cpu_p95_pct=percentile(by('percent')), peak_bytes=peak,
                    db_peak_bytes=max(by('db')), db_p95_ms=percentile(by('probe')), db_max_ms=max(by('probe')),
                    worker_median_ms=median(times), worker_p95_ms=percentile(times), worker_max_ms=max(times),
                    calls=calls, budget=self.limits['owner_calls'], external_calls=0, spent_usd=0,
                    projection=projected(inputs,outputs), series=graph)

    def finish(self, elapsed, final, gaps, cases, faults, verified):
        faults.update(self.faults)
        cards = {}
        for r, spec in self.roles.items():
            cells = self.cells[r]
            original = self.first.get(r)
            latest = self.latest.get(r)
            is_ob1 = r=='ob1'
            attempts = sum(c['observed'] for c in cells.values())
            accepted = sum(c['accepted'] for c in cells.values())
            ready = sum(c['ready'] for c in cells.values())
            window_states = []
            missing = False
            for start, stop in zip(self.starts, (*self.starts[1:],24)):
                c = cells[start]
                closed = elapsed>=stop*3600 or final
                complete = bool(c['ready'])
                expected = r in DELAYED and start==0 and bool(c['scoped'])
                # Credit acknowledgments to the observation window, including boundary crossings.
                handoff = (c['accepted']>0 if is_ob1 else c['accepted']==c['observed'])
                if closed and (not (complete or expected) or (not handoff and (is_ob1 or final))):
                    state = 'failed'
                    faults[f'window {start}h {r}']+=1
                    missing = True
                elif not c['observed']:
                    state = 'pending'
                elif not handoff:
                    state = 'awaiting'
                elif complete:
                    state = 'verified' if closed else 'observed'
                elif expected:
                    state = 'scoped'
                else:
                    state = 'limited'
                window_states.append(dict(start=start,end=stop,state=state,closed=closed,
                                          reads=c['observed'],ready=c['ready'],ack=c['accepted']))
            fixture = spec['matched_test'][:-4]
            matched = [x for x in cases if x['case']==fixture]
            invalid = any(x['rc']!=0 or not x['lines'] for x in matched) or bool(faults.get('scenario '+fixture))
            due = self.limits['first_ob1_s']
            opening = (len(verified)==28 if is_ob1 else bool(original and original['id'] in verified))
            late = gaps[r]>self.limits['attempt_gap_s'] or r in self.deadlines
            badproof = (any(faults.get(k) for k in ('duplicate assessment','unverified OB1 assessment',
                        'invalid or repeated handoff','invalid receipt link','unverified App Suggestions plan'))
                        if is_ob1 else bool(faults.get('missing source proof '+r)))
            checks = {
                'Primary participation':verdict(attempts,final and not attempts),
                'Native evidence':verdict(attempts,badproof),
                'Opening handoff':verdict(opening,not opening and (final or elapsed>due)),
                'Complete observation':verdict(ready,final and not ready),
                'Matched behavior':verdict(matched,invalid or (final and not matched)),
                'Every window covered':verdict(final,missing),
                'Timely reviews':verdict(final,late),
                'All receipts reconciled':verdict(final,final and (bool(faults.get('unread handoffs')) if is_ob1
                                                             else accepted!=attempts)),
                'Unbroken day':verdict(final and elapsed>=86400, bool(faults.get('lost heartbeat') or faults.get('aborted'))),
                'Shared safeguards':verdict(final,False),
            }
            cards[r] = dict(role=r, group=spec['group'], source=spec['source'], scenario=spec['matched_test'],
                            expected=spec['expected'], checks=checks, windows=window_states, reads=attempts, ready=ready,
                            accepted=accepted, gap=gaps[r], latest=latest, original=original,
                            case_ids=[x['index'] for x in matched])
        for card in cards.values():
            checks = card['checks']
            checks['Shared safeguards'] = verdict(final, final and bool(faults))
            card['earned'] = sum(x=='pass' for x in checks.values())
            card['failed'] = sum(x=='fail' for x in checks.values())
        return cards
