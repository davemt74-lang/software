"""Run with python3 tests/vp3-hardware-browser.py [other-checkout].

Only local browser fixtures and generated PCM are used. No physical claims.
"""
from contextlib import contextmanager
import json
import os
from pathlib import Path
import socket
import subprocess
import sys
import time
from playwright.sync_api import sync_playwright, expect

@contextmanager
def host(root):
    with socket.socket() as s:
        s.bind(('127.0.0.1', 0))
        port=s.getsockname()[1]
    with subprocess.Popen(['php','-S',f'127.0.0.1:{port}','-t',str(root)],
                          stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL) as php:
        try:
            for _ in range(100):
                try:
                    with socket.create_connection(('127.0.0.1',port),0.1): break
                except OSError: time.sleep(.04)
            yield f'http://127.0.0.1:{port}/vp3-hardware-check.php'
        finally:
            php.terminate()

def trial(pw,browser,engine,root):
    with host(root) as url:
        options={k:v for k,v in pw.devices['iPhone 11'].items() if k!='default_browser_type'} if engine=='webkit' else {'viewport':{'width':1280,'height':810}}
        with browser.new_context(**options) as ctx:
            page=ctx.new_page()
            page.set_default_timeout(6000)
            errors=[]
            ctx.on('weberror',lambda e:errors.append(str(e.error)))
            requests=[]
            ctx.on('request',lambda r:requests.append((r.method,r.url)))
            response=page.goto(url)
            assert response.status==200 and response.headers['cache-control'].startswith('private, no-store')
            assert 'microphone=()' in response.headers['permissions-policy']
            assert "connect-src 'none'" in response.headers['content-security-policy']
            assert ctx.request.post(url).status==405
            assert ctx.request.get(url).status==200
            expect(page.locator('#play')).to_be_enabled()
            def fits():
                assert page.evaluate('document.documentElement.scrollWidth <= innerWidth + 1')
            fits()
            def save(selector):
                with page.expect_download() as event:
                    page.click(selector)
                return json.loads(event.value.path().read_text())
            page.click('#play')
            expect(page.locator('#save-sound')).to_be_enabled(timeout=14000)
            measured=save('#save-sound')
            assert measured['reason']=='ended' and measured['firstSignalMs'] is not None, measured
            assert measured['audibleOutputVerified'] is False and measured['renderSeconds']>=5.95
            page.select_option('#duration','900')
            page.click('#play')
            page.click('#stop')
            assert save('#save-sound')['reason']=='stopped'
            page.select_option('#scope','physical')
            page.fill('#firmware','10.0.1')
            page.fill('#reader','1.0')
            for field in page.locator('#values input').all():
                key=field.get_attribute('id').split('-')[-1]
                field.fill('0' if key in ['gaps','resets','frames'] else '16')
            for item in page.locator('#observations input').all(): item.check()
            expect(page.locator('#decision')).to_have_text('Ready for independent review')
            report=save('#save')
            assert report['certified'] is False and report['resaleAllowed'] is False
            assert report['measurements']['elapsed']==16 and report['observed']['reset']
            page.select_option('#edition','1.1')
            expect(page.locator('#summary')).to_contain_text('Video editions require')
            expect(page.locator('#check-video')).to_be_visible()
            page.fill('#measure-elapsed','30')
            page.check('#check-isolation')
            page.select_option('#product','Stoneward')
            assert all(not field.input_value() for field in page.locator('#values input').all())
            assert not page.locator('#observations input:checked').count()
            page.select_option('#role','usb')
            expect(page.locator('#trial')).to_be_hidden()
            expect(page.locator('#policy')).to_contain_text('no player slot')
            page.select_option('#condition','opened')
            expect(page.locator('#stock-status')).to_contain_text('Quarantine')
            page.select_option('#role','desktop')
            page.evaluate("localStorage.setItem('unrelated','unchanged')")
            if engine=='chromium': page.set_viewport_size({'width':320,'height':700})
            fits()
            def click_step(p,message):
                p.click('#step')
                expect(p.locator('#state')).to_contain_text(message)
            click_step(page,'Empty lab')
            click_step(page,'Practice profile')
            stale=ctx.new_page()
            stale.goto(url)
            click_step(stale,'Practice profile')
            click_step(page,'Quarantine · reset pending')
            click_step(stale,'Quarantine · unknown')
            stale.close()
            page.reload()
            click_step(page,'Quarantine · reset pending')
            click_step(page,'Quarantine · proof pending')
            page.reload()
            click_step(page,'Quarantine · proof pending')
            click_step(page,'Empty lab verified')
            click_step(page,'Second test profile')
            assert page.evaluate("localStorage.getItem('unrelated')")=='unchanged'
            fits()
            # A leftover record blocks verification. Reopening cannot bypass it.
            click_step(page,'Quarantine · reset pending')
            click_step(page,'Quarantine · proof pending')
            page.evaluate('''() => new Promise((resolve,reject)=>{
                const open=indexedDB.open('vp3-hardware-rehearsal-v1')
                open.onsuccess=()=>{
                    const db=open.result
                    const tx=db.transaction('samples','readwrite')
                    tx.objectStore('samples').put('leftover','unknown')
                    tx.oncomplete=()=>{db.close();resolve()}
                    tx.onabort=()=>reject(Error('fixture'))
                }
            })''')
            click_step(page,'Quarantine · unknown')
            page.reload()
            click_step(page,'Quarantine · unknown')
            assert not errors,errors
            roots=url.rsplit('/',1)[0]
            assert all(method=='GET' and (request.split('#')[0]==url or request.startswith(roots+'/assets/vp3-hardware/'))
                       for method,request in requests),requests
            print('PASS',root.name,engine,measured,'mobile fit, isolation, stale tab, reset interruption, second profile',flush=True)

if __name__=='__main__':
    with sync_playwright() as runtime:
        for engine in ['chromium','webkit']:
            options={}
            if engine=='chromium' and os.getenv('CHROMIUM_EXECUTABLE'):
                options['executable_path']=os.environ['CHROMIUM_EXECUTABLE']
            with getattr(runtime,engine).launch(**options) as browser:
                for root in [Path(__file__).resolve().parents[1],*[Path(p).resolve() for p in sys.argv[1:]]]:
                    trial(runtime,browser,engine,root)
