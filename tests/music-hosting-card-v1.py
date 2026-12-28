"""Exercise the actual Chat component with simulated, owner-authorized activity receipts."""
from pathlib import Path
from playwright.sync_api import sync_playwright
import os, time
root=Path(__file__).resolve().parents[1]
with sync_playwright() as pw:
    for width in [1320,375]:
        browser=pw.chromium.launch(executable_path=os.environ.get('CHROMIUM_EXECUTABLE','/usr/bin/chromium'),args=['--no-sandbox'])
        page=browser.new_page(viewport={'width':width,'height':850},is_mobile=width==375)
        errors=[]
        page.on('pageerror',lambda err:errors.append(str(err)))
        page.route('**/*',lambda req:req.fulfill(content_type='text/html',body='<meta name="viewport" content="width=device-width"><main id="thread"></main>'))
        page.goto('https://vp3.example.invalid/chat.php')
        page.add_style_tag(path=root/'music-hosting-chat-v1.css')
        page.add_script_tag(path=root/'music-hosting-chat-v1.js')
        record=dict(message_id=12,workspace_id=24,updated_ms=int(time.time()*1000),uploading='Test <img onerror=x>',site='artist.example.com',songs=[])
        page.route('**/api/music-hosting-activity-v1.php',lambda r:r.fulfill(json=dict(ok=True,cards=[record] if record else [],version='rev')))
        page.evaluate("""() => {
           const thread=document.querySelector('main');
           window.controller=VP3HostingChatV1({scope:()=>({conversation:2,agent:5,owner:11,revision:1,csrf_token:'fixture'}),thread,append:id=>{
              const el=document.createElement('article');
              el.dataset.chatMessageId=id;
              el.innerHTML='<div class="message-body"></div>';
              thread.append(el);return el;
           }});return controller.refresh(true)
        }""")
        page.wait_for_selector('.vh-live')
        assert page.locator('img').count()==0
        record.update(uploading='',songs=[dict(title='Recording '+str(i),stage='active' if i<41 else 'connected') for i in range(43)])
        page.evaluate('controller.refresh(true)')
        page.wait_for_selector('summary')
        assert page.locator('.vh-counts strong').all_text_contents()==['43','43','41']
        page.locator('summary').click()
        assert page.locator('li').count()==43
        page.locator('input').fill('Recording 42')
        assert page.locator('li').count()==1
        record['songs'][-1]['stage']='active'
        page.evaluate('controller.refresh(true)')
        assert page.locator('li:visible').count()==1 and 'VP3 only' in page.locator('li:visible').inner_text()
        assert page.locator('article').count()==1 and page.evaluate('document.body.scrollWidth<=innerWidth')
        record.clear()
        page.evaluate('controller.refresh(true)')
        assert not page.locator('.vp3-host-card').count() and not errors,errors
        print('PASS',width,'live transfer, 43 titles, counts, escaping, search, refresh, no duplicates, removal')
        browser.close()
