"""Run both reader origins and isolated control surfaces with synthetic --edition fixtures."""
from pathlib import Path
import os,sys,runpy
from playwright.sync_api import sync_playwright,expect
ROOT=Path(__file__).resolve().parents[1]
site=runpy.run_path(str(ROOT/'tests/vp3-music-offline.py'))['site']
peer=Path(sys.argv[1]).resolve()
data=Path(sys.argv[2]).resolve()
phrase='Temporary QA passphrase'
def exercise(browser,engine,repo,source,mobile):
    with site(repo) as (base,server):
        ctx=browser.new_context(**(mobile if engine=='webkit' else {'viewport':{'width':1320,'height':850}}))
        p=ctx.new_page()
        errors=[]
        p.on('pageerror',lambda e:errors.append(str(e)))
        p.on('console',lambda m:print(m.text[:170]) if m.type=='error' else None)
        p.set_default_timeout(12000)
        p.goto(base+'/vp3-player.php')
        def open_album():
            p.set_input_files('#file',source/'media.vp3')
            expect(p.locator('#restore')).to_be_visible(timeout=15000)
            p.set_input_files('#backup',source/'backup.vp3b')
            p.locator('#secret').evaluate('(el,v)=>{el.value=v;el.dispatchEvent(new Event("input"))}',(source/'secret').read_text().strip())
            p.set_input_files('#proof',[source/'root',source/'snapshot.vp3t'])
            p.check('#remember')
            for field in ['#phrase','#confirm-phrase']: p.fill(field,phrase)
            p.click('#open')
            expect(p.locator('#verification')).to_contain_text('Saved access',timeout=35000)
        open_album()
        p.click('#devices summary')
        expect(p.locator('#reader-capability')).to_contain_text('VP3M 1.1')
        assert p.locator('#control-client iframe').count()==0
        p.click('#allow-control')
        expect(p.locator('#control-note')).to_contain_text('Controls active',timeout=10500)
        control=p.frame_locator('#control-client iframe')
        expect(control.locator('output')).to_have_text('Paused')
        assert control.locator('body').evaluate('()=>self.origin==="null"')
        assert not any(s in control.locator('body').inner_text() for s in ['Signal Field','Rising Signal','Stillness'])
        assert p.evaluate('document.documentElement.scrollWidth<=innerWidth+1')
        control.locator('button[value=next]').click()
        expect(p.locator('#now')).to_contain_text('Stillness')
        control.locator('button[value=previous]').click()
        expect(p.locator('#now')).to_contain_text('Rising Signal')
        p.click('#play')
        expect(p.locator('#output')).to_have_text('Playing',timeout=16000)
        control.locator('button[value=pause]').click()
        expect(p.locator('#output')).to_have_text('Paused')
        control.locator('button[value=play]').click()
        expect(p.locator('#output')).to_have_text('Playing')
        p.click('#end-control')
        expect(p.locator('#output')).to_have_text('Playing')
        assert p.locator('#control-client iframe').count()==0
        p.click('#allow-control')
        expect(p.locator('#control-note')).to_contain_text('Controls active')
        p.evaluate("navigator.mediaDevices.dispatchEvent(new Event('devicechange'))")
        expect(p.locator('#output-warning')).to_be_visible()
        expect(p.locator('#output')).to_have_text('Paused')
        assert p.locator('#control-client iframe').count()==0
        p.click('#play')
        expect(p.locator('#output')).to_have_text('Paused')
        p.click('#output-confirm')
        p.click('#play')
        expect(p.locator('#output')).to_have_text('Playing')
        p.click('#close')
        print('PASS',repo.name,engine,'isolated SDK client, album-only transport, disconnect, output-loss interlock',flush=True)
        # Fail the second database deliberately after the local library has committed.
        # IndexedDB is real. The fault exists only on this test page until reload.
        p.evaluate("""()=>{
          const tx=IDBDatabase.prototype.transaction
          IDBDatabase.prototype.transaction=function(names,mode,...rest){
              if(this.name==='vp3-reader-local-v1' && mode==='readwrite')throw Error('simulated shutdown')
              return tx.call(this,names,mode,...rest)
          }
        }""")
        p.on('dialog',lambda dial:dial.accept('RESET'))
        p.click('#privacy summary')
        p.click('#reset-music')
        expect(p.locator('#notice')).to_contain_text('Reset incomplete')
        p.reload()
        expect(p.locator('#reset-alert')).to_be_visible()
        expect(p.locator('#library-open')).to_be_disabled()
        assert await_blocked(p)
        # WebKit's network toggle can also disable local blob reads. Kill the server on both.
        server.terminate()
        server.wait(timeout=5)
        if engine=='chromium': ctx.set_offline(True)
        p.click('#reset-music')
        expect(p.locator('#notice')).to_contain_text('Music storage reset')
        expect(p.locator('#reset-alert')).to_be_hidden()
        p.click('#library-open')
        p.fill('#unlock-phrase',phrase)
        p.click('#unlock-library')
        expect(p.locator('#library-status')).to_contain_text('No saved copies',timeout=16000)
        p.click('#lock-library')
        # Original backup remains independent and can restore without enrollment.
        open_album()
        p.click('#play')
        expect(p.locator('#output')).to_have_text('Playing')
        p.click('#close')
        assert not errors,errors
        ctx.close()
        print('PASS',repo.name,engine,'interrupted reset, restart, quarantined profile, local recheck and offline restore',flush=True)

def await_blocked(p):
    return p.evaluate("""async()=>{
        const lib=await import('/assets/vp3-player/library.mjs')
        try{await lib.enter('An unrelated second user');return false}
        catch(error){return error.message==='reset_interrupted'}
    }""")
with sync_playwright() as pw:
    mobile={k:v for k,v in pw.devices['iPhone 11'].items() if k!='default_browser_type'}
    for engine in ['chromium','webkit']:
        opts={'executable_path':os.environ['CHROMIUM_EXECUTABLE']} if engine=='chromium' else {}
        with getattr(pw,engine).launch(**opts) as browser:
            for repo,brand in [(ROOT,'Stoneward'),(peer,'VP3')]:
                exercise(browser,engine,repo,data/brand,mobile)
