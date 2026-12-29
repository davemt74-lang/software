"""Independent recovery with disposable fixtures, both PHP builds and the exact packaged HTML."""
import os
from pathlib import Path
import subprocess
import sys
import tempfile

from playwright.sync_api import sync_playwright, expect

repo = Path(__file__).resolve().parents[1]
peer, qa, incident, package = [Path(v).resolve() for v in sys.argv[1:]]
vp, stone, later = [qa / d for d in ('VP3', 'Stoneward', 'Later')]
expect.set_options(timeout=45000)


def render(root, public):
    return subprocess.check_output(['php', '-r', '$_GET["offline"]=1;require "vp3-player.php";'],
                                   cwd=root, env=dict(os.environ, VP3_READER_HISTORY=str(public)))


def open_copy(p, folder, key, password, receipt=None, fail=None):
    p.set_input_files('#file', folder / 'media.vp3')
    expect(p.locator('#restore')).to_be_visible()
    expect(p.locator('#trust')).to_be_hidden()
    p.set_input_files('#backup', key)
    p.fill('#secret', password)
    if receipt:
        p.set_input_files('#receipt', receipt)
    p.click('#open')
    if fail:
        expect(p.locator('#notice')).to_contain_text(fail)
        expect(p.locator('#album')).to_be_hidden()
    else:
        expect(p.locator('#album')).to_be_visible()
        expect(p.locator('#secret')).to_have_value('')


def play(p, folder, key, password):
    open_copy(p, folder, key, password)
    expect(p.locator('#title')).to_contain_text(folder.name)
    expect(p.locator('#verification')).to_contain_text('All tracks and pages verified')
    expect(p.locator('#art img')).to_be_visible()
    p.click('#play')
    expect(p.locator('#output')).to_have_text('Playing')
    for position in (86, 300):
        p.eval_on_selector('#seek', """(el,n)=>{el.value=n;for(const name of ['input','change'])
            el.dispatchEvent(new Event(name,{bubbles:true}))}""",position)
        p.wait_for_function("n=>Number(document.querySelector('#seek').value)>n+.1", arg=position)
    for name in ['Lyrics','Photos','Liner','Recording','Credits','Music']:
        p.locator('#tabs button').filter(has_text=name).first.click()
        assert p.locator('#panel').inner_text().strip() or p.locator('#panel img').count()
    p.click('#conceal')
    expect(p.locator('#title')).to_be_hidden()
    expect(p.locator('#art')).to_be_hidden()
    expect(p.locator('#now')).to_be_hidden()
    assert p.evaluate("!navigator.mediaSession?.metadata || navigator.mediaSession.metadata.title==='Private listening'")
    assert p.evaluate('document.documentElement.scrollWidth<=innerWidth+1')
    p.click('#close')
    assert not p.locator('#title').text_content() and not p.locator('#panel').text_content()
    assert not p.locator('#art img').count()


