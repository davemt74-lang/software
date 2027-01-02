"""Paired private editor and offline export exercise. Uses disposable data only."""
import argparse
import base64
import io
import json
import os
from pathlib import Path
import re
import runpy
import subprocess
import tempfile
import wave
from contextlib import contextmanager
from playwright.sync_api import sync_playwright, expect

root = Path(__file__).resolve().parents[1]
parser = argparse.ArgumentParser()
parser.add_argument('stoneward', type=Path)
parser.add_argument('--examples', type=Path)
parser.add_argument('--engine', choices=['chromium', 'webkit'])
parser.add_argument('--desk', action='store_true', help='Verify the signed profile on the private order desk')
parser.add_argument('--volume', action='store_true', help='Run the two large transfer tests alone')
parser.add_argument('--extras', action='store_true', help='Build and reopen a signed interactive edition on each platform')
args = parser.parse_args()
store = args.stoneward.resolve()
sf = runpy.run_path(str(store/'tests/vp3-builder-stoneward.py'))
for local in ['assets/vp3-builder/builder.js', 'assets/vp3-builder/builder.css',
              'includes/vp3-builder-core.php', 'includes/vp3-builder-page.php']:
    assert (root/local).read_bytes() == (store/local).read_bytes(), local


@contextmanager
def hosts():
    server = """
      import {startVp3BuilderFixture} from './tests/vp3-builder-fixture.mjs'
      const f=await startVp3BuilderFixture()
      console.log(JSON.stringify([f.base,f.page,f.cookie]))
      for await(const chunk of process.stdin) break
      f.close()
    """
    with subprocess.Popen(['node', '--input-type=module', '-e', server], cwd=root, text=True,
                          stdin=subprocess.PIPE, stdout=subprocess.PIPE) as proc:
        try:
            base, route, cookie = json.loads(proc.stdout.readline())
            with sf['serve']() as (site, address):
                if args.extras:
                    path=site/'data/releases.json'
                    rows=json.loads(path.read_bytes())
                    rows[0]['liner_notes']='Current Living Album notes'
                    path.write_text(json.dumps(rows))
                yield [('vp3', base, route+'&release=album-1', cookie),
                       ('stoneward', address, '/admin/vp3-builder.php?release=release-0', None)]
        finally:
            proc.stdin.close()


def silent():
    buf = io.BytesIO()
    with wave.open(buf, 'wb') as wav:
        wav.setparams((1, 2, 48000, 0, 'NONE', 'NONE'))
        wav.writeframes(bytes(144000))
    return {'name': 'Interlude.wav', 'mimeType': 'audio/wav', 'buffer': buf.getvalue()}


def small(page):
    assert page.evaluate("document.documentElement.scrollWidth<=window.innerWidth+1"), page.url


