"""Loopback-only observer and self-contained offline report."""
import argparse
import json
import os
import runpy
import threading
import time
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path

DIR = Path(__file__).resolve().parent
TRIAL = runpy.run_path(str(DIR.parent/'autonomous-trial-v7.py'))
from phase7.watch import read_pulse, OK
from phase7.score import projected


def snapshot(root, prices=None):
    cfg = json.loads((root/'trial.json').read_bytes())
    final = cfg['mode']=='day' and json.loads((root/'latest.json').read_bytes())['kind']=='end'
    raw = TRIAL['review'](root, live=not final)
    p = raw['pulse']
    status, seen = read_pulse(root/'pulse.json', p['run'])
    if seen and (seen['sequence']<p['sequence'] or (seen['sequence']==p['sequence'] and seen!=p)):
        status = 'pulse mismatch'
    # Never export raw jobs, customer context, prompts, inputs, logs or filesystem paths.
    clean = {k:raw[k] for k in ('state','mode','tree','revision','seconds','turns','opening_ack',
        'through','assessment_count','app_suggestion_plans','resources','cards','faults','expected_cases',
        'oldest_heartbeat_gap','last_digest','cold','load_limits')}
    clean.update(run=p['run'], heartbeat=p['heartbeat'], monitor=status, healthy=status in OK,
                 started=p['started'], unread=len(raw['unread']), platform=cfg['preflight']['host']['database'])
    if status not in OK:
        clean['faults']['monitor '+status]+=1
    clean['scenarios'] = [{k:item[k] for k in ('index','case','rc','ms','lines','sha256')}
                           for item in raw['scenarios']]
    if clean['resources']:
        project = clean['resources']['projection']
        clean['resources']['projection'] = projected(project['input_bytes'],project['output_bytes'],prices)
    return clean


def page(data, live=False):
    # JSON lives in a non-executable script tag. Escape its HTML terminator as well.
    embedded = json.dumps(data,ensure_ascii=True,allow_nan=False).replace('<',r'\u003c').replace('&',r'\u0026')
    return (DIR/'dashboard.html').read_text().replace('@@LIVE@@', 'true' if live else 'false').replace(
        '@@SUMMARY@@', embedded).encode()


def export(root, target, prices=None, audit=None):
    target = target.resolve()
    if root.resolve() in target.parents or DIR.parents[1] in target.parents:
        raise ValueError('Keep exports separate from the evidence and checkout')
    data = snapshot(root, prices)
    if audit:
        result = json.loads(audit.read_bytes())
        checks=result['features']
        if (len(checks)!=6 or not all(len(group)==10 and all(isinstance(x,bool) for x in group.values())
                                      for group in checks.values())):
            raise ValueError('Unexpected feature audit')
        if result['run']!=data['run'] or result['digest']!=data['last_digest'] or result['tree']!=data['tree']:
            raise ValueError('Audit is from another recording')
        data['audit'] = result['features']
    with target.open('xb') as stream:
        stream.write(page(data))


def server(root, port=0, prices=None):
    gate = threading.Lock()
    cache = {}
    def current():
        with gate:
            if time.monotonic() >= cache.get('expires',0):
                cache.update(data=snapshot(root,prices), expires=time.monotonic()+4)
            return cache['data']

    class Handler(BaseHTTPRequestHandler):
        def do_GET(self):
            if self.headers.get('Host')!='127.0.0.1:'+str(self.server.server_port):
                self.send_error(403)
                return
            if self.path not in ('/','/api/status'):
                self.send_error(404)
                return
            api = self.path!='/'
            try:
                data = current()
                content = json.dumps(data,allow_nan=False).encode() if api else page(data,True)
            except Exception:
                self.send_error(503,'Evidence unavailable or invalid')
                return
            self.send_response(200)
            self.send_header('Content-Type',('application/json' if api else 'text/html')+'; charset=utf-8')
            self.send_header('Content-Length',str(len(content)))
            self.send_header('Cache-Control','no-store')
            self.send_header('X-Content-Type-Options','nosniff')
            self.send_header('Content-Security-Policy',"default-src 'none'; style-src 'unsafe-inline'; script-src 'unsafe-inline'; connect-src 'self'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'")
            self.end_headers()
            self.wfile.write(content)

        def log_message(self, *args):
            pass
    return ThreadingHTTPServer(('127.0.0.1',port), Handler)


if __name__=='__main__':
    parser=argparse.ArgumentParser(description=__doc__)
    parser.add_argument('directory',type=Path)
    parser.add_argument('--export',type=Path)
    parser.add_argument('--audit',type=Path)
    parser.add_argument('--port',type=int,default=0)
    parser.add_argument('--rates',type=float,nargs=2,metavar=('INPUT','OUTPUT'))
    opts=parser.parse_args()
    os.umask(0o077)
    if opts.export:
        export(opts.directory,opts.export,opts.rates,opts.audit)
    else:
        with server(opts.directory,opts.port,opts.rates) as app:
            print('http://127.0.0.1:'+str(app.server_port)+'/',flush=True)
            app.serve_forever()
