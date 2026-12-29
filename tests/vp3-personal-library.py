"""Phase 6. Run with paired checkouts and a disposable Phase 5 fixture folder.
No phone pairing, real claim, external service or physical drive is required.
The origin stops and a new tab opens with cookies gone and the source removed.
"""
from pathlib import Path
import argparse, os, runpy, shutil, tempfile, time
from playwright.sync_api import sync_playwright,expect

ROOT=Path(__file__).resolve().parents[1]
helpers=runpy.run_path(str(ROOT/'tests/vp3-music-offline.py'))
site=helpers['site']
LAUNCH=helpers['LAUNCH']
phrase='Private QA Library 26513'
guest='Another holder on the phone'
parser=argparse.ArgumentParser()
parser.add_argument('peer',type=Path)
parser.add_argument('fixture',type=Path)
parser.add_argument('--engine',choices=['chromium','webkit'])
parser.add_argument('--site',choices=['vp3','stoneward'])
parser.add_argument('--large',action='store_true')
args=parser.parse_args()
F=args.fixture.resolve()

def screen(page,label):
    assert page.evaluate('document.documentElement.scrollWidth<=innerWidth+1'),label
    if os.getenv('VP3_SCREEN_CHECK'):
        page.screenshot(path=str(Path(os.environ['VP3_SCREEN_CHECK'])/(label+'.png')),full_page=True)

def pick(page,file,factory=False):
    page.set_input_files('#file',file)
    expect(page.locator('#restore')).to_be_visible(timeout=15000)
    if factory:
        expect(page.locator('#notice')).to_contain_text('factory copy')
    else:
        page.set_input_files('#backup',F/'backup.vp3b')
        page.fill('#secret',(F/'secret').read_text().strip())
        page.set_input_files('#proof',[F/'root',F/'snapshot.vp3t'])
        page.check('#remember')
    page.fill('#phrase',phrase)
    page.fill('#confirm-phrase',phrase)
    page.click('#open')

def unlock(page,secret=phrase):
    page.click('#library-open')
    expect(page.locator('#library-list')).to_be_empty()
    page.fill('#unlock-phrase',secret)
    page.click('#unlock-library')
    if secret==phrase: expect(page.locator('#library-list')).to_be_visible(timeout=30000)
    else:
        expect(page.locator('#library-status')).to_contain_text('No saved copies',timeout=30000)
        assert 'Signal Field' not in page.locator('body').text_content()
        page.click('#lock-library')

def cold(page,url):
    page.goto(url)
    expect(page.locator('html')).to_have_attribute('data-offline-ready','true',timeout=40000)
    if page.locator('html').get_attribute('data-offline-launch')!='true':
        page.click('#offline-status')
        page.click('#offline-check')
    expect(page.locator('html')).to_have_attribute('data-offline-launch','true',timeout=15000)

def play(page,offline=False):
    start=time.monotonic()
    expect(page.locator('#title')).to_have_text('Signal Field',timeout=240000)
    print('OPEN',F.name,'retained' if offline else 'import',round(time.monotonic()-start,2),'seconds',flush=True)
    page.click('#play')
    expect(page.locator('#output')).to_have_text('Playing',timeout=30000)
    page.locator('#seek').evaluate("""el=>{
        el.dispatchEvent(new Event('pointerdown'))
        el.value='85'
        for(const e of ['input','change']) el.dispatchEvent(new Event(e))
    }""")
    page.locator('#tabs button').filter(has_text='Lyrics').click()
    expect(page.locator('.cue[aria-current]')).to_contain_text('86',timeout=30000)
    for _ in range(60):
        if page.evaluate('window.pitchSamples.some(f=>Math.abs(f-1188)<13)'): break
        page.wait_for_timeout(100)
    else: raise AssertionError(('Missing 86-second signal',page.evaluate('window.pitchSamples.slice(-10)')))
    page.click('#play')
    expect(page.locator('#verification')).to_contain_text('Available offline' if offline else 'Reopen Music offline',timeout=240000)