def editor(browser, details, output, engine):
    brand, base, url, cookie = details
    print(engine, brand, 'starting', flush=True)
    ctx = browser.new_context(viewport={'width': 390 if engine == 'webkit' else 1280, 'height': 850})
    if cookie:
        ctx.set_extra_http_headers({'X-User': '11'})
        name, value = cookie.split(';')[0].split('=', 1)
        ctx.add_cookies([{'name': name, 'value': value, 'url': base}])
    page = ctx.new_page()
    page.set_default_timeout(9000)
    errors = []
    page.on('pageerror', lambda err: errors.append(str(err)))
    page.on('response', lambda r: print('HTTP', r.status, r.url, flush=True) if r.status >= 400 else None)
    if not cookie:
        sf['login'](page, base)
    loc = page.locator
    def warns_on_leave():
        return page.evaluate("!window.dispatchEvent(new Event('beforeunload', {cancelable:true}))")

    # Sample the leave guard while each request is actually pending. Drop the
    # first audio chunk after autosave, then reselect the same file and retry.
    transfers = re.compile(r'[?&]op=(chunk|prepare|build|freeze)(?:&|$)')
    protected = []
    def check_transfer(route):
        op = transfers.search(route.request.url).group(1)
        protected.append((op, warns_on_leave()))
        if op == 'chunk' and len(protected) == 1:
            route.abort()
        else:
            route.continue_()
    page.route(transfers, check_transfer)

    def check_shell():
        header, sidebar = (('[data-member-header]', '#chatSidebar') if cookie
                           else ('.admin-topbar', '#sidebar'))
        expect(loc(header)).to_have_count(1)
        expect(loc(header)).to_contain_text('VP3 Builder')
        expect(loc(sidebar)).to_have_count(1)
        expect(loc('#vp3-builder')).to_have_css('background-color','rgb(255, 255, 255)')
        assert loc('#vp3-builder').evaluate('root => root.scrollWidth <= root.clientWidth + 1')
    def tab(n):
        loc(f'[data-section="{n}"]').click()
        small(page)
        check_shell()
    def complete():
        expect(loc('#notice')).not_to_have_class(re.compile('busy'), timeout=30000)
        assert not loc('#notice.error').count(), loc('#notice').inner_text()
    try:
        page.goto(base+url)
        expect(loc('#library')).to_be_visible()
        check_shell()
        expect(loc('#choices :checked')).to_have_count(1)
        loc('#attach').click()
        complete()
        expect(loc('[data-key="tracks.0.title"]')).to_be_visible()
        first_url = page.url
        page.goto(base+url)
        expect(loc('[data-key="tracks.0.title"]')).to_be_visible()
        assert first_url == page.url
        small(page)
        loc('#artist').fill('Private studio')
        loc('#title').fill('Field Studies')
        loc('[data-key="tracks.0.title"]').fill('Opening')
        assert warns_on_leave()
        loc('#files').set_input_files(silent())
        expect(loc('#notice.error')).to_be_visible()
        assert protected == [('chunk', True)]
        expect(loc('#revision')).to_contain_text('Saved')
        assert not warns_on_leave()
        loc('#files').set_input_files(silent())
        complete()
        expect(loc('[data-repeat]')).to_have_count(2)
        assert not warns_on_leave()
        loc('[data-repeat="0"]').click()
        expect(loc('[data-repeat]')).to_have_count(3)
        for i, line in enumerate(['First appearance', 'Interlude', 'Return appearance']):
            loc('#panel summary').nth(i).click()
            loc(f'[data-key="tracks.{i}.lyrics"]').fill(line)
        if args.extras:
            def fill(key, value):
                loc(f'[data-key="{key}"]').fill(value)
            fill('tracks.0.variant','Alternate mix')
            fill('tracks.0.language','en')
            fill('tracks.0.lyricCues','00:00.000 --> 00:00.020\nFirst cue')
            loc('[data-translate="0"]').click()
            fill('tracks.0.translations.0.language','es')
            fill('tracks.0.translations.0.text','Prueba')
            fill('tracks.0.translations.0.cues','00:00.000 --> 00:00.020\nPrueba')
            tab(5)
            fill('credits','Test studio credits')
            fill('dedication','For our engineers')
            loc('[data-key="theme"]').select_option('Amber')
            fill('ask','Studio notes approved')
            fill('link','https://example.org/music')
            fill('live','PRIVATE_CHECKLIST')
            for i in range(2):
                loc('#newPage').click()
                fill(f'booklet.{i}.title','Gallery')
                fill(f'booklet.{i}.language','en')
                fill(f'booklet.{i}.body',f'Plate {i+1} <b>studio</b>')
            video=subprocess.check_output(['node','--input-type=module','-e',
                "import {testVideo} from './tests/vp3-extra-fixture.mjs';process.stdout.write(testVideo())"],cwd=root)
            loc('#files').set_input_files({'name':'Film.mp4','mimeType':'video/mp4','buffer':video})
            complete()
            fill('videos.0.title','Studio film')
            fill('videos.0.alt','Silent test clip')
            fill('videos.0.language','en')
            fill('videos.0.captions','00:00.000 --> 00:00.700\nA solid teal backdrop')
            small(page)
        loc('#mode').select_option('Guest')
        assert loc('#queue button').count() == 0
        loc('#mode').select_option('Buyer')
        assert loc('#queue button').count() == 3
        loc('#mode').select_option('Offline')
        tab(1)
        for fmt, color in [('jpeg','#7ab2e3'), ('png','#cf965c')]:
            image = page.evaluate("""([type,color])=>{
                const c=document.createElement('canvas'); c.width=600; c.height=600;
                const g=c.getContext('2d'); g.fillStyle=color;g.fillRect(0,0,600,600);
                g.strokeStyle='#1d1e23';g.lineWidth=3;
                for(let n=1;n<50;n++) {g.beginPath();g.arc(455,440,n*15,0,Math.PI*2);g.stroke();}
                g.fillStyle='#141718';g.fillRect(0,0,600,145);
                g.fillStyle='white';g.font='bold 46px sans-serif';g.fillText('Field Studies',30,69);
                g.font='22px sans-serif';g.fillText('VP3  /  SILENT TEST EDITION',32,108);
                return c.toDataURL('image/'+type).split(',')[1];
            }""", [fmt,color])
            loc('#files').set_input_files({'name':'art.'+fmt,'mimeType':'image/'+fmt,'buffer':base64.b64decode(image)})
            complete()
        expect(loc('.thumb')).to_have_count(2)
        loc('[data-key="photos.0.caption"]').fill('Blue cover')
        loc('[data-key="photos.1.caption"]').fill('Ochre plate')
        tab(2)
        loc('[data-key="notes"]').fill('A silent studio test. <b>Plain text only</b>')
        loc('#addField').click()
        loc('[data-key="fields.0.0"]').fill('Series')
        loc('[data-key="fields.0.1"]').fill('Private tests')
        loc('#hold').click()
        loc('[data-key="deferred.0.label"]').fill('Missing film')
        tab(3)
        loc('[data-part]').first.click()
        loc('[data-key$=".role"]').last.fill('Texture')
        loc('[data-key$="parts.0.origin"]').first.select_option('generated')
        tab(4)
        loc('#prepareAll').click()
        complete()
        assert 'held extras' in loc('#panel').inner_text()
        expect(loc('#panel')).to_contain_text('VP3M 1.1' if args.extras else 'VP3M 1.0')
        expect(loc('#panel')).to_contain_text('video captions')
        expect(loc('[data-profile]')).to_have_count(2)
        expect(loc('[data-profile]').last).to_have_text('MPEG-1 Layer III · 48 kHz · mono')
        expect(loc('#build')).to_have_count(0)
        tab(2)
        loc('[data-remove="deferred.0"]').click()
        for kind in ['album','single']:
            if kind=='single':
                tab(0)
                loc('[data-remove="tracks.2"]').click()
                loc('[data-remove="tracks.1"]').click()
                loc('#kind').select_option(kind)
                loc('#title').fill('Field Studies · Single')
            tab(4)
            if args.extras:
                # Loading film metadata must not move the approval target.
                expect(loc('#panel video').first).to_have_css('aspect-ratio', re.compile('16 */ *9'))
                expect(loc('#panel video').first).to_have_css('object-fit', 'contain')
            loc('#rights').check()
            expect(loc('#rights')).to_be_checked()
            loc('#build').click()
            complete()
            expect(loc('#reviewBuilt')).to_be_visible()
            small(page)
            loc('#confirm').check()
            loc('#freeze').click()
            complete()
            if args.desk:
                loc('[data-dispatch]').first.click()
                complete()
                profile='VP3M 1.1' if args.extras else 'VP3M 1.0'
                expect(loc('.dispatch-title')).to_contain_text(profile)
                expect(loc('[data-act="reserve"]')).to_be_enabled()
                check_shell()
                print('PASS order desk',engine,brand,kind,profile,flush=True)
                loc('[data-act="back"]').click()
                complete()
            dest = output/(brand+'-'+kind)
            dest.mkdir(parents=True, exist_ok=True)
            links = loc('.download')
            expect(links).to_have_count(6 if kind=='album' else 12)
            for a in links.all()[:6]:
                response = page.request.get(a.get_attribute('href'))
                assert response.ok and 'no-store' in response.headers['cache-control']
                name = a.inner_text()
                (dest/('secret' if name=='Test secret' else name)).write_bytes(response.body())
            small(page)
            print(engine,brand,kind,'frozen', (dest/'media.vp3').stat().st_size,flush=True)
        if args.extras:
            if brand=='stoneward':
                tab(5)
                loc('#snapshotBrowser').click()
                complete()
                loc('[data-snapshot]').first.click()
                complete()
                expect(loc('[data-key="booklet.2.body"]')).to_have_value('Current Living Album notes')
                small(page)
            loc('#vp3-cue-trial summary').click()
            page.get_by_role('button',name='Run simulation').click()
            expect(loc('#vp3-cue-trial')).to_contain_text('Simulation only')
            small(page)
            loc('#vp3-cue-trial summary').click()
        loc('#home').click()
        complete()
        expect(loc('.recent')).to_have_count(1)
        small(page)
        check_shell()
        loc('[data-new="ep"]').click()
        complete()
        loc('#title').fill('Overlapping edit')
        page.reload()
        expect(loc('#title')).to_have_value('Overlapping edit')
        peer=ctx.new_page()
        peer.goto(page.url)
        peer.locator('#title').fill('Peer edit')
        peer.locator('#save').click()
        expect(peer.locator('#notice')).to_have_text('Draft saved.')
        loc('#save').click()
        expect(loc('#fork')).to_be_visible()
        loc('#fork').click()
        complete()
        expect(loc('#title')).to_have_value('Overlapping edit')
        assert peer.url != page.url
        assert not warns_on_leave()
        assert {op for op, _ in protected} == {'chunk', 'prepare', 'build', 'freeze'}
        assert all(guard for _, guard in protected), protected
        assert not errors, errors
    except Exception:
        print(page.url, errors, loc('body').inner_text()[:800], flush=True)
        raise
    finally:
        ctx.close()


