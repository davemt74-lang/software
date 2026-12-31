"""Local end-to-end private distribution. No payment service, real data or hardware."""
import hashlib
import json
import os
from pathlib import Path
import re
import runpy
import sqlite3
import subprocess
import sys
import tempfile
from contextlib import contextmanager
from unittest.mock import patch
from playwright.sync_api import sync_playwright, expect

ROOT=Path(__file__).resolve().parents[1]
STORE=Path(sys.argv[1]).resolve()
sf=runpy.run_path(str(STORE/'tests/vp3-builder-stoneward.py'))
for f in ['includes/vp3-dispatch.php','includes/vp3-orders.php','includes/vp3-production.php',
      'includes/vp3-bundles.php','includes/vp3-edition-history.php',
          'vp3-claim.php','assets/vp3m-guest.mjs','includes/vp3-builder-core.php','includes/vp3-builder-page.php']:
    assert (ROOT/f).read_bytes()==(STORE/f).read_bytes(),f
for path in (ROOT/'assets/vp3-builder').iterdir():
    assert path.read_bytes()==(STORE/path.relative_to(ROOT)).read_bytes(),path


@contextmanager
def pair(temp):
    env=dict(VP3_DISPATCH_MODE='private-test',VP3_DISPATCH_STORAGE=str(temp/'register'),
             VP3_DISPATCH_ORIGIN='http://127.0.0.1',VP3_DISPATCH_SITE='test-cloud',
             VP3_DISPATCH_SELLERS='vp3:11,stoneward:1', VP3_DISPATCH_MAKERS='vp3:11,stoneward:1',
             VP3_DISPATCH_CENTS='999', VP3_DISPATCH_WORKER=str(ROOT/'tools/vp3m/dispatch.mjs'))
    js="""
        import {startVp3BuilderFixture} from './tests/vp3-builder-fixture.mjs'
        import fs from 'node:fs'
        const f=await startVp3BuilderFixture(10)
        fs.appendFileSync(f.root+'/includes/bootstrap.php',"putenv('VP3_DISPATCH_ORIGIN="+f.base+"');\\n")
        console.log(JSON.stringify([f.base,f.cookie,f.csrf,f.root]))
        for await(const chunk of process.stdin)break
        f.close()
    """
    with patch.dict(os.environ,env),subprocess.Popen(['node','--input-type=module','-e',js],text=True,
                                                      cwd=ROOT,stdin=subprocess.PIPE,stdout=subprocess.PIPE) as proc:
        try:
            base,cookie,csrf,source=json.loads(proc.stdout.readline())
            os.environ.update(VP3_DISPATCH_ORIGIN=base,VP3_DISPATCH_SITE='test-stoneward')
            with sf['serve'](seconds=10) as (site,other):
                yield base,cookie,csrf,other
        finally:
            proc.stdin.close()


