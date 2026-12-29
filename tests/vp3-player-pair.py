"""Paired web and standalone player. Real test editions and browser audio.
Run with the fixture directory containing media.vp3, backup.vp3b, root, snapshot.vp3t and secret.
"""
from contextlib import contextmanager
from pathlib import Path
import os
import socket
import subprocess
import sys
import tempfile
import time
from playwright.sync_api import sync_playwright, expect

ROOT=Path(__file__).resolve().parents[1]
PEER=Path(sys.argv[1]).resolve()
F=Path(sys.argv[2]).resolve()
shots=os.environ.get('VP3_SCREEN_CHECK')
phrase='Synthetic listening test only'
for path in [ROOT/'vp3-player.php',*(ROOT/'assets/vp3-player').glob('*'),*(ROOT/'assets/vp3m').glob('*.mjs')]:
    assert path.read_bytes()==(PEER/path.relative_to(ROOT)).read_bytes(),path.name

@contextmanager
def server(repo):
    with socket.socket() as sock:
        sock.bind(('127.0.0.1',0))
        port=sock.getsockname()[1]
    host=f'127.0.0.1:{port}'
    with subprocess.Popen(['php','-S',host,'-t',str(repo)],stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL) as proc:
        try:
            for _ in range(100):
                try:
                    with socket.create_connection(('127.0.0.1',port),.25): break
                except OSError: time.sleep(.05)
            yield 'http://'+host+'/vp3-player.php'
        finally:
            proc.terminate()

def open_local(page,store=False,bad=False,media=None):
    page.locator('#file').set_input_files(media or F/'media.vp3')
    expect(page.locator('#restore')).to_be_visible()
    page.locator('#backup').set_input_files(F/'backup.vp3b')
    page.locator('#secret').fill('a'*43 if bad else (F/'secret').read_text().strip())
    page.locator('#proof').set_input_files([F/'root',F/'snapshot.vp3t'])
    if store:
        page.check('#remember')
        page.fill('#phrase',phrase)
        page.fill('#confirm-phrase',phrase)
    page.click('#open')
    if bad:
        expect(page.locator('#notice')).to_contain_text('listener backup')
        expect(page.locator('#album')).to_be_hidden()
        return
    expect(page.locator('#album')).to_be_visible(timeout=45000)
    expect(page.locator('#title')).to_have_text('Signal Field')
    if not media:
        expect(page.locator('#verification')).to_contain_text('Saved access' if store else 'verified',timeout=45000)

def position(page,check):
    for _ in range(180):
        if check(float(page.input_value('#seek'))):return
        page.wait_for_timeout(60)
    raise AssertionError(page.input_value('#seek'))

def seek(page,seconds):
    page.locator('#seek').evaluate('''(el,n)=>{el.value=n;for(const type of ["input","change"])
        el.dispatchEvent(new Event(type,{bubbles:true}))}''',seconds)

