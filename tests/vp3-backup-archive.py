"""Run python3 tests/vp3-backup-archive.py ../stoneward [--engine webkit].

Uses disposable issuer/witness records, browser downloads and a disconnected
second profile on the other storefront's standalone player.
"""
import argparse
from pathlib import Path
import os
import runpy
import subprocess
import tempfile
from playwright.sync_api import expect, sync_playwright

ROOT = Path(__file__).resolve().parents[1]
site = runpy.run_path(str(ROOT / 'tests/vp3-music-offline.py'))['site']
phrase = 'Independent QA profile 011'
expect.set_options(timeout=30000)


def open_files(page, files, key, secret, save=False, latest=False, proof=False):
    page.set_input_files('#file', files / 'media.vp3')
    expect(page.locator('#backup')).to_be_visible()
    page.set_input_files('#backup', key)
    page.fill('#secret', secret)
    page.set_input_files('#proof', [files / 'root', files / 'snapshot.vp3t'])
    if latest:
        page.set_input_files('#latest', files / 'current.vp3t')
        page.set_input_files('#incident', files / 'incident')
    if proof:
        page.set_input_files('#receipt', files / 'proof')
    if save:
        page.check('#remember')
        for field in ['#phrase', '#confirm-phrase']:
            page.fill(field, phrase)
    if (files / '01.vp3u').exists():
        page.set_input_files('#open-changes', [files / '02.vp3u', files / '01.vp3u'])
    page.click('#open')


def review(page):
    page.locator('#tabs button').filter(has_text='Recording').first.click()
    panel = page.locator('#panel')
    expect(panel).to_contain_text('A new keys')
    expect(panel).not_to_contain_text('A first')
    page.locator('#tabs button').filter(has_text='Edition').first.click()
    expect(panel).to_contain_text('withdrawn')


def archive(browser, host, src, target):
    key = src / 'backup.vp3b'
    secret = (src / 'secret').read_text().strip()
    issues = []
    with site(host) as (origin, server), browser.new_context(viewport={'width': 390, 'height': 844}) as ctx:
        ctx.on('page', lambda tab: tab.on('pageerror', lambda e: issues.append(str(e))))
        p = ctx.new_page()
        p.goto(origin + '/vp3-player.php')
        open_files(p, src, key, secret, save=True)
        expect(p.locator('#verification')).to_contain_text('Backup unchecked')
        changes = [src / '01.vp3u', src / '02.vp3u'] if (src / '01.vp3u').exists() else []
        if changes:
            review(p)
        p.click('#close')
        card = p.locator('#library-list article')
        badge = card.locator('.backup-state')
        status = card.locator('small[role=status]')
        fields = card.locator('input[type=file]')

        def unlock(expected):
            p.click('#library-open')
            p.fill('#unlock-phrase', phrase)
            p.click('#unlock-library')
            expect(card).to_have_count(1)
            expect(badge).to_have_text(expected)
            expect(card).to_contain_text('Credential v1')

        def check(expected='Backup verified', current=None, witness=None, password=secret):
            if not card.locator('details').evaluate('(e)=>e.open'):
                card.locator('summary').click()
            records = [src / 'media.vp3', [src / 'root', src / 'snapshot.vp3t'], key,
                       src / current if current else [], src / 'incident' if witness else [], src / witness if witness else []]
            if changes:
                records.insert(3, changes)
            for i, record in enumerate(records):
                fields.nth(i).set_input_files(record)
            card.locator('input[type=password]').fill(password)
            card.get_by_text('Verify backup', exact=True).click()
            expect(status).to_contain_text(expected)
            expect(badge).to_have_text('Backup verified' if expected == 'Backup verified' else 'Backup unchecked')
            expect(card.locator('input[type=password]')).to_have_value('')

        def update(file):
            # Second tab imports a signed trust update. No album crosses tabs.
            peer = ctx.new_page()
            peer.goto(origin + '/vp3-player.php')
            peer.set_input_files('#proof', [src / 'root', src / 'snapshot.vp3t', src / file])
            peer.evaluate("""async()=>{
                const {records}=await import('/assets/vp3-player/recovery.mjs')
                const files=document.querySelector('#proof').files
                const [root,snapshot,current]=await Promise.all(Array.from(files,async f=>new Uint8Array(await f.arrayBuffer())))
                await records({root,snapshot},current)
            }""")
            peer.close()
            expect(badge).to_have_text('Backup unchecked')

        unlock('Backup unchecked')
        check()
        check('listener backup and secret', password='invalid')
        p.reload()
        unlock('Backup unchecked')
        check()
        card.get_by_text('Back up purchase', exact=True).click()
        expect(card.get_by_text('Save .vp3', exact=True)).to_be_visible()
        update('retired.vp3t')
        expect(card.locator('a[download]')).to_have_count(0)
        check('newer signed snapshot')
        check(current='retired.vp3t')
        update('current.vp3t')
        p.reload()
        unlock('Backup unchecked')
        check('independent proof', current='current.vp3t')
        check('independent proof', current='current.vp3t', witness='incident')
        check(current='current.vp3t', witness='proof')
        p.reload()
        unlock('Backup verified')
        card.get_by_text('Back up purchase', exact=True).click()
        expected = [('Save .vp3', 'media.vp3'), ('Save root', 'root'), ('Save snapshot', 'snapshot.vp3t'),
                    ('Save newer snapshot', 'current.vp3t'), ('Save incident statement', 'incident'),
                    ('Save independent proof', 'proof')]
        if changes:
            expected.extend([('Save update 1', '02.vp3u'), ('Save update 2', '01.vp3u')])
        expect(card.locator('a[download]')).to_have_count(len(expected))
        for label, name in expected:
            with p.expect_download() as event:
                card.get_by_text(label, exact=True).click()
            event.value.save_as(target / name)
            assert (target / name).read_bytes() == (src / name).read_bytes(), label
        assert not p.evaluate('secret=>JSON.stringify(localStorage).includes(secret)', secret)
        check('predates', current='retired.vp3t')
        p.reload()
        unlock('Backup unchecked')
        # An unsuccessful recheck preserves the sealed evidence and device grant.
        card.get_by_text('Back up purchase', exact=True).click()
        expect(card.get_by_text('Save independent proof', exact=True)).to_be_visible()
        card.get_by_text('Open album', exact=True).click()
        expect(p.locator('#verification')).to_contain_text('Saved access')
        expect(p.locator('#verification')).to_contain_text('Backup unchecked')
        assert not issues, issues


