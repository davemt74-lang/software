"""Use tests/vp3-player-fixture.mjs with --edition --recovery. Pass peer tree and fixture directory."""
from pathlib import Path
from playwright.sync_api import sync_playwright, expect
from contextlib import contextmanager
import os, sys, socket, subprocess, time

ROOT=Path(__file__).resolve().parents[1]
PEER=Path(sys.argv[1]).resolve()
DATA=Path(sys.argv[2]).resolve()
phrase='Synthetic listening test only'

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

def test(ctx,repo,brand,engine):
    folder=DATA/brand
    other=DATA/('VP3' if brand=='Stoneward' else 'Stoneward')
    key=(folder/'secret').read_text().strip()
    errors,requests=[],[]
    def watch(page):
        page.set_default_timeout(12000)
        page.on('pageerror',lambda e:errors.append(str(e)))
        page.on('request',lambda r:requests.append(r.url) if r.url.startswith('http') and not r.url.startswith(base) else None)
        page.goto(url)
    def tab(name):
        p.locator('#tabs button').filter(has_text=name).first.click()
    def unlock():
        p.click('#library-open')
        p.fill('#unlock-phrase',phrase)
        p.click('#unlock-library')
    def apply(path,result):
        p.click('.history-import summary')
        p.locator('#history-files').set_input_files(path)
        p.locator('#history-backup').set_input_files(folder/'backup.vp3b')
        p.fill('#history-secret',key)
        p.get_by_text('Verify and apply',exact=True).click()
        expect(p.locator('#update-report')).to_contain_text(result,timeout=30000)
    def album():
        expect(p.locator('#album')).to_be_visible(timeout=30000)
        expect(p.locator('#verification')).to_contain_text('verified',ignore_case=True,timeout=30000)
    with server(repo) as url:
        base=url.rsplit('/',1)[0]+'/'
        p=ctx.new_page()
        watch(p)
        p.locator('#file').set_input_files(folder/'media.vp3')
        p.locator('#backup').set_input_files(folder/'backup.vp3b')
        p.fill('#secret',key)
        p.locator('#proof').set_input_files([folder/'root',folder/'snapshot.vp3t'])
        p.check('#remember')
        for field in ['#phrase','#confirm-phrase']: p.fill(field,phrase)
        p.click('#open')
        expect(p.locator('#verification')).to_contain_text('Saved access',timeout=30000)
        panel=p.locator('#panel')
        tab('Album notes')
        assert p.locator('body').get_attribute('data-album-theme')=='amber'
        assert not panel.locator('a').count()
        p.get_by_text('Review external link').click()
        expect(panel.locator('a')).to_have_attribute('referrerpolicy','no-referrer')
        expect(panel.locator('a')).to_have_attribute('href','https://example.org/artist')
        p.evaluate("Object.defineProperty(navigator,'clipboard',{value:{writeText:async text=>window.copied=text}})")
        p.get_by_text('Use this question with an assistant').click()
        assert not p.evaluate('window.copied')
        p.get_by_text('Copy only this question').click()
        assert p.evaluate('window.copied')=='How were these signals made?'
        tab('Booklet page')
        expect(panel).to_contain_text('Plain <b>text</b>')
        assert not panel.locator('b').count()
        tab('Studio film')
        expect(panel.locator('video')).to_be_visible()
        expect(panel).to_contain_text('Silent signal')
        tab('Edition')
        assert not panel.locator('video').count()
        expect(p.locator('.issue-card strong')).to_have_text(('037' if brand=='VP3' else '038')+' / 100')
        p.get_by_text('Preview redacted card').click()
        expect(panel.locator('a[download]')).to_have_attribute('download','VP3-edition.png')
        p.click('#conceal')
        expect(p.locator('.issue-card')).to_be_hidden()
        p.click('#conceal')
        apply(other/'first.vp3u','Could not verify')
        apply(folder/'second.vp3u','history saved')
        expect(panel).to_contain_text('Missing earlier changes')
        apply(folder/'first.vp3u','history saved')
        expect(panel).to_contain_text('withdrawn')
        apply(folder/'first.vp3u','already in your history')
        tab('Recording')
        expect(panel).not_to_contain_text('Corrected test credit')
        p.close()
        p=ctx.new_page()
        watch(p)
        unlock()
        p.get_by_text('Back up purchase').click()
        for link,filename in [('Save update 1','second.vp3u'),('Save update 2','first.vp3u'),('Save .vp3','media.vp3')]:
            with p.expect_download() as event: p.get_by_text(link,exact=True).click()
            assert event.value.path().read_bytes()==(folder/filename).read_bytes()
        p.click('#library-list .main')
        album()
        tab('Edition')
        expect(p.locator('#panel')).to_contain_text('withdrawn')
        tab('Recording')
        expect(p.locator('#panel')).not_to_contain_text('Corrected test credit')
        p.click('#close')
        # Delete the encrypted history. The music survives without reverting to earlier statements.
        p.evaluate("""()=>new Promise((resolve,reject)=>{
          const req=indexedDB.open('vp3-personal-music-v1')
          req.onsuccess=()=>{
            const db=req.result,tx=db.transaction('pieces','readwrite'),pieces=tx.objectStore('pieces')
            tx.oncomplete=()=>{db.close();resolve()}
            tx.onerror=reject
            const cursor=pieces.openCursor()
            cursor.onsuccess=()=>{
              const row=cursor.result
              if(!row) return
              if(row.key[1]===-1) row.delete()
              row.continue()
            }
          }
        })""")
        unlock()
        p.click('#library-list .main')
        album()
        tab('Recording')
        expect(p.locator('#panel')).to_contain_text('Credits are hidden')
        p.click('#play')
        expect(p.locator('#output')).to_have_text('Playing')
        assert not errors and not requests,(errors,requests)
        print('PASS',engine,repo.name,brand,'issue, extras, privacy, out-of-order withdrawal, restart, exact export, damaged history playback',flush=True)

with sync_playwright() as pw:
    mobile={k:v for k,v in pw.devices['iPhone 11'].items() if k!='default_browser_type'}
    for name in ['chromium','webkit']:
        with getattr(pw,name).launch(**({'executable_path':os.environ['CHROMIUM_EXECUTABLE']} if name=='chromium' else {})) as browser:
            for tree,brand in [(ROOT,'Stoneward'),(PEER,'VP3')]:
                with browser.new_context(**(mobile if name=='webkit' else {})) as ctx:
                    test(ctx,tree,brand,name)
