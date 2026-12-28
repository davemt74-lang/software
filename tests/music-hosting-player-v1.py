"""Use silent local audio and test both versions of the Main Feed music card."""
from pathlib import Path
from playwright.sync_api import sync_playwright, expect
import os, time, wave, io
root=Path(__file__).resolve().parents[1]
buf=io.BytesIO()
with wave.open(buf,'wb') as f:
    f.setparams((1,2,8000,0,'NONE','not compressed'))
    f.writeframes(bytes(16000*4))
samples=buf.getvalue()
def exercise(browser,width):
    page=browser.new_page(viewport=dict(width=width,height=820),is_mobile=width==375)
    errors=[];plays=[]
    page.on('pageerror',lambda e:errors.append(str(e)))
    page.set_default_timeout(5500)
    access=True
    songs=[dict(track_id=31,stage='uploaded',title='First song',artist='Singer',album='Demo',duration_seconds=4)]
    def route(r):
        url=r.request.url
        if url.endswith('/chat.php'):
            return r.fulfill(content_type='text/html',body='<meta name="viewport" content="width=device-width"><main id="thread"></main>')
        if url.endswith('/api/music-hosting-activity-v1.php'):
            if not access:return r.fulfill(status=403,content_type='text/html',body='Denied')
            return r.fulfill(json=dict(ok=True,version='1',cards=[dict(message_id=7,workspace_id=24,updated_ms=int(time.time()*1000),site='artist.test',songs=songs)]))
        if '/artist-track-audio.php?track=' in url:
            plays.append(url.split('=')[-1])
            if plays[-1]=='33':return r.fulfill(status=403,body='Forbidden')
            start=int(r.request.headers.get('range','bytes=0-').split('=')[-1].split('-')[0])
            end=r.request.headers.get('range','bytes=0-').split('-')[-1]
            last=min(len(samples)-1,int(end) if end else len(samples)-1)
            return r.fulfill(status=206,headers={'Accept-Ranges':'bytes','Content-Range':f'bytes {start}-{last}/{len(samples)}','Content-Type':'audio/wav'},body=samples[start:last+1])
        return r.abort()
    page.route('**/*',route)
    page.goto('https://vp3.example.invalid/chat.php')
    page.add_style_tag(path=root/'chat.css')
    page.add_style_tag(content='body{display:block;margin:0;padding:12px;overflow:auto} main{max-width:680px}')
    page.add_style_tag(path=root/'music-hosting-chat-v1.css')
    page.add_script_tag(path=root/'music-hosting-chat-v1.js')
    page.evaluate("""() => {
      const thread=document.querySelector('main');
      window.host=VP3HostingChatV1({thread,scope:()=>({owner:1,agent:0,revision:1,conversation:2,csrf_token:'fixture'}),
        append:id=>{const card=document.createElement('article');card.dataset.chatMessageId=id;
        card.innerHTML='<div class="message-body"></div>';thread.append(card);return card;}});
      return host.refresh(true);
    }""")
    player=page.locator('.vh-player audio')
    expect(player).to_be_visible()
    expect(page.locator('.vh-queue')).to_be_hidden()
    assert player.evaluate('a=>a.controls && a.paused && a.preload==="none" && a.offsetWidth>190')
    page.wait_for_timeout(220)
    assert not plays,plays
    # A user's Play gesture is the first audio request.
    player.evaluate("a=>{window.first=a;return a.play()}")
    page.wait_for_function("first.currentTime>0.1")
    songs.append(dict(songs[0],track_id=32,title='Second song'))
    page.evaluate('host.refresh(true)')
    assert player.evaluate("a=>a===first && !a.paused && a.currentTime>0")
    expect(page.locator('.vh-queue')).to_be_visible()
    expect(page.locator('.vh-queue option')).to_have_count(2)
    assert page.evaluate('document.body.scrollWidth<=innerWidth')
    player.evaluate('a=>a.currentTime=3.8')
    page.wait_for_function("document.querySelector('audio').src.endsWith('track=32') && !document.querySelector('audio').paused")
    page.get_by_role('button',name='Previous song').click()
    page.wait_for_function("document.querySelector('audio').src.endsWith('track=31') && !document.querySelector('audio').paused")
    page.locator('select').select_option('32')
    page.wait_for_function("document.querySelector('audio').src.endsWith('track=32') && !document.querySelector('audio').paused")
    page.locator('summary').first.click()
    page.locator('[data-vh-track="31"]').click()
    expect(player).to_have_attribute('aria-label','Play First song')
    songs.append(dict(songs[0],track_id=33,title='Denied'))
    page.evaluate('host.refresh(true)')
    page.locator('select').select_option('33')
    expect(page.locator('.vh-playback-error')).to_be_visible()
    count=plays.count('33')
    page.wait_for_timeout(400)
    assert count>0 and plays.count('33')==count
    page.locator('select').select_option('32')
    page.wait_for_function("!document.querySelector('audio').paused")
    page.evaluate("window.lastAudio=document.querySelector('audio'); true")
    access=False
    page.evaluate('host.refresh(true)')
    assert page.evaluate("lastAudio.paused&&!lastAudio.hasAttribute('src')&&!document.querySelector('.vp3-host-card')")
    assert not errors,errors
    print('PASS',width,'user play, no prefetch, playlist, live refresh, seek, automatic advance, previous, pick, denial, recovery, revoke')
    page.close()
with sync_playwright() as pw:
    for engine,width in [('chromium',1320),('webkit',375)]:
        b=pw[engine].launch(**(dict(executable_path=os.getenv('CHROMIUM_EXECUTABLE','/usr/bin/chromium'),args=['--no-sandbox']) if engine=='chromium' else {}))
        try:exercise(b,width)
        finally:b.close()