def restore(browser, host, src, target):
    path = target / 'Reader.html'
    env = dict(os.environ)
    env.pop('VP3_READER_HISTORY', None)
    path.write_bytes(subprocess.check_output(['php', '-r', '$_GET["offline"]=1;require "vp3-player.php";'],
                                             env=env, cwd=host))
    for proof in [False, True]:
        # Playwright's WebKit offline switch also disables reads from user-
        # selected local files (NotReadableError). Block all web requests and
        # service workers on both engines. Chromium also tests offline mode.
        # The retained reader's CSP prohibits network and remote scripts.
        webkit = browser.browser_type.name == 'webkit'
        with browser.new_context(offline=not webkit, service_workers='block') as fresh:
            fresh.route('http://**/*', lambda route: route.abort())
            fresh.route('https://**/*', lambda route: route.abort())
            requests = []
            failures = []
            fresh.on('request', lambda r: requests.append(r.url) if r.url.startswith('http') else None)
            p = fresh.new_page()
            p.on('pageerror', lambda e: failures.append(str(e)))
            p.goto(path.as_uri())
            expect(p.locator('#file')).to_be_enabled()
            open_files(p, target, src / 'backup.vp3b', (src / 'secret').read_text().strip(),
                       latest=True, proof=proof)
            if proof:
                expect(p.locator('#verification')).to_contain_text('verified')
                expect(p.locator('#album')).to_be_visible()
                if (target / '01.vp3u').exists():
                    review(p)
            else:
                expect(p.locator('#notice')).to_contain_text('independent proof')
                expect(p.locator('#album')).to_be_hidden()
            assert not failures and not requests, (failures, requests)


if __name__ == '__main__':
    parser = argparse.ArgumentParser()
    parser.add_argument('peer', type=Path)
    parser.add_argument('--engine', choices=['chromium', 'webkit'], default='chromium')
    parser.add_argument('--owner-qa', type=Path, help='Directory from vp3m-updates.mjs --export-owner-qa')
    args = parser.parse_args()
    with tempfile.TemporaryDirectory() as temp, sync_playwright() as pw:
        src = Path(temp) / 'fixture'
        if not args.owner_qa:
            subprocess.run(['node', 'tests/vp3m-recovery-trust-fixture.mjs', str(src)], cwd=ROOT, check=True)
        options = {'executable_path': os.getenv('CHROMIUM_EXECUTABLE')} if args.engine == 'chromium' else {}
        with getattr(pw, args.engine).launch(**options) as browser:
            for i, (host, peer) in enumerate([(ROOT, args.peer.resolve()), (args.peer.resolve(), ROOT)]):
                target = Path(temp) / str(i)
                if args.owner_qa:
                    src = args.owner_qa.resolve() / ('VP3' if i == 0 else 'Stoneward')
                    assert (src / '01.vp3u').is_file() and (src / '02.vp3u').is_file()
                target.mkdir()
                archive(browser, host, src, target)
                restore(browser, peer, src, target)
                print('PASS', args.engine, host.name, 'to', peer.name,
                      'failed recheck, rotation, incident, witness, export, rollback, isolated restore', flush=True)
