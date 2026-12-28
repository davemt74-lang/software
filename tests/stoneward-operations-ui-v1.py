"""Owner dashboard widget on both browser engines with a controlled HTTP contract."""
import os
from pathlib import Path
from playwright.sync_api import sync_playwright

root = Path(__file__).resolve().parents[1]

def check(browser, width):
    page = browser.new_page(viewport={'width':width,'height':900},timezone_id="America/Phoenix")
    page.set_default_timeout(6000)
    errors,actions=[],[]
    page.on('pageerror',lambda e: errors.append(str(e)))
    page.on('dialog',lambda d: d.accept())
    record=dict(origin='https://artist.example.com',workspace=24,grant='ab'*16,site_id='input',
                revision=5,scopes='audience,health,music,store,vinyl',status='pending',pending=0,duplicates=0,
                incomplete=['music'],verified=1798494000,reports=[],contact=1798494000,
                metrics=dict(accounts=46,hosted=41,requests_open=1,db_ok=1,open_orders=8),
                recent=[dict(type='vinyl_request',label='A & B',at=1798494000),
                        dict(type='purchase',amount=1299,currency='USD',at=1798494000)])
    def route(r):
        path=r.request.url
        if path.endswith('/ops'):
            body=r.request.post_data_json
            assert body['owner']==11 and body['csrf']=='test'
            actions.append(body['action'])
            if body['action'] in ('approve','schedule'):
                assert body['grant']==record['grant']
                record.update(status='partial',settings=body)
                if body['action']=='approve':
                    record.update(pending_scopes=['audience','health','music','store','vinyl'],request_seq=9,
                                  worker=1798494000,source='worker',releases=[dict(ref='ab'*32,label='Public release',open=4,paid=3,blocked=1)])
            if body['action']=='decline_change':
                assert body['request_seq']==9 and body['requested_scopes']==record['pending_scopes']
                record.update(pending_scopes=[])
            r.fulfill(json=dict(ok=True,owner=11,sites=[] if body['action']=='revoke' else [record]))
        elif path.endswith('/sites'):
            r.fulfill(json=dict(ok=True,connections=[],providers={'stoneward':True}))
        else:
            r.fulfill(content_type='text/html',body="""<!doctype html><meta name="viewport" content="width=device-width">
            <div id="chatToolsContent"></div><script>window.VP3_CONNECTED_GELATO_V1={ownerUserId:11,csrf:'test',endpoint:'/sites',operationsEndpoint:'/ops'};
            window.STONEFELLOW_CHAT={userId:11};</script>""")
    page.route('https://local.test/**',route)
    page.goto('https://local.test/')
    page.add_style_tag(path=str(root/'chat-tools.css'))
    page.add_script_tag(path=str(root/'chat-connected-sites-v1.js'))
    assert not actions
    page.locator('.vp3-connected-sites').evaluate('(d)=>d.open=true')
    panel=page.locator('.sw-ops')
    panel.locator('label select').select_option('daily')
    panel.get_by_text('Approve site reporting',exact=True).click()
    panel.get_by_text('Incomplete · music').wait_for()
    assert record['settings']['frequency']=='daily'
    panel.get_by_text('Decline changes',exact=True).click()
    panel.get_by_text('Expansion declined.',exact=False).wait_for()
    assert 'Last worker receipt' in panel.inner_text()
    assert panel.locator('.sw-ops-tabs button').count()==7
    for name,value in [('Music','41'),('Audience','46'),('Store','USD 12.99'),('Vinyl','A & B'),('Health','Db ok'),('Overview','Incomplete'),('Reports','Next report')]:
        panel.get_by_role('button',name=name,exact=True).click()
        if name=='Vinyl':assert 'Public release' in panel.inner_text() and '1 blocked' in panel.inner_text()
        assert value in panel.inner_text(),panel.inner_text()
        assert panel.evaluate('(p)=>p.scrollWidth<=p.clientWidth+1')
    panel.locator('label select').select_option('weekly')
    panel.get_by_text('Save report settings').click()
    panel.get_by_text('Report preferences saved.').wait_for()
    panel.get_by_text('Revoke site reporting').click()
    panel.get_by_text('Check for sites').wait_for()
    assert actions==['list','approve','decline_change','schedule','revoke'] and not errors,(actions,errors)
    page.evaluate("window.dispatchEvent(new CustomEvent('vp3:participant-task-context',{detail:{participant_id:12}}))")
    assert page.locator('.sw-ops').count()==0
    print('PASS',width,'private approval, seven tabs, partial scope, daily, weekly, revocation, participant isolation')
    # Change the activity response without changing the music card revision.
    cards=[dict(id=150,origin=record['origin'],status='partial',summary='1 vinyl request',recent=record['recent'],
                period=None,pending=1,verified=record['verified']),
           dict(id=151,origin=record['origin'],status='current',verified=record['verified'],pending=0,
                period=dict(start=1798407600,end=1798494000,partial=['music'],counts={'signup':1},
                            money={'USD':dict(purchase=1299,refund=99,invoice=350)}))]
    page.route('**/api/music-hosting-activity-v1.php',lambda r:r.fulfill(json=dict(ok=True,operations=cards,cards=None,ops_version='exp')))
    page.add_script_tag(path=str(root/'music-hosting-chat-v1.js'))
    page.evaluate("""()=>{const thread=document.createElement('main');document.body.append(thread);
       window.player=VP3HostingChatV1({thread,scope:()=>({owner:11,agent:0,conversation:2,revision:1,csrf_token:'test'}),
          append:(id,label)=>{const el=document.createElement('article');el.dataset.chatMessageId=id;el.textContent=label;
           const body=document.createElement('div');body.className='message-body';el.append(body);thread.append(el);return el;}});
       return player.refresh(true);}""")
    page.locator('.sw-feed').first.wait_for()
    page.evaluate("player.refresh(true)")
    assert page.locator('.sw-feed').count()==2
    assert 'USD 12.00' in page.locator('.sw-feed').last.inner_text()
    assert 'A & B' in page.locator('.sw-feed').first.inner_text()
    cards.clear()
    page.evaluate("player.refresh(true)")
    assert page.locator('.sw-feed').count()==0 and not errors
    print('PASS',width,'live and scheduled cards, corrected amounts, de-duplication and withdrawal')
    page.close()

with sync_playwright() as pw:
    b=pw.chromium.launch(executable_path=os.getenv('CHROMIUM_EXECUTABLE') or None,args=['--no-sandbox'])
    check(b,1440)
    b.close()
    if os.getenv('SF_WEBKIT'):
        b=pw.webkit.launch()
        check(b,375)
        b.close()