def exercise(browser,engine,repo,temp,mobile):
    with server(repo) as url:
        label=repo.name+' '+engine
        args={'viewport':{'width':1360,'height':860}} if engine=='chromium' else mobile
        ctx=browser.new_context(**args,accept_downloads=True)
        page=ctx.new_page()
        errors=[]
        requests=[]
        def watch(page):
            page.set_default_timeout(15000)
            page.on('pageerror',lambda e:errors.append(str(e)))
            page.on('console',lambda c: print('console',c.text[:150]) if c.type=='error' else None)
        def shot(name):
            if shots:
                page.screenshot(path=str(Path(shots)/(repo.name+'-'+engine+'-'+name+'.png')))
            assert page.evaluate('document.documentElement.scrollWidth<=innerWidth+1')
        watch(page)
        print('START',label,flush=True)
        try:
            page.goto(url)
            expect(page.locator('#download')).to_be_visible()
            shot('home')
            with page.expect_download() as event: page.click('#download')
            saved=temp/('VP3-'+repo.name+'-'+engine+'.html')
            event.value.save_as(saved)
            page.route('http*://**',lambda r:(requests.append(r.request.url),r.abort()))
            page.set_input_files('#file',F/'factory.vp3')
            expect(page.locator('#notice')).to_contain_text('factory copy')
            open_local(page,bad=True)
            open_local(page,store=True)
            expect(page.locator('.track')).to_have_count(3)
            expect(page.locator('#art img')).to_be_visible()
            shot('queue')
            page.click('#play')
            expect(page.locator('#output')).to_have_text('Playing')
            position(page,lambda t:t>.05)
            page.locator('#tabs button').filter(has_text='Lyrics').click()
            expect(page.locator('.cue[aria-current]')).to_contain_text('First')
            page.locator('#tabs button').filter(has_text='Photos').click()
            expect(page.locator('figure img')).to_be_visible()
            page.locator('#tabs button').filter(has_text='Liner').click()
            expect(page.locator('#panel')).to_contain_text('Signal notes')
            page.locator('#tabs button').filter(has_text='Recording').click()
            expect(page.locator('#panel')).to_contain_text('declared')
            page.locator('#tabs button').filter(has_text='Credits').click()
            expect(page.locator('#panel')).to_contain_text('Recording and design')
            page.locator('#tabs button').filter(has_text='Music').click()
            page.locator('#seek').dispatch_event('pointerdown')
            page.locator('.track').nth(2).click()
            seek(page,174)
            assert float(page.input_value('#seek'))<8
            page.locator('#tabs button').filter(has_text='Lyrics').click()
            seek(page,86)
            expect(page.locator('#output')).to_have_text('Playing')
            expect(page.locator('.cue[aria-current]')).to_contain_text('Return · 86')
            expect(page.locator('#elapsed')).to_contain_text('1:2')
            page.click('#play')
            shot('lyrics')
            assert not requests,requests
            print('PASS',label,'factory, wrong listener, verified tabs, playhead, repeated recording and second cue sheet',flush=True)
            page.click('#close')
            page.click('#library-open')
            expect(page.locator('#library-list')).to_be_hidden()
            page.fill('#unlock-phrase',phrase)
            page.click('#unlock-library')
            page.locator('#library-list .main').click()
            expect(page.locator('#now')).to_contain_text('Reprise')
            expect(page.locator('#elapsed')).to_contain_text('1:2')
            page.click('#play')
            seek(page,300)
            expect(page.locator('#output')).to_have_text('Playing')
            expect(page.locator('#elapsed')).to_contain_text('5:0')
            page.click('#repeat')
            seek(page,311.85)
            expect(page.locator('.track').first).to_have_attribute('aria-current','true')
            page.click('#repeat')
            seek(page,311.85)
            position(page,lambda t:t<4)
            expect(page.locator('.track').first).to_have_attribute('aria-current','true')
            page.click('#close')
            # Another page's old, paused bookmark cannot take ownership
            # after a seek here, or re-register saved access after Forget.
            assert page.evaluate('''async()=>{
                const lib=await import('/assets/vp3-player/private-state.mjs')
                const id='eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee',player=new Uint8Array(16)
                const old=(await lib.recall(id)).epoch
                const record={device:{player},position:[0,1],writer:'old'}
                await lib.keep(id,record,old)
                await lib.bookmark(id,'0'.repeat(32),[2,86],'new',true)
                await lib.bookmark(id,'0'.repeat(32),[0,1],'old',false)
                return (await lib.recall(id)).saved.position[1]===86
            }''')
            # Return to the start screen after adding a simulated legacy
            # record. The legacy access control never unlocks a new library.
            page.click('#library-open')
            page.click('#lock-library')
            page.once('dialog',lambda dialog:dialog.accept())
            page.click('#erase')
            expect(page.locator('#notice')).to_contain_text('removed')
            assert page.evaluate('''async()=>{
                const lib=await import('/assets/vp3-player/private-state.mjs')
                try {await lib.keep('eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee',{writer:'old'},undefined);return false}
                catch {return !(await lib.recall('eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee')).saved}
            }''')
            page.set_input_files('#file',F/'media.vp3')
            expect(page.locator('#credentials')).to_be_visible()
            page.click('#close')
            damaged=temp/'damaged.vp3'
            raw=bytearray((F/'media.vp3').read_bytes())
            raw[3*1048576]^=1
            damaged.write_bytes(raw)
            open_local(page,media=damaged)
            expect(page.locator('#verification')).to_contain_text('Incomplete',timeout=30000)
            expect(page.locator('.track').first).to_be_disabled()
            expect(page.locator('.track').last).to_be_disabled()
            expect(page.locator('.track').nth(1)).to_be_enabled()
            expect(page.locator('#play')).to_be_disabled()
            page.click('#next')
            expect(page.locator('#now')).to_have_text('Stillness')
            page.click('#next')
            expect(page.locator('.track').nth(1)).to_have_attribute('aria-current','true')
            assert not requests and not errors,(requests,errors)
            print('PASS',label,'device resume, 300s seek, album/track repeat, forget and localized damage',flush=True)
            ctx.close()
            ctx=browser.new_context(**args)
            page=ctx.new_page()
            watch(page)
            page.route('http*://**',lambda r:(requests.append(r.request.url),r.abort()))
            page.goto(saved.as_uri())
            expect(page.locator('#offline-note')).to_contain_text('Offline player')
            open_local(page)
            page.click('#play')
            expect(page.locator('#output')).to_have_text('Playing')
            position(page,lambda t:t>.05)
            page.evaluate("window.dispatchEvent(new Event('pagehide'))")
            expect(page.locator('#album')).to_be_hidden()
            assert not page.locator('#title').inner_text()
            assert not requests and not errors,(requests,errors)
            print('PASS',label,'download, offline cold start, no network, pagehide cleanup',flush=True)
        except BaseException:
            print('FAIL',label,errors,requests,flush=True)
            if not page.is_closed(): print(page.locator('body').inner_text()[:600],flush=True)
            raise
        finally: ctx.close()

with tempfile.TemporaryDirectory() as temp, sync_playwright() as pw:
    mobile={k:v for k,v in pw.devices['iPhone 11'].items() if k!='default_browser_type'}
    for engine in ['chromium','webkit']:
        with getattr(pw,engine).launch(**({'executable_path':os.environ['CHROMIUM_EXECUTABLE']} if engine=='chromium' else {})) as browser:
            for repo in [ROOT,PEER]:
                exercise(browser,engine,repo,Path(temp),mobile)
