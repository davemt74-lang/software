"""Private issuer outage and recovery. Both HTTP hosts, real worker and guest bytes.
Run python3 -B tests/vp3-issuer-readiness.py ../stoneward in the VP3 checkout.
Only test wrappers are withdrawn. Neither project's worker files are modified.
"""
from contextlib import contextmanager
import hashlib
import json
import os
from pathlib import Path
import runpy
import shlex
import shutil
import sqlite3
import subprocess
import sys
import tempfile
from unittest.mock import patch

VP3 = Path(__file__).resolve().parents[1]
STORE = Path(sys.argv[1]).resolve()
sf = runpy.run_path(str(STORE/'tests/vp3-builder-move.py'))
NODE = shutil.which('node')
assert NODE


@contextmanager
def start(brand):
    if brand == 'stoneward':
        with sf['fixture']['serve'](seconds=2) as (_, base):
            client = sf['admin'](base)
            yield base,client,sf['fixture']['API'],{'X-VP3-Builder':client.csrf}
        return
    # This isolated fixture normally sets the child executable to its own
    # process.execPath. Point only that disposable process at the test wrapper.
    program = """
        import {startVp3BuilderFixture} from './tests/vp3-builder-fixture.mjs';
        process.execPath=process.env.VP3_BUILDER_NODE;
        const f=await startVp3BuilderFixture(2);
        try {
            console.log(JSON.stringify([f.base,f.headers,f.endpoint]));
            for await(const _ of process.stdin)break;
        } finally { f.close() }
    """
    with subprocess.Popen([NODE,'--input-type=module','-e',program],cwd=VP3,
                          stdin=subprocess.PIPE,stdout=subprocess.PIPE,text=True) as proc:
        try:
            base,headers,endpoint=json.loads(proc.stdout.readline())
            yield base,sf['stream']['Client'](base),endpoint.lstrip('/')+'&op=',headers
        finally:
            proc.stdin.close()


@contextmanager
def offline(path):
    hidden=path.with_suffix('.withdrawn')
    path.rename(hidden)
    try:
        yield
    finally:
        hidden.rename(path)


