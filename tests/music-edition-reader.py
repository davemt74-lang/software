"""Exercise the actual saved reader in disconnected, clean browser profiles.

Run with Python 3 and Playwright Chromium and WebKit installed. Set
CHROMIUM_EXECUTABLE to use a separately installed Chromium build.
"""
import hashlib
import os
import re
from pathlib import Path
import shutil
import tempfile
import wave

from playwright.sync_api import expect, sync_playwright


SOURCE = Path(__file__).resolve().parents[1] / 'vp3-edition.html'


def silent_track(path, samples):
    with wave.open(str(path), 'wb') as out:
        out.setparams((1, 2, 44100, 0, 'NONE', 'uncompressed'))
        out.writeframes(bytes(samples * 2))
    return path


def save(locator, folder, suffix):
    with locator.page.expect_download() as pending:
        locator.click()
    download = pending.value
    assert download.suggested_filename.endswith(suffix)
    target = folder / download.suggested_filename
    download.save_as(target)
    assert target.stat().st_size > 0
    return target


def make(page, folder, tracks):
    page.locator('[data-mode=make]').click()
    page.locator('#title').fill(f'Silent study · {len(tracks)}')
    page.locator('#notes').fill('Offline fixture <b>silent</b>')
    page.locator('#songs').set_input_files(tracks)
    page.locator('#rights').check()
    page.locator('#make button').click()
    expect(page.locator('#status')).to_contain_text('Save both files')
    edition = save(page.locator('#downloads a[download$=".vp3"]'), folder, '.vp3')
    key = save(page.locator('#downloads a[download$=".key"]'), folder, '.key')
    assert key.stem == edition.stem
    return edition, key


def disconnected(browser, reader, errors, requests):
    # WebKit's offline emulator blocks file:// itself. Deny HTTP(S) at the
    # browser boundary on both engines and also emulate offline on Chromium.
    context = browser.new_context(offline=browser.browser_type.name == 'chromium',
                                  service_workers='block')
    context.route(re.compile('^https?://'), lambda route: route.abort('internetdisconnected'))
    context.on('request', lambda req: requests.append(req.url)
               if req.url.startswith(('https:', 'http:')) else None)
    page = context.new_page()
    page.set_default_timeout(9000)
    page.on('pageerror', lambda error: errors.append(str(error)))
    page.goto(reader.as_uri())
    expect(page.locator('#player')).to_be_hidden()
    expect(page.locator('#title')).to_have_value('')
    return page


def playback(page, edition, key, wrong, tracks):
    player = page.locator('#player')
    notice = page.locator('#status')
    page.locator('[data-mode=open]').click()
    page.locator('#file').set_input_files(edition)
    page.locator('#key').set_input_files(wrong)
    page.locator('#open button').click()
    expect(notice).to_contain_text('matching key')
    expect(player).to_be_hidden()
    expect(page.locator('#list button')).to_have_count(0)
    page.locator('#key').set_input_files(key)
    page.locator('#open button').click()
    expect(notice).to_contain_text('Edition opened')
    expect(player).to_be_visible()
    expect(page.locator('#release')).to_have_text(f'Silent study · {len(tracks)}')
    expect(page.locator('#credits')).to_have_text('Offline fixture <b>silent</b>')
    expect(page.locator('#credits b')).to_have_count(0)
    buttons = page.locator('#list button')
    expect(buttons).to_have_text([f'{i} · {p.name}' for i, p in enumerate(tracks, 1)])
    page.evaluate("""() => {
        if (!window.playedTracks) {
            document.querySelector('audio').addEventListener('ended', () => {
                playedTracks.push(document.querySelector('#list .active').textContent);
            }, {capture:true});
        }
        window.playedTracks = [];
    }""")
    buttons.first.click()
    page.wait_for_function("() => document.querySelector('audio').currentTime > 0")
    page.wait_for_function("n => playedTracks.length === n", arg=len(tracks))
    assert page.evaluate('playedTracks') == buttons.all_text_contents()
    page.locator('#close').click()
    expect(player).to_be_hidden()
    assert page.locator('audio').get_attribute('src') is None


def verify(page, original, folder):
    copy = folder / 'read-back.vp3'
    shutil.copyfile(original, copy)
    page.locator('[data-mode=check]').click()
    page.locator('#original').set_input_files(original)
    page.locator('#copy').set_input_files(copy)
    page.locator('#check button').click()
    notice = page.locator('#status')
    expect(notice).to_contain_text('All bytes match')
    expect(notice).to_contain_text(hashlib.sha256(original.read_bytes()).hexdigest())
    changed = folder / 'changed.vp3'
    raw = bytearray(copy.read_bytes())
    raw[-1] ^= 1
    changed.write_bytes(raw)
    page.locator('#copy').set_input_files(changed)
    page.locator('#check button').click()
    expect(notice).to_contain_text('Files differ')


def exercise(browser, folder):
    errors, requests = [], []
    # The original page is fulfilled in memory. The saved copy must work after
    # that entire browser context has closed, with no server or browser cache.
    original = browser.new_context(accept_downloads=True)
    url = 'https://edition.invalid/vp3-edition.html'
    original.route('**/*', lambda route: route.fulfill(path=SOURCE, content_type='text/html')
                   if route.request.url == url else route.abort())
    page = original.new_page()
    page.goto(url)
    reader = save(page.locator('#reader'), folder, '.html')
    original.close()

    page = disconnected(browser, reader, errors, requests)
    tracks = [silent_track(folder / f'silence-{i}.wav', 22050 + i * 4410) for i in range(3)]
    single = make(page, folder, tracks[:1])
    triple = make(page, folder, tracks)
    page.context.close()

    page = disconnected(browser, reader, errors, requests)
    playback(page, *single, triple[1], tracks[:1])
    playback(page, *triple, single[1], tracks)
    verify(page, triple[0], folder)
    page.context.close()
    assert not requests, requests
    assert not errors, errors


if __name__ == '__main__':
    with sync_playwright() as pw:
        for engine in ('chromium', 'webkit'):
            executable = os.environ.get('CHROMIUM_EXECUTABLE') if engine == 'chromium' else None
            browser = getattr(pw, engine).launch(executable_path=executable)
            try:
                with tempfile.TemporaryDirectory() as folder:
                    exercise(browser, Path(folder))
                print('PASS', engine, 'offline reader, one and three tracks, key mismatch, playback, readback', flush=True)
            finally:
                browser.close()