def exercise(p,browser,engine,repo):
    device=p.devices['iPhone 11' if engine=='webkit' else 'Pixel 5']
    context=browser.new_context(**{k:v for k,v in device.items() if k!='default_browser_type'},accept_downloads=True)
    # Observe the decoded output independently of the visible lyrics and clock.
    context.add_init_script("""(()=>{
        window.pitchSamples=[]
        const original=AudioContext.prototype.createGain
        AudioContext.prototype.createGain=function(){
            const out=original.call(this),tap=this.createScriptProcessor(8192,1,1)
            tap.onaudioprocess=e=>{
                const data=e.inputBuffer.getChannelData(0)
                let power=0,n=0
                for(let i=0;i<data.length;i++){
                    if(i && data[i-1]<0 && data[i]>=0)n++
                    power+=data[i]*data[i]
                }
                if(power/data.length>.01) window.pitchSamples.push(n*e.inputBuffer.sampleRate/data.length)
            }
            out.connect(tap)
            tap.connect(this.destination)
            return out
        }
    })()""")
    issues=[]
    context.on('page',lambda tab:tab.on('pageerror',lambda e:issues.append(str(e))))
    label=repo.name+'-'+engine+'-'+F.name
    with tempfile.TemporaryDirectory() as tmp,site(repo) as (base,server):
        print('START',label,flush=True)
        drive=Path(tmp)/'removable'
        drive.mkdir()
        media=drive/'Album.vp3'
        shutil.copyfile(F/'media.vp3',media)
        page=context.new_page()
        page.set_default_timeout(30000)
        url=base+LAUNCH
        page.goto(base+'/vp3-player.php')
        page.click('#launch-music')
        expect(page.locator('html')).to_have_attribute('data-offline-ready','true',timeout=40000)
        requests=[]
        page.on('request',lambda req:requests.append([req.method,req.url]))
        def diagnose():
            print('STATUS',label,page.locator('#notice').inner_text(),page.locator('#verification').inner_text(),issues,requests,flush=True)
        try:
            if not args.large:
                # Fail safely before reserving storage. Simulate a full volume.
                page.evaluate("""()=>{Object.defineProperty(navigator,'storage',
                    {configurable:true,value:{estimate:async()=>({quota:1024,usage:1})}})}""")
                pick(page,media)
                expect(page.locator('#notice')).to_contain_text('Not enough storage')
                page.evaluate("()=>delete navigator.storage")
                page.click('#close')
                pick(page,F/'factory.vp3',True)
                expect(page.locator('#notice')).to_contain_text('factory copy saved',timeout=45000)
                unlock(page)
                expect(page.locator('#library-list')).to_contain_text('Activation needed')
                assert page.locator('#library-list .main').count()==0
                page.once('dialog',lambda d:d.accept())
                page.click('.danger')
                page.click('#lock-library')
                print('PASS',label,'low space, factory pending, removal',flush=True)
            pick(page,media)
            play(page)
            page.click('#close')
            assert media.read_bytes()==(F/'media.vp3').read_bytes()
            if not args.large:
                pick(page,media)
                expect(page.locator('#notice')).to_contain_text('already saved',timeout=60000)
                page.click('#close')
                unlock(page,guest)
                unlock(page)
                expect(page.locator('#library-list article')).to_have_count(1)
                screen(page,label+'-personal')
                page.get_by_text('Back up purchase',exact=True).click()
                downloaded=[]
                for name in ['Save .vp3','Save root','Save snapshot']:
                    with page.expect_download() as event:page.get_by_text(name,exact=True).click()
                    dest=Path(tmp)/event.value.suggested_filename
                    event.value.save_as(dest)
                    downloaded.append(dest)
                assert downloaded[0].read_bytes()==media.read_bytes()
                expect(page.locator('#library-list')).to_contain_text('Backup unchecked')
                page.get_by_text('Check backup',exact=True).click()
                fields=page.locator('#library-list input')
                fields.nth(0).set_input_files(downloaded[0])
                fields.nth(1).set_input_files(downloaded[1:])
                fields.nth(2).set_input_files(F/'backup.vp3b')
                fields.nth(3).fill('wrong')
                page.get_by_text('Verify backup',exact=True).click()
                expect(page.locator('#library-list')).to_contain_text('listener backup and secret',timeout=30000)
                fields.nth(3).fill((F/'secret').read_text().strip())
                page.get_by_text('Verify backup',exact=True).click()
                expect(page.locator('.backup-state')).to_contain_text('Backup verified',timeout=60000)
                page.click('#lock-library')
                print('PASS',label,'duplicate, guest, export, negative and positive backup reopen',flush=True)
            assert not [q for q in requests if not q[1].startswith('blob:')],requests
        except Exception:
            diagnose()
            raise
        shutil.rmtree(drive)
        page.close()
        context.clear_cookies()
        context.clear_permissions()
        server.terminate()
        server.wait(timeout=10)
        for days in ([365] if args.large else [91,365]):
            page=context.new_page()
            page.set_default_timeout(30000)
            page.add_init_script('Date.now=()=>'+str(int((time.time()+days*86400)*1000)))
            cold(page,url)
            unlock(page)
            expect(page.locator('#library-list article')).to_have_count(1)
            page.click('#library-list .main')
            play(page,offline=True)
            if not args.large:expect(page.locator('#verification')).to_contain_text('Backup verified')
            screen(page,label+'-offline')
            print('PASS',label,days,'days simulated, no origin or drive, locked until unlock, audible timeline and offline badge',flush=True)
            page.click('#close')
            if days==365:
                page.click('#privacy summary')
                page.once('dialog',lambda d:d.accept('RESET'))
                page.click('#reset-music')
                expect(page.locator('#notice')).to_contain_text('Music storage reset')
                page.click('#library-open')
                page.fill('#unlock-phrase',phrase)
                page.click('#unlock-library')
                expect(page.locator('#library-status')).to_contain_text('No saved copies',timeout=30000)
            page.close()
        assert not issues,issues
        print('PASS',label,'reset without network',flush=True)
    context.close()

with sync_playwright() as p:
    for engine in [args.engine] if args.engine else ['chromium','webkit']:
        exe=os.getenv('CHROMIUM_EXECUTABLE') if engine=='chromium' else None
        with getattr(p,engine).launch(executable_path=exe) as browser:
            for brand,repo in [('vp3',ROOT),('stoneward',args.peer.resolve())]:
                if not args.site or args.site==brand:exercise(p,browser,engine,repo)
