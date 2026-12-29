"""Read a small synthetic Phase 2 fixture offline in Chromium and WebKit.

Run with --input /path/to/fixture containing media.vp3, snapshot.vp3t,
backup.vp3b, root and secret. Only public code is served on loopback. The
test-only root and owner kit are supplied locally after disconnecting.
"""
import argparse
from contextlib import contextmanager
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
import os
from pathlib import Path
import re
import threading

from playwright.sync_api import sync_playwright

PROJECT = Path(__file__).resolve().parents[1]


@contextmanager
def server(project):
    modules = {f'/assets/vp3m/{p.name}': p.read_bytes() for p in (project / 'assets/vp3m').glob('*.mjs')}

    class Handler(BaseHTTPRequestHandler):
        def log_message(self, *args):
            pass

        def do_GET(self):
            if self.path == '/':
                data = b'<!doctype html><title>VP3M local comparison</title><input type="file" multiple>'
                mime = 'text/html'
            elif self.path in modules:
                data = modules[self.path]
                mime = 'text/javascript'
            else:
                self.send_error(404)
                return
            self.send_response(200)
            self.send_header('Content-Type', mime)
            self.send_header('Content-Length', str(len(data)))
            self.send_header('Cache-Control', 'no-store')
            self.end_headers()
            self.wfile.write(data)

    with ThreadingHTTPServer(('127.0.0.1', 0), Handler) as http:
        worker = threading.Thread(target=http.serve_forever, daemon=True)
        worker.start()
        try:
            yield f'http://127.0.0.1:{http.server_port}/'
        finally:
            http.shutdown()
            worker.join()


PROBE = """async () => {
    window.readAlbum = (await import('/assets/vp3m/reader.mjs')).readAlbum;
    window.newDeviceKey = (await import('/assets/vp3m/owner.mjs')).newDeviceKey;
    const available = {};
    for (const [name, operations] of [['Ed25519', ['sign', 'verify']], ['X25519', ['deriveBits']]]) {
        try {
            await crypto.subtle.generateKey(name, false, operations);
            available[name] = true;
        } catch (err) { available[name] = err.name; }
    }
    return available;
}"""

COMPARE = """async () => {
    const [file, root, snapshot, backup, secret] = document.querySelector('input').files;
    const bytes = async value => new Uint8Array(await value.arrayBuffer());
    const options = {root: await bytes(root), snapshot: await bytes(snapshot),
                     backup: await bytes(backup), secret: await secret.text()};
    const installation = {player:crypto.getRandomValues(new Uint8Array(16)), key:await newDeviceKey()};
    const good = await readAlbum(file, {...options,device:installation});
    if (good.info.status !== 'usable') return {status: good.info.status, damaged: good.info.damaged};
    const {unit, order, rights} = good.info;
    const media = await bytes(file);
    const view = new DataView(media.buffer);
    const first = 112 + view.getUint32(12);
    const factory = view.getUint32(20);
    const badKey = (options.secret[0] === 'A' ? 'B' : 'A') + options.secret.slice(1);
    const locked = await readAlbum(file, {...options, secret: badKey});
    const original = await readAlbum(file.slice(0, factory), options);
    const corrupt = async offset => {
        media[offset] ^= 1;
        const damaged = await readAlbum(new Blob([media]), options);
        media[offset] ^= 1;
        return damaged;
    };
    const badSeal = await corrupt(first - 1);
    const broken = await corrupt(first);
    let checked = 0;
    for (const occurrence of order) {
        const data = await good.audioFrom(occurrence, 0).next();
        if (!data.done && data.value.data.length > 0 && data.value.data[0] === 255) checked++;
    }
    const local = {root:options.root, snapshot:options.snapshot, device:{...installation,...good.local}};
    const saved = await new Promise((resolve,reject)=>{
        const request=indexedDB.open('local-test',1);
        request.onupgradeneeded=()=>request.result.createObjectStore('grants');
        request.onerror=()=>reject(request.error);
        request.onsuccess=()=>{
            const db=request.result;
            const tx=db.transaction('grants','readwrite');
            tx.objectStore('grants').put(local,'album');
            tx.oncomplete=()=>{db.close();resolve(true)};
            tx.onabort=()=>reject(tx.error);
        };
    });
    const replay = await readAlbum(file, local);
    const swapped = await readAlbum(file, {...local,device:{...local.device,key:await newDeviceKey()}});
    if (!saved || swapped.info.status!=='locked') throw Error('grant copy');
    return {
        status: good.info.status, locked: locked.info.status, factory: original.info.status,
        badSeal: badSeal.info.status, localized: broken.info.status,
        oneBadAsset: broken.info.damaged?.length === 1,
        denied: !locked.audioFrom && !badSeal.audioFrom && !original.audioFrom,
        exact: replay.info.unit === unit && JSON.stringify(replay.info.order) === JSON.stringify(order),
        streams: checked > 0 && checked === order.length && new Set(order).size === order.length,
        rights,
    };
}"""


