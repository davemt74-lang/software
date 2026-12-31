"""Test guest backup interoperability across Chromium and WebKit, fully offline."""
import json
import os
from pathlib import Path
import secrets
import subprocess
from tempfile import TemporaryDirectory
from urllib.parse import urlsplit
from playwright.sync_api import sync_playwright

root = Path(__file__).resolve().parents[1]
worker = root/'tools/vp3m/dispatch.mjs'
base = 'https://fixture.invalid/'


def resources(route):
    request = route.request
    name = urlsplit(request.url).path.lstrip('/')
    if request.url == base:
        route.fulfill(content_type='text/html', body='<!doctype html><title>Test listener</title>')
    elif request.url.startswith(base) and name in {
        'vp3m-guest.mjs', 'vp3m/owner.mjs', 'vp3m/wire.mjs', 'vp3m/trust.mjs',
        'vp3m/noble-edwards.mjs'
    }:
        route.fulfill(content_type='text/javascript', body=(root/'assets'/name).read_text())
    else:
        route.abort()


def challenge(recipient):
    with TemporaryDirectory() as job:
        payload = dict(environment='test', unit=secrets.token_hex(16), recipient=recipient)
        (Path(job)/'input.json').write_text(json.dumps(payload))
        response = subprocess.check_output(['node', worker, 'challenge', job], text=True, timeout=30)
        return json.loads(response)


def profile(page, saved):
    page.route('**/*', resources)
    page.goto(base)
    result = page.evaluate("""async saved=>{
        const client = await import('/vp3m-guest.mjs')
        const owner = saved
            ? await client.recoverGuest(new File([Uint8Array.from(saved.backup)], 'owner.vp3b'), saved.secret)
            : await client.createGuest()
        window.replyTo = c=>client.answerGuest(owner,c)
        return {...owner,backup:Array.from(owner.backup)}
    }""", saved)
    if saved:
        assert saved == result
    data = challenge(result['recipient'])
    proof = page.evaluate('c=>window.replyTo(c)', data['challenge'])
    assert proof == data['expected']
    assert page.evaluate("""async c=>{
        try { await window.replyTo({...c,unit:'f'.repeat(32)}) }
        catch { return true }
        return false
    }""", data['challenge'])
    page.close()
    return result


with sync_playwright() as p:
    opts = {'executable_path': os.environ['CHROMIUM_EXECUTABLE']} if os.getenv('CHROMIUM_EXECUTABLE') else {}
    with p.chromium.launch(**opts) as chromium, p.webkit.launch() as webkit:
        for writer, reader in [(chromium, webkit), (webkit, chromium)]:
            guest = profile(writer.new_page(), None)
            profile(reader.new_page(), guest)
            print('PASS', writer.browser_type.name, 'to', reader.browser_type.name,
                  'guest backup recovery, fresh proof and rejected alternate unit')