def exercise(brand,root):
    register,node,worker = root/'register',root/'node',root/'dispatch.mjs'
    node.write_text('#!/bin/sh\nexec '+shlex.quote(NODE)+' "$@"\n')
    node.chmod(0o700)
    worker.write_text('import '+json.dumps((VP3/'tools/vp3m/dispatch.mjs').as_uri())+'\n')
    env=dict(VP3_DISPATCH_STORAGE=str(register),VP3_DISPATCH_MODE='private-test',
             VP3_DISPATCH_ORIGIN='http://127.0.0.1',VP3_DISPATCH_SITE='test-'+brand,
             VP3_DISPATCH_SELLERS='vp3:11,stoneward:1',VP3_DISPATCH_MAKERS='vp3:11,stoneward:1',
             VP3_BUILDER_WORKER=str(VP3/'tools/vp3m/build-edition.mjs'),
             VP3_BUILDER_NODE=str(node),VP3_DISPATCH_WORKER=str(worker),VP3_DISPATCH_CENTS='999')
    with patch.dict(os.environ,env),start(brand) as (base,c,endpoint,headers):
        def api(op,body=None,status=200):
            code,h,raw=c.get(endpoint+op,{'Content-Type':'application/json',**headers},
                             'POST' if body is not None else 'GET',
                             json.dumps(body).encode() if body is not None else None)
            assert code==status,(brand,op,status,code,raw[:135])
            assert 'no-store' in h['Cache-Control'] and str(root).encode() not in raw
            return json.loads(raw)

        def update(op,**data):
            return api(op,dict(id=draft['id'],rev=draft['rev'],**data))['draft']

        ref=next(m['id'] for m in api('library')['items'] if m['eligible'])
        draft=api('create',dict(title='Readiness',kind='single',request='1'*32))['draft']
        draft=update('import',ref=ref,name='Synthetic silence')
        sid=draft['tracks'][0]['source']
        draft=update('prepare',source=sid)
        draft=update('build',rights=True,approved={sid:draft['files'][sid]['preview']['digest']})
        draft=update('freeze',digest=draft['candidate']['digest'],confirm=True)
        row=draft['editions'][0]
        ids=dict(id=draft['id'],edition=row['edition'])
        reserve=dict(**ids,action='reserve',request='2'*32,lines=[dict(kind='digital',recipient='gift',quantity=1)])
        stock=dict(**ids,action='create',request='3'*32,kind='qr',quantity=4,approved=True)

        def desk(ready):
            d=api('dispatch',ids)
            assert d['test'] and d['productionSales'] is False
            assert d['fulfillmentReady'] is ready and d['sell'] is ready and d['manufacture'] is ready
            if ready:
                assert d['profile'] in ('VP3M 1.0','VP3M 1.1')
            else:
                assert d['profile'] is None
            return d['offer']

        def ledger(orders=0,paid=0,issued=0,route=0):
            with sqlite3.connect(register/'dispatch-test.sqlite') as db:
                def count(table):
                    return db.execute('SELECT count(*) FROM '+table).fetchone()[0]
                for table in ['test_orders','test_positions','units']:
                    assert count(table)==orders,table
                assert count('production_runs')==0
                assert count('test_orders WHERE settled IS NOT NULL')==count('test_events')==paid
                assert count('guest_routes')==route
                assert count('deliveries')==count('units WHERE listener IS NOT NULL')==issued
                assert count("dispatch_events WHERE event='issued'")==issued
                assert count('file_ids')==orders
                return db.execute('SELECT id,store,edition FROM units').fetchall()

        offer=desk(True)
        archive=register/'offers'/row['edition']
        assert hashlib.sha256(archive.read_bytes()).hexdigest()==row['inventory']['dispatch.private']
        for failure in [worker,node]:
            with offline(failure):
                assert desk(False)==offer
                api('orders',reserve,503)
                api('production',stock,503)
                ledger()
        assert desk(True)==offer
        print('PASS',brand,'missing worker and missing runtime blocked reservation and stock before any unit',flush=True)

        order=api('orders',reserve)['order']
        gift=order['units'][0]
        key=ledger(1)
        assert key[0][0]==gift['id'] and gift['recipient']=='gift'
        guest=root/'guest.json'
        sf['open_gift'](base,gift['id'],guest,gift['setup'].split('#')[1],preflight=True)
        get=dict(**ids,action='get',order=order['id'])
        settle=dict(**ids,action='simulate',order=order['id'],event='4'*32,result='cleared')
        for failure in [node,worker]:
            with offline(failure):
                assert desk(False)==offer
                api('orders',settle,503)
                assert api('orders',get)['order']['status']=='reserved'
                assert ledger(1,route=1)==key
        assert api('orders',reserve)['order']['id']==order['id']
        paid=api('orders',settle)['order']
        assert paid['settled'] and paid['id']==order['id'] and paid['units'][0]['id']==gift['id']
        assert api('orders',settle)['order']==paid
        assert ledger(1,1,route=1)==key
        print('PASS',brand,'outage after recipient verification blocked payment, restored exact reservation settled once',flush=True)

        digest=sf['open_gift'](base,gift['id'],guest,paid['units'][0]['code'])
        with offline(worker):
            assert desk(False)==offer
            assert api('orders',settle)['order']['units'][0]['state']=='claimed'
            assert ledger(1,1,1,1)==key
        assert desk(True)==offer
        assert sf['open_gift'](base,gift['id'],guest)==digest
        assert ledger(1,1,1,1)==key
        assert hashlib.sha256(archive.read_bytes()).hexdigest()==row['inventory']['dispatch.private']
        print('PASS',brand,'one order, grant, issuance and settlement, verified personal redelivery with same bytes',flush=True)


if __name__=='__main__':
    for store in ('vp3','stoneward'):
        with tempfile.TemporaryDirectory() as tmp:
            exercise(store,Path(tmp))
