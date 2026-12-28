"""Exercise the actual Chat component with simulated, owner-authorized activity receipts."""
from pathlib import Path
from playwright.sync_api import sync_playwright
import os, time, base64
root=Path(__file__).resolve().parents[1]
with sync_playwright() as pw:
    for width in [1320,375]:
        browser=pw.chromium.launch(executable_path=os.environ.get('CHROMIUM_EXECUTABLE','/usr/bin/chromium'),args=['--no-sandbox'])
        page=browser.new_page(viewport={'width':width,'height':850},is_mobile=width==375)
        errors=[]
        page.on('pageerror',lambda err:errors.append(str(err)))
        page.route('**/*',lambda req:req.fulfill(content_type='text/html',body='<meta name="viewport" content="width=device-width"><main id="thread"></main>'))
        page.goto('https://vp3.example.invalid/chat.php')
        page.add_style_tag(path=root/'chat.css')
        page.add_style_tag(content='body {overflow:auto;display:block;background:#f4f6fb;margin:0;padding:12px} main{max-width:700px} .message-body {min-width:0}')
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
        assert page.locator('.vh-art').first.evaluate('el=>el.offsetWidth>=44 && el.offsetHeight>=44')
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
        image='iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII='
        page.route('**/artist-music-image.php?*',lambda r:r.fulfill(content_type='image/png',body=base64.b64decode(image)))
        record.update(uploading='Travel',preview=dict(phase='syncing',artist='Studio',album='Night',track_number=1,
            duration_seconds=202,artwork='album',thumbnail='data:image/png;base64,'+image))
        for i,song in enumerate(record['songs']):
            song.update(album='Night' if i<41 else 'River',album_id=22 if i<41 else 23,track_id=i+1,album_photo=7,
                track_number=41-i if i<41 else i-40,artist='Studio',duration_seconds=202,genre='Pop',release_date='2026-12-01',
                song_photo=12 if i==0 else 0,artwork='song' if i==0 else 'album',isrc='US1232600042' if i==0 else '')
        page.evaluate('controller.refresh(true)')
        assert page.locator('.vh-current img').get_attribute('src').startswith('data:image/png;base64,')
        assert page.locator('.vh-live').inner_text()=='Syncing'
        assert page.locator('input').input_value()=='Recording 42'
        page.locator('input').fill('')
        page.get_by_role('button',name='Albums (2)').click()
        assert page.locator('.vh-group').count()==2
        page.locator('.vh-group>summary').first.click()
        page.wait_for_selector('.vh-group li')
        assert page.locator('.vh-group li').count()==41
        assert page.locator('.vh-group li strong').first.inner_text()=='Recording 40'
        assert 'type=album&id=22' in page.locator('.vh-group li img').first.get_attribute('src')
        assert 'type=track&id=1&' in page.locator('.vh-group li').last.locator('img').first.get_attribute('src')
        assert 'type=album&id=22' in page.locator('.vh-group li').last.locator('img').last.get_attribute('src')
        record.update(uploading='',preview=None)
        page.evaluate('controller.refresh(true)')
        assert page.locator('.vh-group[open] li').count()==41
        page.get_by_role('button',name='Songs (43)').click()
        page.locator('input').fill('US1232600042')
        assert page.locator('li').count()==1 and 'Song artwork' in page.locator('li').inner_text()
        page.locator('details>summary').first.click()
        assert '3:22' in page.locator('.vh-latest').inner_text()
        assert page.evaluate('document.body.scrollWidth<=innerWidth')
        if os.environ.get('CARD_CAPTURE'):page.locator('.vp3-host-card').screenshot(path=os.environ['CARD_CAPTURE']+str(width)+'.png')
        # A stale, absent feed message rehydrates once without autoplay. Keep the site view separate.
        record.update(updated_ms=int(time.time()*1000)-310000,batches=[
            dict(id="one",tracks=[42],stage="uploaded",count=1,at=130000),
            dict(id="mixed",tracks=[1,43,41],stage="uploaded",count=3,at=100000)])
        page.locator('main').evaluate('e=>e.replaceChildren()')
        page.evaluate('controller.refresh(true)')
        assert page.locator('audio').evaluate('a=>a.paused&&a.src.endsWith("track=42")')
        assert page.locator('.vh-queue').is_hidden()
        page.locator('.vh-batch select').select_option('mixed')
        ids=lambda:page.locator('.vh-queue option').evaluate_all('items=>items.map(x=>Number(x.value))')
        assert ids()==[1,43,41],ids()
        page.locator('details>summary').first.click()
        page.get_by_role('button',name='Albums (2)').click()
        page.locator('.vh-group>summary').first.click()
        page.locator('.vh-group .vh-pick').first.click()
        assert ids()==[41,1],ids()
        page.evaluate('controller.refresh(true)')
        assert ids()==[41,1] and page.locator('.vp3-host-card').count()==1
        page.locator('.vh-batch select').select_option('all')
        assert len(ids())==43 and page.evaluate('document.body.scrollWidth<=innerWidth')
        print('PASS',width,'old card, one song, mixed batch order, isolated album queue and full catalog')
        def history(r):
            if 'history_page=' not in r.request.post_data:
                return r.fallback()
            n=2 if 'history_page=2' in r.request.post_data else 1
            r.fulfill(json=dict(ok=True,total=21,events=[dict(stage="synced",title="Page "+str(n),at=10000,current="active")]))
        page.route('**/api/music-hosting-activity-v1.php',history)
        page.get_by_role('button',name='Activity history').click()
        page.get_by_role('button',name='Older').click()
        page.wait_for_function("document.querySelector('.vh-history li strong')?.textContent==='Page 2'")
        assert page.locator('.vh-history li').inner_text().endswith('Now VP3 only')
        record.clear()
        page.evaluate('controller.refresh(true)')
        assert not page.locator('.vp3-host-card').count() and not errors,errors
        requests=[]
        def fail(r):
            requests.append(1)
            r.fulfill(status=429,headers={'Retry-After':'60'},body='Wait')
        page.route('**/api/music-hosting-activity-v1.php',fail)
        page.evaluate('controller.refresh(true)')
        page.evaluate('controller.refresh(true)')
        assert len(requests)==1
        page.evaluate('Date.now=()=>new Date().getTime()+65000')
        page.route('**/api/music-hosting-activity-v1.php',lambda r: (requests.append(1),r.fulfill(status=403,body='Forbidden'))[-1])
        page.evaluate('controller.refresh(true)')
        page.evaluate('controller.refresh(true)')
        assert len(requests)==2
        print('PASS',width,'Retry-After and HTML access denial')
        print('PASS',width,'live transfer, 43 titles, counts, escaping, search, sync, albums, cover fallback, order, selection retention, removal')
        browser.close()