def offline(browser, folder):
    ctx=browser.new_context(viewport={'width':375,'height':780})
    page=ctx.new_page()
    requests=[]
    page.route('http*://**',lambda route:(requests.append(route.request.url),route.abort()))
    page.goto((folder/'review.html').resolve().as_uri())
    loc=page.locator
    loc('#album').set_input_files(folder/'media.vp3')
    loc('#backup').set_input_files(folder/'backup.vp3b')
    loc('#secret').fill('wrong secret')
    loc('#open').click()
    expect(loc('#status')).to_contain_text('Locked')
    loc('#secret').fill((folder/'secret').read_text().strip())
    loc('#open').click()
    expect(loc('#status')).to_contain_text('Verified',timeout=20000)
    expect(loc('#player')).to_have_attribute('src',re.compile('^blob:'),timeout=10000)
    album=folder.name.endswith('album')
    expect(loc('#tracks button')).to_have_count(3 if album else 1)
    if album:
        loc('#tracks button').last.click()
        page.get_by_role('button', name='Lyrics',exact=True).click()
        expect(loc('body')).to_contain_text('Return appearance')
    page.get_by_role('button', name='Photos',exact=True).click()
    expect(loc('body')).to_contain_text('Ochre plate')
    if args.extras:
        for label,content in [('Page 1 · Gallery','Plate 1 <b>studio</b>'),('Page 2 · Gallery','Plate 2 <b>studio</b>'),
                              ('Credits','Test studio credits'),('Album notes','https://example.org/music'),
                              ('Studio film','A solid teal backdrop')]:
            page.get_by_role('button',name=label,exact=True).click()
            expect(loc('#panel')).to_contain_text(content)
            expect(loc('#panel b, #panel a')).to_have_count(0)
            expect(loc('#panel')).not_to_contain_text('PRIVATE_CHECKLIST')
        expect(loc('#panel video')).to_have_attribute('src', re.compile('^blob:'))
        page.get_by_role('button',name='Photos',exact=True).click()
        expect(loc('#panel video')).to_have_count(0)
    small(page)
    assert not requests
    ctx.close()
    print('Offline',folder.name,'verified',flush=True)


