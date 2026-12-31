"""Windows CI. Install a fresh test build and play both synthetic personal albums in Edge.

Use only disposable test folders and keys. No services, saved listener, media
codecs, developer certificate trust or system-wide installation required.
"""
from pathlib import Path
import os
import base64
import hashlib
import re
import shutil
import subprocess
import tempfile
from playwright.sync_api import expect, sync_playwright

ROOT = Path(__file__).resolve().parents[1]
expect.set_options(timeout=45000)


def run(*command, **options):
    return subprocess.run(command, check=True, **options)


def build(work):
    # 312 seconds of silent 256 kbps MPEG-1 frames. The separate sustained
    # marker suite measures output frequencies. This checks actual recovery.
    signal = work / 'silent.mp3'
    signal.write_bytes((bytes([255, 251, 212, 0]) + bytes(764)) * 13000)
    qa = work / 'examples'
    run('node', ROOT / 'tests/vp3-player-fixture.mjs', qa, signal, '--recovery', '--edition')
    source = work / 'app'
    shutil.copytree(ROOT / 'tools/vp3-reader', source)
    page = source / 'payload/Reader.html'
    env = dict(os.environ, VP3_READER_HISTORY=str(qa / 'VP3'))
    with page.open('wb') as stream:
        run('php', '-r', '$_GET["offline"]=1;require "vp3-player.php";', cwd=ROOT, env=env, stdout=stream)
    assert b"connect-src 'none'" in page.read_bytes()
    # Browsers normalize newlines in inline script and style before CSP.
    html = page.read_bytes().replace(b'\r\n', b'\n').replace(b'\r', b'\n')
    for start, end in [(b'<style>', b'</style>'), (b'<script type="module">', b'</script>')]:
        match = re.search(start + b'(.*?)' + end, html, re.S)
        assert match and base64.b64encode(hashlib.sha256(match[1]).digest()) in html
    signer = """
    const fs=require('node:fs'),crypto=require('node:crypto')
    const pair=crypto.generateKeyPairSync('ed25519')
    fs.writeFileSync('payload/Reader.sig',crypto.sign(null,fs.readFileSync('payload/Reader.html'),pair.privateKey))
    const key=pair.publicKey.export({format:'jwk'})
    process.stdout.write(Buffer.from(key.x,'base64url').toString('hex'))
    """
    pin = subprocess.check_output(['node', '-e', signer], cwd=source, text=True).strip()
    setup = work / 'Setup.exe'
    run('go', 'build', '-buildvcs=false', '-trimpath', '-ldflags=-H=windowsgui -X main.pin='+pin,
        '-o', setup, '.', cwd=source, env=dict(os.environ, GOOS='windows', GOARCH='amd64',
                                             GOPROXY='off', CGO_ENABLED='0', GOTOOLCHAIN='local'))
    return qa, page, setup


def install(work, page, setup):
    profile, local = work / 'Test Menu', work / 'Test Local'
    env = dict(os.environ, APPDATA=str(profile), LOCALAPPDATA=str(local))
    run(setup, '--install', env=env)
    entry, = profile.rglob('VP3 Reader*.exe')
    version = 'VP3 Reader 10 - ' + hashlib.sha256(page.read_bytes()).hexdigest()[:20]
    assert entry == profile / 'Microsoft/Windows/Start Menu/Programs/VP3 Music' / (version + '.exe')
    assert entry.read_bytes() == setup.read_bytes()
    run(entry, '--verify', env=env)
    installed, = local.rglob('Reader.html')
    assert installed == local / 'VP3/Readers' / version / 'Reader.html'
    assert installed.read_bytes() == page.read_bytes()
    return installed