def browser_check(browser,brand,sites,temp):
    vp3,cookie,csrf,stoneward=sites
    is_vp3=brand=='vp3'
    base=vp3 if is_vp3 else stoneward
    url=('/vp3-builder.php?workspace=1&release=album-1' if is_vp3 else '/admin/vp3-builder.php?release=release-0')
    api=base+('/api/vp3-builder.php?workspace=1&op=' if is_vp3 else '/admin/api/vp3-builder.php?op=')
    width=1280 if is_vp3 else 390
    ctx=browser.new_context(viewport={'width':width,'height':860})
    if is_vp3:
        name,value=cookie.split(';')[0].split('=',1)
        ctx.add_cookies([{'name':name,'value':value,'url':vp3}])
        ctx.set_extra_http_headers({'X-User':'11'})
    admin=ctx.new_page()
    errors=[]
    admin.on('pageerror',lambda error:errors.append(str(error)))
    admin.on('response',lambda r: print('HTTP',r.status,r.url) if r.status>=400 else None)
    admin.set_default_timeout(16000)
    if not is_vp3:
        csrf=sf['login'](admin,base)

    def click(selector):
        admin.locator(selector).first.click()
    def finished():
        expect(admin.locator('#notice')).not_to_have_class(re.compile('busy'),timeout=30000)
        assert not admin.locator('#notice.error').count(),admin.locator('#notice').inner_text()
    def narrow(page):
        assert page.evaluate('document.documentElement.scrollWidth<=innerWidth+1')
    def post(op,body):
        return admin.request.post(api+op,data=body,headers={'X-VP3-Builder':csrf})
    def shot(label):
        if os.environ.get('VP3_SCREEN_CHECK'):
            admin.screenshot(path=str(Path(os.environ['VP3_SCREEN_CHECK'])/(brand+'-'+label+'.png')))

    print('Testing',brand,base,flush=True)
    try:
        admin.goto(base+url)
        click('#attach')
        finished()
        admin.locator('#title').fill('Studio reference')
        if is_vp3:
            admin.locator('#kind').select_option('single')
        else:
            click('[data-repeat="0"]')
        click('[data-section="4"]')
        click('#prepareAll')
        finished()
        admin.check('#rights')
        click('#build')
        finished()
        admin.check('#confirm')
        click('#freeze')
        finished()
        click('[data-dispatch]')
        finished()
        expect(admin.locator('#total')).to_have_text('$9.99')
        narrow(admin)
        shot('checkout')
        click('[data-tab=packages]')
        admin.fill('#sku','TOUR-01')
        admin.fill('#sku-title','Tour vinyl')
        admin.select_option('#product','vinyl')
        admin.fill('#amount','1899')
        admin.check('#approved')
        click('[data-act=define]')
        expect(admin.locator('#desk')).to_contain_text('TOUR-01 · Edition + vinyl')
        narrow(admin)
        shot('offers')
        click('[data-tab=production]')
        admin.locator('[data-prod=kind]').select_option('qr')
        admin.locator('[data-prod=quantity]').fill('100')
        admin.check('[data-prod=approved]')
        click('[data-do=create]')
        expect(admin.locator('.prod-counts')).to_contain_text('100',timeout=15000)
        narrow(admin)
        shot('run')
        click('[data-tab=orders]')
        admin.select_option('#sku-digital','TOUR-01')
        expect(admin.locator('#total')).to_have_text('$18.99')
        expect(admin.locator('#grant')).to_be_disabled()
        # Wait for the reservation itself before checking the refreshed UI.
        # An outstanding order request does not yet have settlement controls.
        with admin.expect_response(lambda r:r.url.startswith(base+'/') and r.url.endswith('op=orders') and
                r.request.method=='POST' and r.request.post_data_json.get('action')=='reserve') as order_response:
            click('[data-act=reserve]')
        assert order_response.value.ok
        expect(admin.locator('[data-act=settle]').first).to_be_visible()
        invitation=admin.locator('.unit-row a').first.get_attribute('href')
        assert invitation.startswith(vp3+'/vp3-claim.php#')
        code=invitation.split('#')[1]
        unit=code.split('-')[0]
        shot('invitation')
        narrow(admin)
        db=sqlite3.connect(temp/'register/dispatch-test.sqlite')
        edition=db.execute('select edition from units where id=?',(unit,)).fetchone()[0]
        did=admin.url.split('draft=')[1][:32]
        common={'id':did,'edition':edition}
        assert post('orders',dict(common,action='list',paid=True)).status==422
        assert admin.request.get(api+'file&id='+did+'&edition='+edition+'&name=dispatch.private').status==404
        assert admin.request.get(api+'factory&id='+did+'&edition='+edition+'&unit='+unit).status==403
        print('PASS',brand,'freeze, 100 slots, untrusted payment denial, private inventory',flush=True)
        result=post('orders',dict(common,action='list')).json()
        assert len(result['orders'])==1
        assert post('orders',dict(common,action='simulate',order=result['orders'][0]['id'],result='cleared')).status==409
        guest=browser.new_context(viewport={'width':390,'height':844})
        page=guest.new_page()
        page.add_init_script(path=ROOT/'assets/vendor/jsQR-1.4.0.js')
        page.set_default_timeout(16000)
        page.on('pageerror',lambda e:errors.append(str(e)))
        submitted=[]
        page.on('request',lambda req:submitted.append((req.url,req.post_data or '')) if req.method=='POST' else None)
        page.goto(invitation)
        expect(page.locator('.claim-code')).to_have_value(code)
        assert '#' not in page.url
        assert db.execute('select state from units where id=?',(unit,)).fetchone()[0]=='reserved'
        locked=page.request.get(vp3+'/vp3-claim.php?unit='+unit+'&name=media.vp3')
        assert locked.status==403,(locked.status,locked.body()[:120])
        expect(page.locator('.new-profile')).to_be_hidden()
        page.click('.transfer-device')
        expect(page.locator('.handoff-qr')).to_be_visible()
        decoded=page.locator('.handoff-qr').evaluate("""canvas=>{
            const {width,height}=canvas;
            return jsQR(canvas.getContext('2d').getImageData(0,0,width,height).data,width,height).data;
        }""")
        assert decoded==vp3+'/vp3-claim.php#'+code
        assert not submitted and not page.evaluate('localStorage.length || sessionStorage.length')
        page.click('.clear-transfer')
        expect(page.locator('.claim-code')).to_have_value('')
        page.fill('.claim-code',code)
        page.click('.own-device')
        page.evaluate('''()=>Object.defineProperty(navigator,"storage",{configurable:true,
            value:{estimate:async()=>({quota:700000,usage:699999})}})''')
        page.click('.new-profile')
        expect(page.locator('.message')).to_contain_text('Low space')
        expect(page.locator('.capacity')).to_contain_text('Personal file')
        expect(page.locator('.identity')).to_be_hidden()
        assert len(submitted)==1 and json.loads(submitted[0][1])['action']=='challenge'
        submitted.clear()
        page.evaluate('delete navigator.storage')
        page.click('.new-profile')
        expect(page.locator('.identity')).to_be_visible()
        dest=temp/brand
        dest.mkdir()

        def download(page,selector,name):
            with page.expect_download() as grab:
                page.click(selector)
            grab.value.save_as(dest/name)
            return (dest/name).read_bytes()
        backup=download(page,'.get-backup','owner.vp3b')
        secret=download(page,'.get-secret','secret.txt').decode().strip()
        retry=download(page,'.get-retry','resume.vp3r')
        retry_marker=b'VP3R/1:retry:'
        assert retry.startswith(retry_marker) and len(retry)==len(retry_marker)+93
        assert code.encode() not in retry and unit.encode() not in retry
        # Legacy downloads had exactly the same encrypted payload and no type marker.
        (dest/'legacy.vp3r').write_bytes(retry[len(retry_marker):])
        assert len(secret)==43 and backup.startswith(b'VP3B')
        page.check('.confirm-save')
        page.click('.commit')
        expect(page.locator('.message')).to_contain_text('Check your saved files')
        assert len(submitted)==1
        (dest/'tampered.vp3r').write_bytes(retry[:-1]+bytes([retry[-1]^1]))
        page.set_input_files('.check-backup',dest/'owner.vp3b')
        page.fill('.check-secret',secret)
        page.set_input_files('.check-retry',dest/'tampered.vp3r')
        page.click('.test-recovery')
        expect(page.locator('.message')).to_contain_text('Choose the saved retry file')
        assert len(submitted)==1
        page.fill('.check-secret',secret)
        # A malformed label must fail before a confirmation request.
        (dest/'bad-label.vp3r').write_bytes(b'X'+retry[1:])
        page.set_input_files('.check-retry',dest/'bad-label.vp3r')
        page.click('.test-recovery')
        expect(page.locator('.message')).to_contain_text('Choose the saved retry file')
        assert len(submitted)==1
        page.fill('.check-secret',secret)
        page.set_input_files('.check-retry',dest/'legacy.vp3r')
        page.click('.test-recovery')
        expect(page.locator('.check-status')).to_contain_text('checked locally')
        assert len(submitted)==1
        print('PASS',brand,'borrowed QR transfer, low space, encrypted retry and credential read-back',flush=True)
        page.click('.commit')
        expect(page.locator('.delivery')).to_be_visible(timeout=30000)
        narrow(page)
        expect(page.locator('.delivery')).to_contain_text('Return route verified')
        assert db.execute('select recipient from units where id=?',(unit,)).fetchone()==(None,)
        assert page.request.get(vp3+'/vp3-claim.php?unit='+unit+'&name=media.vp3').status==403
        click('[data-act=refresh]')
        expect(admin.locator('.unit-row')).to_contain_text('Private return route verified')
        click('[data-result=partial]')
        expect(admin.locator('#desk')).to_contain_text('partial ·')
        assert admin.locator('.unit-row a').count()==0
        click('[data-result=cleared]')
        private_invitation=admin.locator('.unit-row summary').filter(has_text='Private listener invitation')
        expect(private_invitation).to_be_visible()
        private_invitation.click()
        invitation=admin.locator('.unit-row a').first.get_attribute('href')
        assert code!=invitation.split('#')[1]
        page.click('.check-again')
        expect(page.locator('.message')).to_contain_text('Payment confirmed')
        page.check('.confirm-save')
        # Lose a real response after the issuer assigns the copy. Do not keep
        # the browser's cookie, memory or original invitation for the retry.
        page.evaluate("""()=>{
            const request=window.fetch.bind(window);
            window.fetch=async (...args)=>{
                const response=await request(...args);
                if(args[1]?.method==='POST' && JSON.parse(args[1].body).action==='confirm'){
                    await response.arrayBuffer();
                    throw new TypeError('Unavailable');
                }
                return response;
            };
        }""")
        page.click('.commit')
        expect(page.locator('.message')).to_contain_text('Delivery interrupted',timeout=30000)
        original=db.execute('select digest from deliveries where unit=?',(unit,)).fetchone()[0]
        assert len(submitted)==4
        guest.close()
        guest=browser.new_context(viewport={'width':390,'height':844})
        page=guest.new_page()
        page.set_default_timeout(16000)
        page.on('pageerror',lambda e:errors.append(str(e)))
        page.on('request',lambda req:submitted.append((req.url,req.post_data or '')) if req.method=='POST' else None)
        page.goto(vp3+'/vp3-claim.php')
        page.click('.own-device')
        page.click('.restore-profile')
        page.set_input_files('.backup',dest/'owner.vp3b')
        page.fill('.secret',secret)
        page.set_input_files('.retry',dest/'resume.vp3r')
        page.click('.recover')
        expect(page.locator('.identity')).to_be_visible()
        page.check('.confirm-save')
        page.click('.commit')
        expect(page.locator('.delivery a[download="media.vp3"]')).to_be_visible(timeout=30000)
        print('PASS',brand,'guest preflight required, no rights until payment, partial hold, final settlement',flush=True)
        assert len(submitted)==6 and all(secret not in msg and unit not in url for url,msg in submitted)
        media=download(page,'.delivery a[download="media.vp3"]','media.vp3')
        download(page,'.delivery a[download="review.html"]','review.html')
        sha=hashlib.sha256(media).hexdigest()
        assert sha==original
        assert db.execute('select count(*) from deliveries where unit=?',(unit,)).fetchone()==(1,)
        print('PASS',brand,'lost response, clean browser retry, same digest and single delivery',flush=True)
        assert media.startswith(b'VP3M') and sha in page.locator('.delivery').inner_text()
        assert page.locator('.capacity').inner_text().split(' · ')[1].split(' ')[0]==page.evaluate('(n)=>n.toLocaleString()',len(media))
        getfile=vp3+'/vp3-claim.php?unit='+unit+'&name='
        assert page.request.get(getfile+'unit.private').status==404
        head=page.request.get(getfile+'media.vp3',headers={'Range':'bytes=0-1023'})
        tail=page.request.get(getfile+'media.vp3',headers={'Range':'bytes=1024-','If-Range':head.headers['etag']})
        assert head.status==206 and tail.status==206 and head.body()+tail.body()==media
        assert admin.request.get(getfile+'media.vp3').status==403
        assert page.request.get(getfile+'media.vp3',headers={'Range':'bytes=0-44','If-Range':'"stale"'}).status==412
        assert page.request.get(getfile+'media.vp3',headers={'Range':'bytes=9999999999-'}).status==416
        receipts=[]
        page.on('response',lambda r:receipts.append((r.status,r.headers.get('content-range')))
                if 'name=media.vp3' in r.url else None)
        page.click('.play-owned')
        expect(page.locator('#delivery')).to_be_visible()
        assert page.url==vp3+'/vp3-player.php'
        page.click('#delivery')
        expect(page.locator('#restore')).to_be_visible()
        page.set_input_files('#backup',dest/'owner.vp3b')
        page.fill('#secret',secret)
        page.click('#open')
        expect(page.locator('#verification')).to_contain_text('Ownership checked')
        expect(page.locator('.track')).to_have_count(1 if is_vp3 else 2)
        page.click('#play')
        expect(page.locator('#output')).to_have_text(re.compile('Playing|Finished'))
        page.click('#verify')
        expect(page.locator('#verification')).to_have_text('All tracks and pages verified',timeout=30000)
        assert receipts and all(status==206 and cr for status,cr in receipts),receipts
        assert len(submitted)==6
        assert not page.evaluate("sessionStorage.getItem('vp3:delivery')")
        assert not page.evaluate("sessionStorage.length || localStorage.length")
        print('PASS',brand,'explicit issuer handoff, 206-only streaming, full verification, no extra POST or credentials retained',flush=True)
        page.click('#close')
        page.click('#delivery')
        expect(page.locator('#restore')).to_be_visible()
        page.set_input_files('#backup',dest/'owner.vp3b')
        page.fill('#secret',secret)
        page.check('#remember')
        for field in ('#phrase','#confirm-phrase'):
            page.fill(field,'private issuer test library')
        page.click('#open')
        expect(page.locator('#verification')).to_contain_text('Saved access',timeout=60000)
        assert all(status==206 and cr for status,cr in receipts) and len(submitted)==6
        page.click('#close')
        before=len(receipts)
        page.click('#library-open')
        page.fill('#unlock-phrase','private issuer test library')
        page.click('#unlock-library')
        page.click('#library-list .main')
        expect(page.locator('#verification')).to_contain_text('Unlocked here',timeout=30000)
        assert len(receipts)==before and len(submitted)==6
        page.click('#close')
        print('PASS',brand,'retained issuer ranges, local listener unlock, independent reopen with no delivery reads',flush=True)
        personal=temp/'register'/'stock'/unit/'personal'/'media.vp3'
        assert personal.read_bytes()==media and len(media)>262144
        damaged=bytearray(media)
        damaged[-1]^=1
        try:
            personal.write_bytes(damaged)
            assert page.request.get(getfile+'media.vp3',headers={'Range':'bytes=0-47'}).status==206
            assert page.request.get(getfile+'media.vp3',headers={'Range':'bytes=-48'}).status==409
            assert page.request.get(getfile+'media.vp3').status==409
        finally:
            personal.write_bytes(media)
        print('PASS',brand,'stale range, unsatisfiable range and localized delivery damage',flush=True)
        guest.close()
        click('[data-act=refresh]')
        expect(admin.locator('.unit-row')).to_contain_text('claimed')
        admin.locator('.unit-row summary').filter(has_text='Goods awaiting handoff').click()
        admin.fill('.goods-reference','Parcel-11')
        click('[data-act=goods]')
        expect(admin.locator('.unit-row')).to_contain_text('Goods · ship · Parcel-11')
        admin.locator('.unit-row summary').filter(has_text='Signed recording updates').click()
        click('[data-act=credits]')
        admin.fill('.credits .credit','Revised studio credit')
        admin.once('dialog',lambda dialog:dialog.accept())
        click('[data-act=correct]')
        expect(admin.locator('#notice')).to_contain_text('Signed update 1',timeout=30000)
        order=result['orders'][0]
        assert order['units'][0]['package']['product']=='vinyl' and order['total']==1899
        assert len(order['included'])==(1 if is_vp3 else 2)
        assert admin.request.get(getfile+'approved-1.vp3u').status==403
        refund=post('orders',dict(common,action='refund',order=order['id'],unit=unit))
        assert refund.ok,refund.text()
        fresh=browser.new_context()
        page=fresh.new_page()
        page.goto(invitation)
        page.click('.own-device')
        page.click('.new-profile')
        expect(page.locator('.message')).to_contain_text('original listener')
        page.fill('.claim-code',unit)
        page.click('.restore-profile')
        page.set_input_files('.backup',dest/'owner.vp3b')
        page.fill('.secret',secret)
        page.click('.recover')
        expect(page.locator('.identity')).to_be_visible()
        page.check('.confirm-save')
        page.click('.commit')
        expect(page.locator('.delivery')).to_be_visible()
        assert page.request.get(getfile+'media.vp3').body()==media
        saved_update=download(page,'.delivery a[download="approved-1.vp3u"]','approved-1.vp3u')
        assert len(saved_update)>56 and b'Revised studio credit' not in saved_update
        assert page.request.get(getfile+'approved-1.vp3u').body()==saved_update
        print('PASS',brand,'approved vinyl bundle, separate shipping, optional owner-only recording update',flush=True)
        assert db.execute('select count(*) from deliveries where unit=?',(unit,)).fetchone()==(1,)
        assert db.execute('select count(*) from units where edition=?',(edition,)).fetchone()==(101,)
        assert db.execute('select count(*) from file_ids where unit=?',(unit,)).fetchone()[0]==(1 if is_vp3 else 3)
        print('PASS',brand,'guest key, scan inert, 206 resume, same owner after refund, wrong listener denied',flush=True)
        fresh.close()
        isolated=browser.new_context()
        offline=isolated.new_page()
        attempts=[]
        offline.route('http*://**',lambda route:(attempts.append(route.request.url),route.abort()))
        offline.goto((dest/'review.html').resolve().as_uri())
        offline.set_input_files('#album',dest/'media.vp3')
        offline.set_input_files('#backup',dest/'owner.vp3b')
        offline.fill('#secret',secret)
        offline.click('#open')
        expect(offline.locator('#status')).to_contain_text('Verified',timeout=18000)
        expect(offline.locator('#tracks button')).to_have_count(1 if is_vp3 else 2)
        assert not attempts and not errors, (attempts,errors)
        isolated.close()
        print('PASS',brand,'newly issued personal copy and offline reviewer without network',flush=True)

        def api_action(op,action,**fields):
            res=post(op,dict(common,action=action,**fields))
            assert res.ok,(op,action,res.status,res.text()[:170])
            return res.json()
        def new_id():
            return os.urandom(16).hex()
        run=api_action('production','create',kind='usb',quantity=37,approved=True,numbered=True,request=new_id())['run']['id']
        job=api_action('production','start',run=run,slot=37,station=new_id(),request=new_id())
        card=job['cards'][0]
        job_auth={k:job[k] for k in ('station','job','signature')}
        stock_url=api+'factory&id='+did+'&edition='+edition+'&unit='+card['unit']
        headers={'X-VP3-'+key:value for key,value in job_auth.items()}
        assert admin.request.get(stock_url,headers=dict(headers,**{'X-VP3-station':new_id()})).status==403
        factory=admin.request.get(stock_url,headers=headers)
        assert factory.ok
        locked=factory.body()
        assert hashlib.sha256(locked).hexdigest()==card['digest']
        api_action('production','verify',bytes=len(locked),digest=card['digest'],**job_auth)
        api_action('production','finish',insert=card['insert'],ejected=True,custody=True,**job_auth)
        assert admin.request.get(stock_url,headers=headers).status==403
        paid=api_action('orders','reserve',request=new_id(),lines=[dict(kind='usb',quantity=1,units=[card['unit']])])['order']
        args={'unit':card['unit'],'order':paid['id']}
        api_action('orders','simulate',order=paid['id'],result='cleared')
        api_action('orders','handoff',method='pickup',**args)
        assert post('orders',dict(common,action='service',voucher=new_id(),**args)).status==409
        receipt=api_action('orders','service',voucher=card['voucher'],**args)
        assert card['voucher'] not in json.dumps(receipt) and card['code'] not in json.dumps(receipt)
        usb=browser.new_context(viewport={'width':390,'height':844})
        page=usb.new_page()
        page.set_default_timeout(24000)
        requests=[]
        page.on('pageerror',lambda e:errors.append(str(e)))
        page.on('response',lambda r:requests.append((r.status,r.headers.get('content-range')))
                if 'name=media.vp3' in r.url else None)
        page.goto(card['url'])
        page.click('.own-device')
        page.click('.restore-profile')
        page.set_input_files('.backup',dest/'owner.vp3b')
        page.fill('.secret',secret)
        page.click('.recover')
        expect(page.locator('.usb-file')).to_be_visible()
        download(page,'.get-retry','usb.vp3r')
        page.set_input_files('.check-retry',dest/'usb.vp3r')
        page.click('.test-recovery')
        expect(page.locator('.check-status')).to_contain_text('checked locally')
        page.check('.confirm-save')
        (dest/'wrong.vp3').write_bytes(locked[:-1]+bytes([locked[-1]^1]))
        page.set_input_files('.usb-file',dest/'wrong.vp3')
        page.click('.commit')
        expect(page.locator('.message')).to_contain_text('does not match')
        assert db.execute('SELECT listener FROM units WHERE id=?',(card['unit'],)).fetchone()==(None,)
        (dest/'factory.vp3').write_bytes(locked)
        page.set_input_files('.usb-file',dest/'factory.vp3')
        page.click('.commit')
        expect(page.locator('.message')).to_contain_text('USB copy verified',timeout=30000)
        final=download(page,'.delivery a[download="media.vp3"]','import.vp3')
        assert final.startswith(locked) and len(final)>len(locked)
        assert requests==[(206,'bytes %d-%d/%d'%(len(locked),len(final)-1,len(final)))],requests
        assert page.request.get(vp3+'/vp3-claim.php?unit='+card['unit']+'&name=media.vp3').body()==final
        assert not errors,errors
        print('PASS',brand,'USB signed job, service reference, mismatched file refusal and local assembly,',
              len(locked),'local bytes +',len(final)-len(locked),'downloaded bytes',flush=True)
        # The service slip and file cannot authorize replacement in a clean
        # browser. Proofs are separately held by the owner and test operator.
        saved_receipt=download(page,'.get-receipt','receipt.txt')
        assert saved_receipt.startswith(b'VP3R/1:receipt:')
        owner_receipt=saved_receipt.removeprefix(b'VP3R/1:receipt:').decode()
        uid=card['unit']
        assert len(owner_receipt)==64 and re.fullmatch('[0-9a-f]{64}',owner_receipt)
        # The two files must stay out of Phone Files and the Cloud mirror even
        # after a rename on a filesystem that does not preserve MIME metadata.
        page.evaluate((ROOT/'phone-files-store-v1.js').read_text())
        for payload in [retry,saved_receipt]:
            assert page.evaluate('''async bytes=>{
                const item=await VP3LocalFilesV1.inspect(new File([new Uint8Array(bytes)],'notes.txt'));
                return item.music===true && !item.chosen && !item.path && !item.file;
            }''',list(payload))
            subprocess.run(['php','-r','''
                require 'includes/workspace-private-media-v1.php';
                $b=stream_get_contents(STDIN);
                exit(workspace_sync_private_file_prefix_v1(substr($b,0,64),strlen($b))?0:1);
            '''],cwd=ROOT,input=payload,check=True)
        print('PASS',brand,'renamed claim downloads excluded from Files and Cloud',flush=True)
        media_url=vp3+'/vp3-claim.php?unit='+uid+'&name=media.vp3'
        # The authorized station repairs a claimed numbered album without
        # learning the owner's secret or obtaining a second personal delivery.
        original_ids=db.execute('SELECT file_id FROM file_ids WHERE unit=? ORDER BY position',(uid,)).fetchall()
        def identity():
            return db.execute("SELECT listener,recipient,run,slot,order_id,state,claimed FROM units WHERE id=?",(uid,)).fetchone()
        original_identity=identity()
        assert original_identity[3]==37 and original_identity[5]=='claimed'
        api_action('orders','hold',reason='damaged',**args)
        def card_approval(unit=uid,order=paid["id"]):
            result=subprocess.run(['php','tools/vp3-recovery.php','--card-holder-verified',unit,order],
                                  cwd=ROOT if is_vp3 else STORE,text=True,capture_output=True,timeout=20,check=True)
            token=result.stdout.strip()
            assert re.fullmatch('[a-f0-9]{64}',token)
            return token
        service=dict(run=run,station=new_id(),proof=True,custody=True,**args)
        # Neither the buyer's private recovery receipt nor the service slip
        # grants card-repair access. Use unrelated synthetic values here.
        assert post('production',dict(common,action='repair',request=new_id(),approval='1'*64,**service)).status==403
        start=dict(request=new_id(),approval=card_approval(),**service)
        stock=temp/'register'/'stock'/uid
        for missing in (stock/'factory.vp3',stock/'personal'/'media.vp3'):
            # A failed preflight may not regenerate a different file,
            # burn the approval, or leave a partially active job behind.
            saved=missing.rename(temp/'retained-original')
            try:
                assert post('production',dict(common,action='repair',**start)).status==409
                assert not missing.exists() and identity()==original_identity
                assert db.execute('SELECT active FROM production_cells WHERE unit=?',(uid,)).fetchone()==(None,)
            finally:
                saved.rename(missing)
        first=api_action('production','repair',**start)
        assert first['cards'][0]['code']==uid and first['cards'][0]['restore']
        assert first['cards'][0]['digest']==card['digest']
        first_auth={k:first[k] for k in ('station','job','signature')}
        assert api_action('production','resume',**first_auth)['signature']==first['signature']
        api_action('production','hold',slot=37,job=first['job'],run=run,reason='interrupted')
        assert post('production',dict(common,action='resume',**first_auth)).status==409
        expired_headers={'X-VP3-'+key:value for key,value in first_auth.items()}
        assert admin.request.get(stock_url,headers=expired_headers).status==403
        second=api_action('production','repair',request=new_id(),approval=card_approval(),**service)
        second_auth={k:second[k] for k in ('station','job','signature')}
        assert not api_action('production','verify',bytes=len(locked),digest='0'*64,**second_auth)['verified']
        assert identity()==original_identity
        # Reopen the actual production UI, print the replacement for position
        # 37 and independently verify a fresh download of the original bytes.
        click('[data-tab=production]')
        expect(admin.locator('[data-prod=resume-run]')).to_have_value(run,timeout=30000)
        def produce_file(action):
            with admin.expect_download(timeout=30000) as outgoing:
                click('[data-do="'+action+'"]')
            return outgoing.value.path().read_bytes()
        assert produce_file('proof').startswith(b'%PDF')
        admin.check('[data-prod=checked]')
        admin.locator('.prod-line summary').filter(has_text='Replace damaged card').click()
        narrow(admin)
        admin.fill('[data-prod=approval-37]',card_approval())
        admin.check('[data-prod=custody-37]')
        with admin.expect_response(lambda r:r.url.endswith('op=production') and r.request.post_data_json.get('action')=='repair') as work:
            click('[data-do="repair:37"]')
        assert work.value.ok
        repair=work.value.json()
        replacement=repair['cards'][0]
        assert replacement['code']==uid and replacement['url'].endswith('#'+uid)
        assert replacement['serial']==card['serial'] and replacement['insert']!=card['insert']
        assert replacement['voucher']!=card['voucher']
        expect(admin.locator('[data-prod=active]')).to_contain_text('Only the existing listener')
        assert produce_file('pdf').startswith(b'%PDF')
        admin.fill('[data-prod=capacity]',str(len(locked)+4096))
        admin.fill('[data-prod=volume]','QA37')
        admin.check('[data-prod=safe]')
        assert produce_file('manual')==locked
        admin.set_input_files('[data-prod=readback]',dest/'factory.vp3')
        click('[data-do=verify]')
        admin.fill('[data-prod=insert]',replacement['insert'])
        admin.check('[data-prod=ejected]')
        admin.check('[data-prod=recipient-checked]')
        click('[data-do=finish]')
        expect(admin.locator('[data-prod=result]')).to_contain_text('Replacement handed over',timeout=20000)
        assert identity()==original_identity
        assert db.execute('SELECT file_id FROM file_ids WHERE unit=? ORDER BY position',(uid,)).fetchall()==original_ids
        assert db.execute('SELECT COUNT(*) FROM deliveries WHERE unit=?',(uid,)).fetchone()==(1,)
        assert db.execute('SELECT COUNT(*) FROM units WHERE run=?',(run,)).fetchone()==(37,)
        assert db.execute("SELECT COUNT(*) FROM units WHERE run=? AND state='ready'",(run,)).fetchone()==(0,)
        assert db.execute('SELECT COUNT(*) FROM test_events WHERE order_id=?',(paid['id'],)).fetchone()==(1,)
        assert not api_action('orders','get',order=paid['id'])['order']['units'][0]['hold']
        assert post('orders',dict(common,action='service',voucher=card['voucher'],**args)).status==409
        api_action('orders','service',voucher=replacement['voucher'],**args)
        assert admin.request.get(media_url).status==403
        tail=page.request.get(media_url,headers={'Range':'bytes='+str(len(locked))+'-'})
        assert tail.status==206 and locked+tail.body()==final
        # A separate disconnected reader must still accept the original backup.
        with browser.new_context() as retained:
            offline=retained.new_page()
            contacts=[]
            offline.route('http*://**',lambda r:(contacts.append(r.request.url),r.abort()))
            reader_path=dest/'usb-review.html'
            reader_path.write_bytes(page.request.get(vp3+'/vp3-claim.php?unit='+uid+'&name=review.html').body())
            offline.goto(reader_path.resolve().as_uri())
            offline.set_input_files('#album',dest/'import.vp3')
            offline.set_input_files('#backup',dest/'owner.vp3b')
            offline.fill('#secret',secret)
            offline.click('#open')
            expect(offline.locator('#status')).to_contain_text('Verified',timeout=30000)
            assert not contacts
        print('PASS',brand,'claimed USB 37, missing media refused, two failed attempts, original factory download, UI handoff, 206 retry and offline recovery',flush=True)
        def approval(order):
            proc=subprocess.run(['php','tools/vp3-recovery.php','--recipient-verified',uid,order],
                                cwd=ROOT if is_vp3 else STORE,text=True,capture_output=True,timeout=20)
            return proc.stdout.strip()
        assert not approval(new_id())
        token=approval(paid['id'])
        assert len(token)==64
        buyer=browser.new_context(viewport={'width':390,'height':844})
        new=buyer.new_page()
        new.set_default_timeout(25000)
        new.on('pageerror',lambda e:errors.append(str(e)))
        def support(**body):
            return new.request.post(vp3+'/vp3-claim.php',data=dict(action='assistance',unit=uid,**body),
                                    headers={'X-VP3-Claim':'private-test'})
        assert new.request.get(media_url).status==403
        assert support(receipt=owner_receipt,approval='0'*64).status==403
        assert support(receipt='1'*64,approval=token).status==403
        assert support(receipt=owner_receipt,approval=card['voucher']).status==422
        assert support(receipt=hashlib.sha256(final).hexdigest(),approval=token).status==403
        new.goto(vp3+'/vp3-claim.php')
        new.fill('.claim-code',uid)
        new.click('.own-device')
        new.click('.assistance > summary')
        # Check both the current file and pre-marker receipts across storefronts.
        new.fill('.owner-receipt',saved_receipt.decode() if is_vp3 else owner_receipt)
        new.fill('.approval',token)
        new.click('.replace-owner')
        expect(new.locator('.listener')).to_contain_text('Credential 2')
        narrow(new)
        before=db.execute('select listener,recipient from units where id=?',(uid,)).fetchone()
        assert before[0] in new.locator('.listener').inner_text()
        download(new,'.get-backup','v2.vp3b')
        new_secret=download(new,'.get-secret','v2.txt').decode().strip()
        download(new,'.get-retry','v2.vp3r')
        new.set_input_files('.check-backup',dest/'v2.vp3b')
        new.fill('.check-secret',new_secret)
        new.set_input_files('.check-retry',dest/'v2.vp3r')
        new.click('.test-recovery')
        expect(new.locator('.check-status')).to_contain_text('checked locally')
        new.check('.confirm-save')
        new.click('.commit')
        expect(new.locator('.delivery')).to_contain_text('Credential 2',timeout=30000)
        renewed=download(new,'.delivery a[download="media.vp3"]','v2.vp3')
        assert renewed!=final and renewed.startswith(locked) and len(renewed)==len(final)
        assert new.request.get(media_url,headers={'Range':'bytes=-65536'}).body()==renewed[-65536:]
        assert page.request.get(media_url).status==403
        assert support(receipt=owner_receipt,approval=token).status==403
        after=db.execute('select listener,recipient from units where id=?',(uid,)).fetchone()
        assert before[0]==after[0] and before[1]!=after[1]
        row=db.execute('select version,previous,digest from delivery_replacements where unit=?',(uid,)).fetchone()
        assert row==(2,hashlib.sha256(final).hexdigest(),hashlib.sha256(renewed).hexdigest())
        assert (temp/'register'/'stock'/uid/'personal'/'media.vp3').read_bytes()==final
        new.reload()
        new.click('.own-device')
        new.click('.restore-profile')
        new.set_input_files('.backup',dest/'v2.vp3b')
        new.fill('.secret',new_secret)
        new.set_input_files('.retry',dest/'v2.vp3r')
        new.click('.recover')
        expect(new.locator('.identity')).to_be_visible()
        new.check('.confirm-save')
        new.click('.commit')
        expect(new.locator('.delivery')).to_be_visible()
        assert new.request.get(media_url).body()==renewed
        assert not errors,errors
        buyer.close()
        print('PASS',brand,'two independent recovery proofs, replacement, prior ticket denial and identical retry',flush=True)
        # A damaged, unclaimed gift uses a different path. The original
        # invitation dies, and only the replacement activates the same unit.
        qr_run,qr_uid=db.execute("SELECT run,id FROM units WHERE edition=? AND kind='qr' AND slot=37",(edition,)).fetchone()
        printed=api_action('production','print',run=qr_run,slots=[37],proof=True,station=new_id(),request=new_id())
        initial=printed['cards'][0]
        api_action('production','confirm',matched=True,custody=True,**{k:printed[k] for k in ('job','station','signature')})
        gift=api_action('orders','reserve',request=new_id(),lines=[dict(kind='qr',quantity=1,units=[qr_uid],recipient='gift')])['order']
        qr_args=dict(order=gift['id'],unit=qr_uid)
        api_action('orders','simulate',order=gift['id'],result='cleared')
        api_action('orders','handoff',method='gift',**qr_args)
        api_action('orders','hold',reason='damaged',**qr_args)
        admin.select_option('[data-prod=resume-run]',qr_run)
        admin.locator('.prod-line summary').filter(has_text='Replace damaged card').click()
        assert produce_file('proof').startswith(b'%PDF')
        admin.check('[data-prod=checked]')
        admin.fill('[data-prod=approval-37]',card_approval(**qr_args))
        admin.check('[data-prod=custody-37]')
        with admin.expect_response(lambda r:r.url.endswith('op=production') and r.request.post_data_json.get('action')=='repair') as work:
            click('[data-do="repair:37"]')
        assert work.value.ok
        invite=work.value.json()['cards'][0]
        assert invite['unit']==qr_uid and invite['serial']==initial['serial'] and invite['code']!=initial['code']
        assert produce_file('pdf').startswith(b'%PDF')
        admin.check('[data-prod=recipient-checked]')
        admin.check('[data-prod=matched]')
        click('[data-do=confirm]')
        expect(admin.locator('[data-prod=result]')).to_contain_text('Replacement handed over',timeout=20000)
        assert db.execute('SELECT COUNT(*) FROM deliveries WHERE unit=?',(qr_uid,)).fetchone()==(0,)
        with browser.new_context() as gift_browser:
            claim=gift_browser.new_page()
            claim.on('pageerror',lambda e:errors.append(str(e)))
            claim.goto(initial['url'])
            claim.click('.own-device')
            with claim.expect_response(lambda r:r.request.method=='POST') as expired:
                claim.click('.new-profile')
            assert expired.value.status==403
            claim.goto(invite['url'])
            claim.reload()
            claim.click('.own-device')
            claim.click('.restore-profile')
            claim.set_input_files('.backup',dest/'v2.vp3b')
            claim.fill('.secret',new_secret)
            claim.click('.recover')
            download(claim,'.get-retry','gift.vp3r')
            claim.set_input_files('.check-retry',dest/'gift.vp3r')
            claim.click('.test-recovery')
            expect(claim.locator('.check-status')).to_contain_text('checked locally')
            claim.check('.confirm-save')
            claim.click('.commit')
            expect(claim.locator('.delivery')).to_be_visible(timeout=30000)
            assert claim.request.get(vp3+'/vp3-claim.php?unit='+qr_uid+'&name=media.vp3',headers={'Range':'bytes=0-4095'}).status==206
        assert not errors,errors
        assert db.execute('SELECT COUNT(*) FROM deliveries WHERE unit=?',(qr_uid,)).fetchone()==(1,)
        assert db.execute('SELECT COUNT(*) FROM units WHERE run=?',(qr_run,)).fetchone()==(100,)
        assert db.execute('SELECT COUNT(*) FROM test_events WHERE order_id=?',(gift['id'],)).fetchone()==(1,)
        print('PASS',brand,'gift QR 37, replacement PDF, obsolete invitation denied, one new activation and range access',flush=True)
        usb.close()
        db.close()
    except Exception:
        # Keep the original failure and omit page text containing claim data.
        print('Claim test failed',brand,'browser error count',len(errors),flush=True)
        raise
    finally:
        ctx.close()


with tempfile.TemporaryDirectory() as td, sync_playwright() as p:
    temp=Path(td)
    with pair(temp) as sites:
        for engine,brand in [('chromium','vp3'),('webkit','stoneward')]:
            opts={'executable_path':os.environ['CHROMIUM_EXECUTABLE']} if engine=='chromium' and 'CHROMIUM_EXECUTABLE' in os.environ else {}
            with getattr(p,engine).launch(**opts) as browser:
                browser_check(browser,brand,sites,temp)
    with sqlite3.connect(temp/'register/dispatch-test.sqlite') as db:
        assert db.execute('SELECT count(DISTINCT store) FROM units').fetchone()==(2,)
        assert db.execute('SELECT count(*) FROM deliveries').fetchone()==(6,)
        print('PASS both storefronts, same private register, separate stores, same test issuer')
