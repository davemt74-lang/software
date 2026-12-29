"""Verify the ownership disclosures in the local studio and its saved reader."""
import os
import re
import tempfile
import wave
from pathlib import Path

from playwright.sync_api import expect, sync_playwright


STUDIO = Path(__file__).resolve().parents[1] / 'vp3-edition.html'


def check_disclosures(page, width):
    page.set_viewport_size({'width': width, 'height': 812})
    expect(page.locator('h1 + p')).to_contain_text('Sales and activation are disabled')
    guide = page.locator('#ownership')
    summary = guide.locator('summary')
    expect(summary).to_have_text('Future VP3 and Stoneward purchases')
    expect(guide).to_have_js_property('open', False)
    summary.focus()
    summary.press('Enter')
    expect(guide).to_have_js_property('open', True)
    assert page.evaluate('document.documentElement.scrollWidth <= innerWidth')
    assert summary.bounding_box()['height'] >= 44
    for term in (
        'private listener profile', 'A VP3 account is optional', 'Claim once online',
        'Unused claims', 'payer keeps the invoice', 'recipient claims the album',
        'Collector USB', 'offline first use', 'complete duplicate',
        'protected owner backup (.vp3b)', 'unlock secret separately',
        'after both stores close', 'recovery impossible', 'No renewal',
        'only to connected services', 'download and vinyl rights stay separate',
        'billing, delivery and refunds', 'VP3 issues each standard copy',
        'no selling or manufacturing rights',
    ):
        expect(guide).to_contain_text(term)
    expect(guide.locator('a, button, input, form')).to_have_count(0)
    summary.click()
    expect(guide).to_have_js_property('open', False)
    expect(page.locator('#make')).to_be_visible()
    expect(page.locator('#title')).to_have_value('Private rehearsal')
    expect(page.locator('#downloads')).to_be_empty()


def profile(page, temporary=False):
    status = 'Temporary · storage unavailable' if temporary else 'Saved in this browser'
    expect(page.locator('#profile-state')).to_have_text(status)
    expect(page.locator('#profile-values')).to_be_hidden()
    page.locator('#profile summary').click()
    expect(page.locator('#profile-values')).to_be_visible()
    pair = page.locator('#profile-values code').all_text_contents()
    assert len(set(pair)) == len(pair) == 2
    assert all(re.fullmatch('[0-9a-f]{32}', item) and int(item, 16) for item in pair)
    assert page.evaluate('document.documentElement.scrollWidth <= innerWidth')
    page.locator('#profile summary').click()
    return pair


def export_files(page, folder, pair):
    track = folder / 'fixture.wav'
    with wave.open(str(track), 'wb') as audio:
        audio.setparams((1, 2, 44100, 0, 'NONE', 'uncompressed'))
        audio.writeframes(bytes(22050))
    page.locator('#songs').set_input_files(track)
    page.locator('#rights').check()
    page.locator('#make button').click()
    expect(page.locator('#status')).to_contain_text('Save both files')
    for selector, suffix in (('#reader', 'html'), ('#downloads a[download$=".vp3"]', 'vp3'),
                             ('#downloads a[download$=".key"]', 'key')):
        with page.expect_download() as pending:
            page.locator(selector).click()
        path = folder / ('saved-reader.' + suffix)
        pending.value.save_as(path)
        data = path.read_bytes()
        assert data
        for item in pair:
            assert item not in pending.value.suggested_filename
            assert item.encode() not in data and bytes.fromhex(item) not in data


def exercise(browser):
    with tempfile.TemporaryDirectory() as temp:
        reader = Path(temp) / 'saved-reader.html'
        requests, errors, messages = [], [], []
        prior = set()
        for path, blocked in ((STUDIO, False), (reader, False), (reader, True)):
            context = browser.new_context(service_workers='block')
            if blocked:
                context.add_init_script("""Object.defineProperty(window, 'indexedDB', {
                    get() { throw new DOMException('Blocked', 'SecurityError') }
                })""")
            context.route(re.compile('^https?://'), lambda route: route.abort())
            context.on('request', lambda req: requests.append(req.url)
                       if req.url.startswith(('http:', 'https:')) else None)
            context.on('console', lambda msg: messages.append(msg.text))
            page, second = context.new_page(), context.new_page()
            for tab in (page, second):
                tab.on('pageerror', lambda exc: errors.append(str(exc)))
                tab.goto(path.as_uri(), wait_until='commit')
            page.set_viewport_size({'width': 320, 'height': 812})
            first = profile(page, blocked)
            assert prior.isdisjoint(first)
            other = profile(second, blocked)
            page.reload()
            again = profile(page, blocked)
            if blocked:
                assert set(first).isdisjoint(other + again)
            else:
                assert first == other == again
            prior.update(first + other + again)
            expect(page.locator('#title')).to_have_value('')
            page.locator('[data-mode=make]').click()
            expect(page.locator('#profile')).to_be_hidden()
            page.locator('#title').fill('Private rehearsal')
            for width in (320, 375, 1200):
                check_disclosures(page, width)
            if path == STUDIO:
                export_files(page, Path(temp), first)
            context.close()
        assert not requests and not errors
        assert not any(item in message for item in prior for message in messages)


if __name__ == '__main__':
    with sync_playwright() as pw:
        for engine in ('chromium', 'webkit'):
            executable = os.environ.get('CHROMIUM_EXECUTABLE') if engine == 'chromium' else None
            browser = getattr(pw, engine).launch(executable_path=executable)
            try:
                exercise(browser)
                print('PASS', engine, 'terms, 320/375/1200, keyboard, reload, tabs, blocked storage, private exports')
            finally:
                browser.close()
