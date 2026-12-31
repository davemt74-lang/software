"""Run with python3 -B software/tests/vp3-music-offline.py stoneward <fixture-directory>.

Use the small synthetic 0/ edition from vp3-player-fixture.mjs. The PHP origin
is stopped before opening a fresh Music tab. Mobile profiles are simulations.
"""
from contextlib import contextmanager
from pathlib import Path
import argparse
import os
import socket
import subprocess
import time

from playwright.sync_api import sync_playwright,expect

ROOT=Path(__file__).resolve().parents[1]
LAUNCH='/assets/vp3-player/music.php'
SW='/assets/vp3-player/music-worker.php'


@contextmanager
def site(folder):
    with socket.socket() as s:
        s.bind(('127.0.0.1',0))
        port=s.getsockname()[1]
    host='127.0.0.1:'+str(port)
    with subprocess.Popen(['php','-S',host,'-t',str(folder)],
                          stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL) as server:
        try:
            for _ in range(100):
                try:
                    with socket.create_connection(('127.0.0.1',port),.25): break
                except OSError: time.sleep(.05)
            else: raise RuntimeError('PHP server unavailable')
            yield 'http://'+host,server
        finally:
            if server.poll() is None: server.terminate()


def inventory(page):
    return page.evaluate('''async()=>{
        const names=(await caches.keys()).filter(n=>n.startsWith("vp3-music-reader-v1:"))
        if(names.length!==1) throw Error('Wrong music cache count')
        const cache=await caches.open(names[0])
        const records=[]
        for(const req of await cache.keys()){
            const url=new URL(req.url)
            if(url.origin!==location.origin || req.method!=="GET" || req.headers.has('Range'))
                throw Error("Unexpected entry")
            records.push(url.pathname+url.search)
        }
        return records.sort()
    }''')