def practice(p,tmp):
    p.click('#practice > summary')
    files=[vp/'media.vp3',stone/'media.vp3',later/'media.vp3']
    p.set_input_files('#kit-files',files)
    def trial(key,secret,coverage):
        p.set_input_files('#kit-backup',key)
        p.fill('#kit-secret',secret)
        p.click('#practice-run')
        expect(p.locator('#coverage')).to_contain_text(coverage)
    trial(vp/'backup.vp3b','service-code-only','listener backup')
    trial(vp/'backup.vp3b',(vp/'secret').read_text(),'2 of 3 verified')
    assert p.locator('#coverage-list').inner_text().count('Credential v1')==2
    p.click('#rotate')
    expect(p.locator('#rotation')).to_be_visible()
    replacement=p.input_value('#new-secret')
    assert len(replacement)==43 and replacement!=(vp/'secret').read_text()
    with p.expect_download() as dl:
        p.click('#save-backup')
    dl.value.save_as(tmp/'fresh.vp3b')
    assert (tmp/'fresh.vp3b').read_bytes()!=(vp/'backup.vp3b').read_bytes()
    trial(later/'backup.vp3b',(later/'secret').read_text(),'1 of 3 verified')
    expect(p.locator('#coverage-list')).to_contain_text('Credential v2')
    p.set_input_files('#kit-files',files[:2])
    trial(tmp/'fresh.vp3b',replacement,'2 of 2 verified')
    if (vp/'first.vp3u').exists():
        p.set_input_files('#kit-files',files[:1])
        p.set_input_files('#kit-corrections',vp/'second.vp3u')
        trial(tmp/'fresh.vp3b',replacement,'0 of 1 verified')
        expect(p.locator('#coverage-list')).to_contain_text('Earlier changes')
        p.set_input_files('#kit-corrections',[vp/'second.vp3u',vp/'first.vp3u'])
        trial(tmp/'fresh.vp3b',replacement,'1 of 1 verified')
        expect(p.locator('#coverage-list')).to_contain_text('Updates verified')
    p.click('#clear-kit')
    assert p.input_value('#new-secret')=='' and not p.locator('#save-backup').get_attribute('href')
    assert not p.locator('#coverage-list').inner_text()
    play(p,stone,tmp/'fresh.vp3b',replacement)
    return replacement


with tempfile.TemporaryDirectory() as folder, sync_playwright() as api:
    tmp=Path(folder)
    assert render(repo,vp)==render(peer,stone)==package.read_bytes()
    incident_page=tmp/'incident.html'
    incident_page.write_bytes(render(peer,incident))
    for engine,count in [('chromium',6),('webkit',1)]:
        args={'executable_path':os.environ['CHROMIUM_EXECUTABLE'],'args':['--no-sandbox']} if engine=='chromium' else {}
        browser=getattr(api,engine).launch(**args)
        for index in range(count):
            ctx=browser.new_context(offline=engine=='chromium',accept_downloads=True,**(api.devices['iPhone 11'] if engine=='webkit' else {}))
            seen=[]
            ctx.route('http*://**', lambda r:r.abort())
            ctx.on('request',lambda req:seen.append(req.url) if req.url.startswith(('http:', 'https:')) else None)
            p=ctx.new_page()
            p.set_default_timeout(45000)
            p.on('pageerror',lambda e:seen.append(str(e)))
            p.add_init_script("""Date.now=()=>"""+('42000' if index%2==0 else '3838435200000')+
                              """;if(globalThis.OfflineAudioContext) OfflineAudioContext.prototype.decodeAudioData=()=>{throw Error('system codec')}""")
            p.goto(package.as_uri())
            expect(p.locator('#offline-note')).to_contain_text('Signed test history')
            if index==0:
                open_copy(p,vp,vp/'backup.vp3b','service-code-only',fail='listener backup')
                p.click('#close')
                p.set_input_files('#file',stone/'factory.vp3')
                expect(p.locator('#notice')).to_contain_text('factory copy')
                p.click('#close')
                if engine=='chromium':
                    practice(p,tmp)
            play(p,vp if index%2==0 else stone,vp/'backup.vp3b',(vp/'secret').read_text())
            if index==count-1:
                play(p,stone if index%2==0 else vp,stone/'backup.vp3b',(stone/'secret').read_text())
                p.goto(incident_page.as_uri())
                expect(p.locator('#file')).to_be_enabled()
                expect(p.locator('#offline-note')).to_contain_text('Signed test history')
                args=(p,incident,incident/'backup.vp3b',(incident/'secret').read_text())
                open_copy(*args,fail='independent proof')
                p.click('#close')
                open_copy(*args,receipt=incident/'proof')
                expect(p.locator('#verification')).to_contain_text('evidence unavailable')
                p.click('#close')
            assert not seen, seen
            ctx.close()
            print('PASS',engine,'clean offline profile',index+1,'no network or system MP3 decoder')
        browser.close()