if args.volume:
    command = ['node',root/'tests/vp3-builder-volume.mjs',store]
    print('VP3 transfer', flush=True)
    subprocess.run(command,check=True)
    print('Stoneward transfer', flush=True)
    with sf['serve']() as (site,base):
        client=sf['stream']['Client'](base)
        client.login('artist')
        cookies='; '.join(c.name+'='+c.value for h in client.opener.handlers if hasattr(h,'cookiejar')
                          for c in h.cookiejar)
        data={'base':base,'headers':{'Cookie':cookies,'X-VP3-Builder':client.csrf},
              'audio':base64.b64encode(silent()['buffer']).decode()}
        subprocess.run(command+['--stoneward'],input=json.dumps(data).encode(),check=True)
    raise SystemExit


with tempfile.TemporaryDirectory() as tmp, sync_playwright() as p:
    for engine in ([args.engine] if args.engine else ['chromium','webkit']):
        output=args.examples.resolve() if args.examples and engine!='webkit' else Path(tmp)/engine
        options={'executable_path':os.environ['CHROMIUM_EXECUTABLE']} if engine=='chromium' and os.getenv('CHROMIUM_EXECUTABLE') else {}
        if args.desk:
            os.environ.update(VP3_DISPATCH_MODE='private-test',VP3_DISPATCH_STORAGE=str(Path(tmp)/(engine+'-register')),
                VP3_DISPATCH_ORIGIN='http://127.0.0.1',VP3_DISPATCH_SITE='test-desk',
                VP3_DISPATCH_SELLERS='vp3:11,stoneward:1',VP3_DISPATCH_MAKERS='vp3:11,stoneward:1',
                VP3_DISPATCH_WORKER=str(root/'tools/vp3m/dispatch.mjs'))
        with getattr(p,engine).launch(**options) as browser, hosts() as sites:
            for details in sites:
                editor(browser,details,output,engine)
            for folder in sorted(output.iterdir()):
                offline(browser,folder)
            subprocess.run(['node',root/'tests/vp3-builder-examples.mjs',store,output],check=True)
