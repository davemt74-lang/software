"""Check both test copies and every interactive case without a server."""
import os
from pathlib import Path
import re
import sys
from playwright.sync_api import sync_playwright, expect

source = Path(sys.argv[1]).resolve(strict=True)
with sync_playwright() as pw:
    for engine in ['chromium','webkit']:
        binary = os.environ.get('CHROMIUM_EXECUTABLE') if engine == 'chromium' else None
        browser = getattr(pw, engine).launch(executable_path=binary)
        page = browser.new_page(viewport=dict(width=375, height=890))
        errors = []
        page.on('pageerror', lambda e: errors.append(str(e)))
        page.route(re.compile('^https?://'),lambda r: (errors.append('network'),r.abort()))
        page.goto(source.as_uri())
        for i,case in enumerate(['normal','local','wrong','device','factory','photo','seal']):
            if i:
                page.locator('#case').select_option(case)
                page.locator('#run').click()
            expect(page.locator('#summary')).to_contain_text('2 of 2 passed',timeout=15000)
            assert page.locator('article').count()==2 and not errors
            assert page.evaluate('document.documentElement.scrollWidth <= innerWidth')
            print('PASS',engine,case,flush=True)
        browser.close()