def verify(browser, base, files):
    context = browser.new_context(service_workers='block')
    requests = []
    errors = []
    context.route(re.compile('^https?://'), lambda route: route.continue_()
                  if route.request.url.startswith(base) else route.abort())
    page = context.new_page()
    page.on('pageerror', lambda error: errors.append(str(error)))
    page.goto(base)
    capabilities = page.evaluate(PROBE)
    engine = browser.browser_type.name
    print(engine, capabilities, flush=True)
    # WebKit's offline emulation also blocks File.arrayBuffer(). Block all
    # network requests on both engines and disconnect Chromium as well.
    context.route('**/*', lambda route: route.abort('internetdisconnected'))
    if engine == 'chromium':
        context.set_offline(True)
    context.on('request', lambda request: requests.append(request.url))
    page.locator('input').set_input_files(files)
    outcome = page.evaluate(COMPARE)
    assert outcome.get('status')=='usable', (engine, outcome)
    # A new page loads the retained reader code, never the backup or secret.
    assert not requests and not errors, (requests, errors)
    if engine == 'chromium':
        context.set_offline(False)
    context.unroute('**/*')
    second = page
    second.reload()
    second.evaluate(PROBE)
    requests.clear()
    context.route('**/*', lambda route: route.abort('internetdisconnected'))
    if engine == 'chromium':
        context.set_offline(True)
    second.locator('input').set_input_files(files[:1])
    cold = second.evaluate("""async () => {
        const local=await new Promise((resolve,reject)=>{
            setTimeout(()=>reject(Error('local storage deadline')),8000);
            const request=indexedDB.open('local-test',1);
            request.onblocked=()=>reject(Error('blocked storage'));
            request.onsuccess=()=>{
                let read;
                try {
                    const tx=request.result.transaction('grants');
                    tx.onabort=()=>reject(tx.error);
                    read=tx.objectStore('grants').get('album');
                } catch(e) { reject(e); return }
                read.onsuccess=()=>{
                    try { resolve(read.result) } catch(e) { reject(e) }
                };
                read.onerror=()=>reject(read.error);
            };
            request.onerror=()=>reject(request.error);
        });
        const opened=await readAlbum(document.querySelector('input').files[0],local);
        return opened.info.status==='usable' && !local.device.key.extractable && !local.secret && !local.backup;
    }""")
    assert cold, 'fresh page must reopen the sealed grant with no backup'
    context.close()
    assert not requests and not errors, (requests, errors)
    assert outcome == dict(status='usable', locked='locked', factory='claim_needed', badSeal='invalid',
                           localized='incomplete', oneBadAsset=True, denied=True, exact=True, streams=True,
                           rights=3), (engine, outcome)
    print('PASS', engine, 'disconnected VP3M reader, occurrence ranges, wrong key, factory, seal, damage and reopen')


def main():
    args = argparse.ArgumentParser(description=__doc__)
    args.add_argument('--input', type=Path, required=True)
    args.add_argument('--project', type=Path, default=PROJECT)
    source = args.parse_args()
    files = [source.input.resolve() / name for name in ('media.vp3', 'root', 'snapshot.vp3t', 'backup.vp3b', 'secret')]
    if files[0].stat().st_size > 16 * 1048576 + 65536:
        args.error('Use the installed reader test for fixtures over 16 MiB.')
    with server(source.project) as base, sync_playwright() as pw:
        for engine in ('chromium', 'webkit'):
            executable = os.getenv('CHROMIUM_EXECUTABLE') if engine == 'chromium' else None
            browser = getattr(pw, engine).launch(executable_path=executable)
            try:
                verify(browser, base, files)
            finally:
                browser.close()


if __name__ == '__main__':
    main()
