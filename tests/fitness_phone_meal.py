"""Private loopback helper for fitness-connect-http.py --meals."""
import json
import os
import subprocess
from contextlib import closing
from http.client import HTTPConnection
from urllib.parse import urlsplit


def exercise_meal(cloud, vfit, port, db, client, fit_db, member, approve_login, *, quick=False):
    from qa_members import browser, settled

    pair = r"""
        require 'includes/phone-meal-v1.php';
        function has_permission(string $key,array $user):bool {return true;}
        $db=new PDO('sqlite:'.getenv('VP3_TEST_CLOUD_FILE'));
        vp3_phone_schema_v1($db);
        $invite=vp3_phone_owner_v1($db,7,'invite',['request_id'=>bin2hex(random_bytes(16))]);
        $phone=vp3_phone_device_v1($db,'','claim',['invite'=>$invite['invite'],'name'=>'Test phone']);
        vp3_phone_owner_v1($db,7,'approve',['request_id'=>bin2hex(random_bytes(16)),'role'=>'owner',
            'device_id'=>$phone['device']['id'],'generation'=>$phone['device']['generation'],'allow_location'=>false]);
        echo json_encode([$phone['device']['id'],$phone['token']]);
    """
    device, token = json.loads(subprocess.check_output([os.getenv('PHP_BINARY') or 'php','-r',pair], cwd=cloud))

    def phone(op, cookie=token, status=200):
        headers = {'Content-Type':'application/json', 'X-VP3-Phone':'1',
                   'Origin':f'http://127.0.0.1:{port}', 'Cookie':'vp3_phone_device_v1='+cookie}
        with closing(HTTPConnection('127.0.0.1', port, timeout=10)) as http:
            http.request('POST','/api/phone-location-v1.php',json.dumps(dict(action=op,device_id=device)),headers)
            result = http.getresponse()
            text = result.read()
            assert result.status == status, (result.status, text[:200])
            return json.loads(text)

    assert not phone('meal_open', '', 401)['ok']
    assert phone('meal_status') == dict(ok=True, eligible=True)
    proof = phone('meal_open')['proof']
    payload = dict(account=member['id'], proof=proof)
    assert client.api('food-phone', payload) == dict(ok=True, ready=True)
    assert not client.api('food-phone', dict(payload, account='0'*32), 403)['ok']
    assert not client.api('food-phone', dict(payload, photo='unexpected'), 422)['ok']
    assert not client.api('food-phone', dict(payload, proof='invalid'), 422)['ok']
    assert not client.api('food-phone', dict(payload, proof=proof[:-1]+('1' if proof[-1]=='0' else '0')),403)['ok']
    with fit_db:
        fit_db.execute("UPDATE fit_users SET vp3_id='123'")
    assert not client.api('food-phone', payload, 403)['ok']
    with fit_db:
        fit_db.execute("UPDATE fit_users SET vp3_id='7'")
    print("PASS phone cookie, verified login-only connection, cross-account refusal and invitation validation")

    base = f'http://127.0.0.1:{client.port}/'
    def url():
        return base+'#upload-meal/'+phone('meal_open')['proof']

    with browser() as (ctx, errors):
        page = ctx.new_page()
        page.set_viewport_size(dict(width=390,height=844))
        def visit(target):
            page.goto(target, wait_until='domcontentloaded')
            settled(page)

        def camera_url():
            return url().replace('#upload-meal/', '?camera=meal#upload-meal/')

        if quick:
            # The dedicated camera skips the full diary editor. Use a real video track
            # from the supplied sample image, never a physical camera or member photo.
            page.add_init_script("""if(navigator.mediaDevices){
              window.shots=[]
              Object.defineProperty(navigator.mediaDevices,'getUserMedia',{value:async options=>{
                if(window.denyCamera)throw new DOMException('Denied','NotAllowedError')
                const sample=new Image()
                sample.src='/home/media/food.webp'
                await sample.decode()
                const c=document.createElement('canvas')
                c.width=600;c.height=800
                const p=c.getContext('2d')
                const stream=c.captureStream(10)
                const draw=()=>{p.drawImage(sample,0,0,600,800)}
                const timer=setInterval(()=>stream.active?draw():clearInterval(timer),100)
                draw()
                window.shots.push({options,stream})
                return stream
              }})
            }""")

        visit(camera_url() if quick else url())
        page.locator('[data-form=login]').wait_for()
        assert page.url==base+'#upload-meal' and not page.locator('#fdForm').count()
        # Intercept only the external navigation. Use the actual Cloud
        # authorization, local callback and post-login member session.
        page.route('https://vp3.me/connected-site-authorize.php**',
                   lambda route: route.fulfill(status=200,content_type='text/html',body='Local approval'))
        with page.expect_navigation(url='https://vp3.me/**') as navigation:
            page.click('[data-action=vp3-login]')
        dest = urlsplit(navigation.value.url)
        assert dest.path=='/connected-site-authorize.php'
        callback=approve_login(dest.path+'?'+dest.query)
        visit(base+callback)
        page.locator('.mealLens[open] #fdShutter:enabled' if quick else '#fdForm').wait_for()
        assert page.url==base+'#food' and not page.evaluate("sessionStorage.getItem('vp3.fitness.meal-return')")
        print('PASS real Continue with VP3 round trip resumes the verified', 'Meal Photo camera' if quick else 'meal editor')
        page.goto('about:blank')
        actions = []
        page.on('request',lambda req:actions.append(req.url))
        visit(url())
        page.locator('#fdForm').wait_for()
        assert page.url==base+'#food' and not any('upload-meal/' in u for u in actions)
        assert page.locator('#fdCapture').get_attribute('capture')=='environment'
        assert not page.evaluate('document.documentElement.scrollWidth>innerWidth')
        page.locator('#fdFile').set_input_files(vfit/'app/home/media/food.webp')
        page.wait_for_selector('#fdPreview img')
        page.fill('#fdTitle','Private lunch')
        page.click('#fdAdd')
        page.fill('[data-field=name]','Chicken')
        page.fill('[data-field=grams]','85')
        page.fill('[data-field=kcal]','165')
        assert not any('food-save' in u or 'ai-food' in u for u in actions)
        page.click('#fdSave')
        page.wait_for_selector('[data-entry] img')
        assert 'Private lunch' in page.inner_text('.fdEntry')
        assert page.locator('a[href="https://vp3.me/phone-location.php"]').count()==1
        assert sum('food-save' in u for u in actions)==1
        assert not any('ai-food' in u for u in actions)
        row=fit_db.execute('SELECT owner,photo_bytes,details,image FROM fit_food_entries').fetchone()
        assert row[0]==member['id'] and row[1]>0 and 'Private lunch' not in row[2] and 'data:image' not in row[3]
        assert not db.execute('SELECT 1 FROM vp3_fit_reports_v1').fetchone()
        print('PASS sign-in gate, mobile camera and gallery, preview, manual ingredients, explicit save and private diary')
        page.click('[data-entry]')
        page.wait_for_selector('#fdPreview img')
        assert page.input_value('[data-field=name]')=='Chicken'
        if quick:
            def lens():
                page.goto('about:blank')
                visit(camera_url())
                page.wait_for_selector('.mealLens[open] #fdShutter:enabled')
                assert page.url==base+'#food' and not page.locator('#fdForm').count()

            def shot(stage):
                if os.getenv('VP3_LENS_SHOTS'):
                    page.screenshot(path=os.path.join(os.environ['VP3_LENS_SHOTS'],'meal-'+stage+'.png'))

            lens()
            assert page.evaluate("shots[0].options.audio===false && shots[0].options.video.facingMode.ideal==='environment'")
            for width,height in [(320,568),(844,390),(390,844)]:
                page.set_viewport_size(dict(width=width,height=height))
                page.wait_for_timeout(120)
                assert page.eval_on_selector('.mealLens', 'd=>d.scrollHeight<=d.clientHeight+1&&d.scrollWidth<=d.clientWidth+1')
            shot('capture')
            before=sum('food-save' in u for u in actions)
            page.click('#fdShutter')
            page.wait_for_selector('#lensSubmit:enabled')
            assert page.evaluate('shots.every(s=>!s.stream.active)')
            page.click('#lensRetake')
            page.wait_for_selector('#fdShutter:enabled')
            page.click('#fdShutter')
            page.wait_for_selector('#lensSubmit:enabled')
            shot('review')
            assert sum('food-save' in u for u in actions)==before
            page.eval_on_selector('#lensSubmit','el=>{el.click();el.click()}')
            page.wait_for_selector('#lensDone:visible')
            assert 'Meal saved' in page.inner_text('#lensDone')
            assert sum('food-save' in u for u in actions)==before+1 and not any('ai-food' in u for u in actions)
            assert fit_db.execute('SELECT count(*) FROM fit_food_entries WHERE photo_bytes>0').fetchone()[0]==2
            assert not db.execute('SELECT 1 FROM vp3_fit_reports_v1').fetchone()
            assert not page.locator('#lensPhoto[src]').count()
            shot('saved')
            print('PASS full-screen owner camera, retake, double-tap submit, private photo-only meal, no AI or automatic report')
            page.click('#lensDiary')
            page.wait_for_selector('[data-entry] img')
            page.add_init_script('window.denyCamera=true')
            page.goto('about:blank')
            visit(camera_url())
            page.wait_for_selector('#lensNative:visible')
            assert page.locator('#fdCapture').get_attribute('capture')=='environment'
            page.locator('#fdFile').set_input_files(vfit/'app/home/media/food.webp')
            page.wait_for_selector('#lensSubmit:enabled')
            print('PASS denied permission offers native camera and local file fallback')
        late=url()
        with db:
            db.execute("UPDATE vp3_phone_devices_v1 SET device_status='revoked' WHERE id=?", (device,))
        if quick:
            page.click('#lensSubmit')
            page.wait_for_function("!document.querySelector('#lensSubmit').disabled && document.querySelector('#lensStatus').textContent!=='Saving…'")
            assert sum('food-save' in u for u in actions)==before+1
        assert not phone('meal_status')['eligible']
        assert not client.api('food-phone',payload,403)['ok']
        page.goto("about:blank")
        visit(late)
        page.wait_for_selector('.fd [role=alert]')
        assert not page.locator('#fdForm,[data-entry]').count() and not errors,errors
        print('PASS phone revoked after tap, no automatic analysis or upload, no browser exceptions')