def exercise(p,browser,engine,repository,fixture):
    mobile=p.devices['iPhone 11' if engine=='webkit' else 'Pixel 5']
    context=browser.new_context(**{k:v for k,v in mobile.items() if k!='default_browser_type'})
    issues=[]
    context.on('page',lambda tab:tab.on('pageerror',lambda e:issues.append(str(e))))
    def ready(page):
        expect(page.locator('html')).to_have_attribute('data-offline-ready','true',timeout=32000)
        assert page.evaluate('document.documentElement.scrollWidth<=innerWidth+1')
        assert page.evaluate('navigator.serviceWorker.controller.scriptURL')==base+SW
    with site(repository) as (base,server):
        page=context.new_page()
        page.goto(base+'/vp3-player.php')
        # Keep the installed host worker in place. Only Music may claim its
        # own scope, and both registrations must survive activation.
        host=['/phone-service-worker-v1.js','/phone-location.php'] if repository==ROOT else ['/service-worker.js','/']
        page.evaluate('''async ([url,scope])=>{
            const r=await navigator.serviceWorker.register(url,{scope})
            if(!r.active) await new Promise((ok,fail)=>{
                const task=r.installing||r.waiting
                const check=()=>{
                    if(task.state==="activated") ok()
                    else if(task.state==="redundant") fail(Error("host install failed"))
                }
                task.onstatechange=check
                check()
            })
        }''',host)
        page.goto(base+LAUNCH)
        ready(page)
        assert page.evaluate('document.documentElement.dataset.offlineLaunch')=='false'
        assert page.evaluate('''async path=>(await navigator.serviceWorker.getRegistration(path)).scope''',host[1])==base+host[1]
        expected=['/assets/vp3-player/'+f for f in
            ['music.php','music-icon.php','music-icon.php?size=512','player.css','music.webmanifest',
             'offline.mjs','app.mjs','control.mjs','devices.mjs','edition.mjs','extras.mjs','recovery.mjs','audio.mjs','library.mjs','fast-hash.mjs','private-state.mjs']]
        expected+=['/assets/vp3m-guest.mjs']
        expected+=['/assets/vp3m/'+f+'.mjs' for f in
            ['wire','trust','media','noble-edwards','owner','range-source','reader','corrections','recovery-trust','schema','stream-hash']]
        assert inventory(page)==sorted(expected)
        assert page.evaluate('''async()=>{
            const manifest=await (await fetch('music.webmanifest')).json()
            return new URL(manifest.start_url,location).href===location.href &&
                new URL(manifest.scope,location).href===new URL('./',location).href
        }''')
        page.close()
        page=context.new_page()
        page.goto(base+LAUNCH)
        ready(page)
        expect(page.locator('html')).to_have_attribute('data-cached-music','true')
        expect(page.locator('html')).to_have_attribute('data-offline-launch','false')
        # A mismatched static response in this origin must be discarded.
        assert page.evaluate('''async()=>{
            const cache=await caches.open((await caches.keys()).find(k=>k.startsWith("vp3-music-reader-v1:")))
            await cache.put('music-icon.php',new Response('broken'))
            const response=await fetch('music-icon.php',{cache:'no-store'})
            return (new Uint8Array(await response.arrayBuffer()))[0]===137 &&
                   (await cache.match('music-icon.php')).headers.get('Content-Type')==='image/png'
        }''')
        page.click('#offline-status')
        page.click('#offline-check')
        expect(page.locator('#offline-result')).to_contain_text('Site reachable')
        expect(page.locator('html')).to_have_attribute('data-offline-launch','false')
        page.close()
        context.clear_cookies()
        server.terminate()
        server.wait(timeout=5)
        # Playwright WebKit's network switch can suppress the service worker
        # itself. Both engines lose the server here, even with an active NIC.
        if engine=='chromium': context.set_offline(True)
        page=context.new_page()
        page.goto(base+LAUNCH)
        ready(page)
        expect(page.locator('html')).to_have_attribute('data-cached-music','true')
        if page.evaluate('navigator.onLine'):
            page.click('#offline-status')
            page.click('#offline-check')
            expect(page.locator('#offline-result')).to_contain_text('Site unreachable')
        expect(page.locator('html')).to_have_attribute('data-offline-launch','true')
        assert page.evaluate('''async()=>{
            for (const [path,options] of [
                ['music.php?unit=synthetic',{}],
                ['app.mjs',{headers:{Range:'bytes=0-5'}}],
                ['/vp3-claim.php?name=media.vp3',{}],
                ['music.php',{method:'POST'}]
            ]){
                try { await fetch(path,{...options,cache:'no-store'}); return false } catch {}
            }
            return true
        }''')
        page.set_input_files('#file',fixture/'media.vp3')
        expect(page.locator('#restore')).to_be_visible()
        page.set_input_files('#backup',fixture/'backup.vp3b')
        page.fill('#secret',(fixture/'secret').read_text().strip())
        page.set_input_files('#proof',[fixture/'root',fixture/'snapshot.vp3t'])
        page.click('#open')
        expect(page.locator('#title')).to_have_text('Signal Field',timeout=15000)
        page.click('#play')
        expect(page.locator('#elapsed')).to_have_text('0:02',timeout=15000)
        page.locator('#tabs button').filter(has_text='Photos').click()
        expect(page.locator('figure img')).to_be_visible()
        page.click('#close')
        assert inventory(page)==sorted(expected)
        assert not issues,issues
        print('PASS',repository.name,engine,'host worker preserved, static-only cache, cold launch with server stopped, private playback, art and URL isolation',flush=True)
    context.close()


if __name__=='__main__':
    parser=argparse.ArgumentParser()
    parser.add_argument('stoneward',type=Path)
    parser.add_argument('fixture',type=Path)
    parser.add_argument('--engine',choices=['chromium','webkit'])
    args=parser.parse_args()
    with sync_playwright() as p:
        for name in ([args.engine] if args.engine else ['chromium','webkit']):
            exe=os.getenv('CHROMIUM_EXECUTABLE') if name=='chromium' else None
            with getattr(p,name).launch(executable_path=exe) as browser:
                for repository in [ROOT,args.stoneward.resolve()]:
                    exercise(p,browser,name,repository,args.fixture.resolve())
