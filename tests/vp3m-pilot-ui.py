"""The standalone practice studio must route by bytes before consulting a .key."""
import os
import re
from pathlib import Path

from playwright.sync_api import expect, sync_playwright

STUDIO = Path(__file__).resolve().parents[1] / 'vp3-edition.html'


def framing(version=1, directory=17, end=146, personal=False):
    # Public framing only. These zero bytes have no seal or valid media.
    head = b'VP3M\r\n\x1a\n' + bytes([version, 0, 0, 0])
    head += directory.to_bytes(4, 'big') + end.to_bytes(8, 'big') + bytes(24)
    return head + bytes(98) + (b'VP3L\1\0\0\0' + bytes(65528) if personal else b'')


def exercise(browser):
    # WebKit offline mode also blocks file://. Deny network requests explicitly.
    context = browser.new_context(offline=browser.browser_type.name == 'chromium', service_workers='block')
    context.route(re.compile('^https?://'), lambda route: route.abort('internetdisconnected'))
    page = context.new_page()
    errors = []
    context.on('request', lambda req: errors.append(req.url) if req.url.startswith(('http:', 'https:')) else None)
    page.on('pageerror', lambda error: errors.append(str(error)))
    page.goto(STUDIO.as_uri())
    page.evaluate("""() => {
        window.keyReads = 0;
        const read = File.prototype.text;
        File.prototype.text = function () { window.keyReads++; return read.call(this); };
    }""")
    message = page.locator('#status')

    def choose(field, body, name='test.vp3'):
        page.locator('#' + field).set_input_files(
            dict(name=name, mimeType='application/octet-stream', buffer=body))

    def submit(form, expected):
        page.evaluate("document.querySelector('#status').textContent = ''")
        page.locator('#' + form + ' button').click()
        expect(message).to_contain_text(expected)
        expect(page.locator('#player')).to_be_hidden()
        expect(page.locator('audio[src], #downloads a')).to_have_count(0)

    choose('file', framing(), 'renamed.mp3')
    submit('open', 'VP3M 1.0 header')
    choose('key', b'0' * 64, 'test.key')
    for body, expected in [
        (framing(personal=True), 'VP3M 1.0 header'),
        (framing(version=2), 'Unsupported VP3M version'),
        (framing(end=(1 << 32) + 146), 'Invalid VP3M framing'),
        (framing(directory=16), 'Invalid VP3M framing'),
        (framing()[:-1], 'Invalid VP3M framing'),
        (framing(personal=True)[:146] + bytes(65536), 'Invalid VP3M framing'),
        (b'VP3P\2' + bytes(65), 'Unsupported file'),
        (b'PK\x03\x04' + bytes(65), 'Unsupported file'),
    ]:
        choose('file', body)
        submit('open', expected)
    page.locator('[data-mode=check]').click()
    choose('original', framing())
    choose('copy', framing())
    submit('check', 'VP3M 1.0 header')
    choose('original', b'VP3P\1' + bytes(65))
    submit('check', 'VP3M 1.0 header')
    assert not page.evaluate('window.keyReads') and not errors
    context.close()


if __name__ == '__main__':
    with sync_playwright() as pw:
        for engine in ('chromium', 'webkit'):
            executable = os.getenv('CHROMIUM_EXECUTABLE') if engine == 'chromium' else None
            browser = getattr(pw, engine).launch(executable_path=executable)
            try:
                exercise(browser)
                print('PASS', engine, 'Listen and Verify inspect VP3M framing without reading practice keys')
            finally:
                browser.close()