def exercise(page, qa):
    with sync_playwright() as driver:
        for brand in ('VP3', 'Stoneward'):
            browser = driver.chromium.launch(**({'channel': 'msedge'} if os.name == 'nt' else
                                                {'executable_path': os.environ['CHROMIUM_EXECUTABLE']}))
            context = browser.new_context(offline=True)
            tab = context.new_page()
            tab.set_default_timeout(45000)
            errors = []
            tab.on('request', lambda r: errors.append('network') if r.url.startswith(('http:', 'https:')) else None)
            tab.on('pageerror', lambda e: errors.append(str(e)))
            tab.add_init_script("""BaseAudioContext.prototype.decodeAudioData=()=>{throw Error('system codec')}""")
            tab.goto(page.as_uri())
            expect(tab.locator('#offline-note')).to_contain_text('Signed test history')
            tab.set_input_files('#file', qa / brand / 'media.vp3')
            expect(tab.locator('#restore')).to_be_visible()
            tab.set_input_files('#backup', qa / 'VP3/backup.vp3b')
            tab.fill('#secret', (qa / 'VP3/secret').read_text())
            tab.set_input_files('#open-changes', qa / brand / 'first.vp3u')
            tab.click('#open')
            expect(tab.locator('#title')).to_contain_text(brand)
            expect(tab.locator('#verification')).to_contain_text('All tracks and pages verified')
            tab.click('#play')
            expect(tab.locator('#output')).to_have_text('Playing')
            for target in [86, 300]:
                tab.eval_on_selector('#seek', """(el,n)=>{el.value=n;for(const k of ['input','change'])
                    el.dispatchEvent(new Event(k,{bubbles:true}))}""", target)
                tab.wait_for_function("n=>Number(document.querySelector('#seek').value)>n+.1", arg=target)
            tab.locator('#tabs button').filter(has_text='Photos').click()
            expect(tab.locator('figure img')).to_be_visible()
            tab.locator('#tabs button').filter(has_text='Credits').click()
            expect(tab.locator('#panel')).to_contain_text('Recording and design')
            for name, text in [('Booklet page','Field journals'),('Lyrics · es','Señal de prueba'),
                               ('Recording','Corrected test credit'),('Edition','Issue signature verified')]:
                tab.locator('#tabs button').filter(has_text=name).first.click()
                expect(tab.locator('#panel')).to_contain_text(text)
            expect(tab.locator('.issue-card strong')).to_have_text(('037' if brand=='VP3' else '038')+' / 100')
            tab.locator('#tabs button').filter(has_text='Studio film').click()
            expect(tab.locator('#panel video')).to_be_visible()
            expect(tab.locator('#panel')).to_contain_text('Silent signal')
            # Observe actual media events. A string-based polling expression
            # cannot run under the retained reader's strict script policy.
            film = tab.locator('#panel video')
            playback = film.evaluate("""async el => {
                if(el.error) throw Error(el.error.message || 'Unsupported video')
                let caption=false
                el.addEventListener('playing',()=>{
                    caption=document.querySelector('.film-caption').textContent==='Silent signal'
                },{once:true})
                const finished=new Promise((resolve,reject)=>{
                    el.addEventListener('ended',resolve,{once:true})
                    el.addEventListener('error',()=>reject(Error(el.error?.message||'Video error')),{once:true})
                    setTimeout(()=>reject(Error('Film stalled')),12000)
                })
                await Promise.all([el.play(),finished])
                return [el.ended,el.videoWidth,el.videoHeight,el.currentTime,caption]
            }""")
            assert playback[:3]==[True,32,32] and .95<=playback[3]<=1.05 and playback[4],playback
            print('PASS',brand,'verified film playback with captions',playback)
            tab.click('#conceal')
            expect(tab.locator('#title')).to_be_hidden()
            tab.click('#close')
            assert not tab.locator('#title').text_content() and not errors, errors
            browser.close()
            print('PASS', brand, 'cold reader, offline backup, bundled playback, two seeks, pages, signed issue, correction, privacy')


with tempfile.TemporaryDirectory() as directory:
    work = Path(directory)
    qa, original, setup = build(work)
    if os.name == 'nt':
        player = install(work, original, setup)
        print('PASS Windows executable install and verified Start menu relaunch')
    else:
        player = original
        print('Portable preflight only. Skipping Windows execution.')
    exercise(player, qa)
