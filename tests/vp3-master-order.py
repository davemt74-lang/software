"""Rehearse release order, approval and hosted transitions with isolated synthetic originals."""
import hashlib
import json
import os
from pathlib import Path
import runpy
import sqlite3
import subprocess
import sys
import tempfile
import uuid
from playwright.sync_api import sync_playwright, expect

ROOT = Path(__file__).resolve().parents[1]
STORE = Path(sys.argv[1]).resolve()
sf = runpy.run_path(str(STORE/'tests/vp3-builder-stoneward.py'))
VP3 = """
import {startVp3BuilderFixture} from './tests/vp3-builder-fixture.mjs'
import fs from 'node:fs'
const f=await startVp3BuilderFixture(3)
try{
 fs.appendFileSync(f.root+'/includes/bootstrap.php',"putenv('VP3_DISPATCH_ORIGIN="+f.base+"');\\n")
 console.log(JSON.stringify([f.base,f.cookie,f.csrf,f.root,f.storage]))
 for await (const chunk of process.stdin) break
}finally{f.close()}
"""


def sha(data):
    return hashlib.sha256(data).hexdigest()


def seed_vp3(site):
    database = site/'data.sqlite'
    src = site/'uploads/artist-music/1/legacy.wav'
    other = src.with_name('return.wav')
    data = bytearray(src.read_bytes())
    data[44] = 2
    other.write_bytes(data)
    path = '/uploads/artist-music/1/return.wav'
    recording, asset = str(uuid.uuid4()), str(uuid.uuid4())
    with sqlite3.connect(database) as db:
        db.row_factory = sqlite3.Row

        def clone(table, where, **fields):
            row = dict(db.execute('SELECT * FROM '+table+' WHERE '+where).fetchone())
            row.update(fields)
            db.execute('INSERT INTO '+table+' ('+','.join(row)+') VALUES ('+','.join('?' for _ in row)+')',
                       list(row.values()))

        clone('tracks','id=42',id=1042,title='Second master',audio_path=path)
        clone('artist_catalog_tracks_v181','id=10',id=1010,title='Second master',source_track_id=1042,
              audio_path=path,track_number=2)
        clone('music_recordings_v1','catalog_track_id=10',recording_id=recording,current_asset_id=asset,
              source_track_id=1042,catalog_track_id=1010)
        clone('music_assets_v1','workspace_id=1',recording_id=recording,asset_id=asset,
              stored_path=path,source_fingerprint=sha(path.encode()),sha256=sha(data))
        db.executescript("""
        ALTER TABLE release_plans ADD COLUMN title TEXT;
        ALTER TABLE release_items ADD COLUMN track_id INTEGER;
        ALTER TABLE release_items ADD COLUMN release_id INTEGER;
        ALTER TABLE release_items ADD COLUMN sort_order INTEGER;
        INSERT INTO release_plans(id,workspace_id,title) VALUES(5,1,'Private rehearsal');
        INSERT INTO release_items(id,workspace_id,track_id,release_id,sort_order)
            VALUES(1,1,1042,5,2),(2,1,42,5,1),(3,1,42,5,3);
        CREATE TABLE music_provider_publications_v1(workspace_id INTEGER,asset_id TEXT,audio_sha256 TEXT,
              recording_id TEXT,catalog_track_id INTEGER,site_id TEXT,grant_id TEXT);
        """)

    def change(kind):
        with sqlite3.connect(database) as db:
            db.execute({
                'drift':'UPDATE release_items SET sort_order=0 WHERE id=1',
                'restore':'UPDATE release_items SET sort_order=2 WHERE id=1',
                'host':"""INSERT INTO music_provider_publications_v1
                          SELECT workspace_id,asset_id,sha256,recording_id,10,'test-site','test-grant'
                          FROM music_assets_v1 WHERE stored_path LIKE '%legacy.wav'""",
                'credits':"UPDATE tracks SET credits='Different' WHERE id=42",
                'remove':'DELETE FROM artist_catalog_tracks_v181 WHERE id=10'
            }[kind])
    return change


def seed_stoneward(site):
    src = site/'storage/media/take.wav'
    data = bytearray(src.read_bytes())
    data[44] = 2
    src.with_name('second.wav').write_bytes(data)
    second = json.loads(sf['cli'](site, """
        $take=sf_media_register_existing_file('storage/media/second.wav','second.wav',1);
        sf_media_attach((int)$take['id'],'track','song-1','master_audio',
            ['public_visible'=>false,'download_allowed'=>false]);
        echo json_encode($take);
    """))
    catalog = site/'data/catalog.json'
    tracks = json.loads(catalog.read_bytes())
    tracks[1].update(private_master_audio='api/media.php?id='+second['uuid'],
                     media_private_master_asset=second['id'],audio_publishing_mode='preview_master_split')
    catalog.write_text(json.dumps(tracks))
    release = site/'data/releases.json'
    releases = json.loads(release.read_bytes())
    sequence = ['song-0','song-1','song-0']
    releases[0]['track_ids'] = sequence
    release.write_text(json.dumps(releases))

    def change(kind):
        releases=json.loads(release.read_bytes())
        tracks=json.loads(catalog.read_bytes())
        if kind in ('drift','restore'):
            releases[0]['track_ids'] = sequence if kind=='restore' else ['song-1','song-0','song-0']
            release.write_text(json.dumps(releases))
            return
        if kind=='host':
            # A publisher's own local catalog record now uses its confirmed
            # VP3 host. No live connection, service or customer data is involved.
            marker = dict(installation_id=str(uuid.uuid4()),site_id=str(uuid.uuid4()),workspace_id=1,
                site_revision=1,recording_id=str(uuid.uuid4()),source_key=sha(b'stoneward-track:song-0'),
                asset_id=str(uuid.uuid4()),sha256=sha(b'listening-copy'),byte_size=1024,verified_ms=100)
            tracks[0]['vp3_hosted'] = marker
            state = dict(schema='stoneward_vp3_music_v1',revision=2,imports=[],receipts=[],connection={
                **{k:marker[k] for k in ('installation_id','site_id','workspace_id','site_revision')},
                'recording_ids':[marker['recording_id']],
                'hosting_proofs':{marker['recording_id']:sha('|'.join(map(str,marker.values())).encode())}})
            (site/'storage/vp3-music').mkdir(exist_ok=True)
            (site/'storage/vp3-music/state.json').write_text(json.dumps(state))
        if kind=='credits':
            tracks[0]['credits']='Different'
        if kind=='remove':
            del tracks[0]
        catalog.write_text(json.dumps(tracks))
    return change


def exercise(browser, base, site, vault, cookie=None, csrf=None):
    vp=bool(cookie)
    release = 'release-5' if vp else 'release-0'
    api_url=base+('/api/vp3-builder.php?workspace=1&op=' if vp else '/admin/api/vp3-builder.php?op=')
    with browser.new_context(viewport={'width':390,'height':840}) as ctx:
        page=ctx.new_page()
        if vp:
            name,value=cookie.split(';')[0].split('=',1)
            ctx.add_cookies([{'name':name,'value':value,'url':base}])
            ctx.set_extra_http_headers({'X-User':'11'})
            change=seed_vp3(site)
        else:
            csrf=sf['login'](page,base)
            change=seed_stoneward(site)
            release_row=json.loads((site/'data/releases.json').read_bytes())[0]
            result=ctx.request.post(base+'/admin/api/releases.php',data={'release':release_row},
                                    headers={'X-CSRF-Token':csrf})
            assert result.status==200 and result.json()['release']['track_ids']==release_row['track_ids']

        def call(op, data=None, code=200):
            r=(ctx.request.get(api_url+op) if data is None else
               ctx.request.post(api_url+op,data=data,headers={'X-VP3-Builder':csrf}))
            assert r.status==code,(op,r.status,r.body()[:180])
            return r.json()

        draft=call('create',dict(kind='album',request=uuid.uuid4().hex,title='Private rehearsal',release=release))['draft']

        def update(action, value, expect_code=200):
            nonlocal draft
            response=call(action,dict(id=draft['id'],rev=draft['rev'],**value),expect_code)
            if expect_code==200:
                draft=response['draft']

        catalog=call('library&id='+draft['id'])
        ids=[r['id'] for r in catalog['items'][:3]]
        assert len(ids)==3 and ids[0]==ids[2]!=ids[1]
        assert [r['position'] for r in catalog['items'][:3]]==[1,2,3]
        batch=dict(listing=catalog['listing'],selection=[0,1,2])
        update('import-list',{**batch,'selection':[0,0,2]},409)
        change('drift')
        update('import-list',batch,409)
        assert not call('open&id='+draft['id'])['draft']['tracks']
        change('restore')
        page.goto(base+('/vp3-builder.php?workspace=1&release=' if vp else '/admin/vp3-builder.php?release=')+release)
        expect(page.locator('#choices :checked')).to_have_count(3)
        page.click('#attach')
        expect(page.locator('[data-repeat]')).to_have_count(3)
        page.click('[data-section="4"]')
        expect(page.locator('#orderComparison ol')).to_have_count(3)
        assert page.evaluate('document.documentElement.scrollWidth<=innerWidth+1')
        draft=call('open&id='+draft['id'])['draft']
        tracks=draft['tracks']
        assert len(set(t['id'] for t in tracks))==3
        assert tracks[0]['source']==tracks[2]['source']!=tracks[1]['source']
        for i in [0,2]:
            tracks[i].update(language='en',lyricCues='00:00.000 --> 00:00.020\nCue '+str(i+1))
        stale=draft['orderReview']
        update('save',{'edit':draft})
        assert draft['tracks'][0]['lyricCues']!=draft['tracks'][2]['lyricCues']
        approved={}
        for track in tracks[:2]:
            sid=track['source']
            update('prepare',{'source':sid})
            approved[sid]=draft['files'][sid]['preview']['digest']
        args=dict(approved=approved,rights=True,orderReview=draft['orderReview'])
        update('build',{**args,'orderReview':stale},409)
        change('drift')
        update('build',args,409)
        change('restore')
        update('build',args)
        confirm=dict(confirm=True,digest=draft['candidate']['digest'])
        change('drift')
        update('freeze',confirm,409)
        change('restore')
        update('freeze',confirm)
        edition=draft['editions'][0]
        assert len(edition['pins'])==2 and len(edition['trackSlots'])==3
        desk=dict(id=draft['id'],edition=edition['edition'])
        initial=call('dispatch',desk)
        assert initial['manufacture'] and not initial['productionSales']
        change('host')
        blocked=call('dispatch',desk)
        assert not blocked['manufacture'] and not blocked['sell'] and blocked['sourceReview']
        request=dict(action='create',quantity=1,kind='usb',request=uuid.uuid4().hex,approved=True,**desk)
        call('production',request,403)
        approval=dict(masterRights=True,masterApproval=blocked['sourceReview'])
        call('production',{**request,**approval,'masterApproval':'f'*64},403)
        call('orders',{**desk,**approval,'action':'list'})
        call('production',{**request,**approval},403)
        approval.update(call('dispatch',{**desk,**approval,'reviewStock':request}))
        call('production',{**request,**approval,'quantity':2},403)
        call('production',{**request,**approval,'request':uuid.uuid4().hex},403)
        held=next(vault.glob('*/objects/'+draft['files'][tracks[0]['source']]['digest']))
        original=held.read_bytes()
        held.write_bytes(original+b'x')
        call('production',{**request,**approval},403)
        held.write_bytes(original)
        run=call('production',{**request,**approval})
        assert run['slots']==call('production',{**request,**approval})['slots']
        call('production',{**request,'request':uuid.uuid4().hex},403)
        rights={k:approval[k] for k in ('masterRights','masterApproval')}
        start=dict(action='start',run=run['run']['id'],slot=1,station=uuid.uuid4().hex,request=uuid.uuid4().hex)
        job=call('production',{**desk,**rights,**start})
        card=job['cards'][0]
        station={'X-VP3-'+k:job[k] for k in ('station','job','signature')}
        url=api_url+'factory&id='+draft['id']+'&edition='+edition['edition']+'&unit='+card['unit']
        assert ctx.request.get(url,headers=station).status==403
        station['X-VP3-Source-Review']=approval['masterApproval']
        image=ctx.request.get(url,headers=station)
        assert image.status==200 and sha(image.body())==card['digest']

        # Confirm a fresh digital reservation in the actual operator UI.
        page.reload()
        page.click('[data-section="4"]')
        dialogs=[]
        def approve(dialog):
            dialogs.append(dialog.message)
            dialog.accept()
        page.on('dialog',approve)
        page.click('[data-dispatch]')
        page.click('[data-act=reserve]')
        expect(page.locator('.unit-row a').first).to_be_visible(timeout=15000)
        assert len(dialogs)==2 and 'Hosting changed' in dialogs[0] and 'current rights' in dialogs[1]
        invitation=page.locator('.unit-row a').first.get_attribute('href')
        unit=invitation.split('#')[1].split('-')[0]
        listener=browser.new_context()
        guest=listener.new_page()
        guest.goto(invitation)
        guest.click('.own-device')
        guest.click('.new-profile')
        expected=invitation.split('#')[0]+'?unit='+unit+'&name=media.vp3'
        assert listener.request.get(expected).status==403
        def download(button):
            with guest.expect_download() as result:
                guest.click(button)
            return result.value.path()
        backup=download('.get-backup')
        secret=download('.get-secret').read_text().strip()
        retry=download('.get-retry')
        guest.check('.confirm-save')
        guest.set_input_files('.check-backup',backup)
        guest.fill('.check-secret',secret)
        guest.set_input_files('.check-retry',retry)
        guest.click('.test-recovery')
        expect(guest.locator('.check-status')).to_contain_text('checked locally')
        guest.click('.commit')
        expect(guest.locator('.delivery')).to_be_visible(timeout=30000)
        order=call('orders',{**desk,**rights,'action':'list'})['orders'][0]
        call('orders',{**desk,**rights,'action':'simulate','order':order['id'],'result':'cleared'})
        guest.click('.check-again')
        expect(guest.locator('.message')).to_contain_text('Payment confirmed')
        guest.check('.confirm-save')
        guest.click('.commit')
        expect(guest.locator('.delivery a[download="media.vp3"]')).to_be_visible(timeout=30000)
        sold=listener.request.get(expected)
        assert sold.status==200 and sold.body().startswith(b'VP3M')
        change('credits')
        call('production',{**request,**approval,'request':uuid.uuid4().hex},403)
        change('remove')
        call('production',{**request,**approval,'request':uuid.uuid4().hex},403)
        file=ctx.request.get(api_url+'file&id='+draft['id']+'&edition='+edition['edition']+'&name=media.vp3')
        assert file.status==200 and sha(file.body())==edition['digest']
        repeat=listener.request.get(expected)
        assert repeat.status==200 and sha(repeat.body())==sha(sold.body())
        assert ctx.request.get(expected).status==403
        listener.close()
        assert call('dispatch',desk)['productionSales'] is False
        print('PASS', 'VP3' if vp else 'Stoneward', 'A-B-A, two cue sheets, stale import/build/freeze, host switch, fresh USB and digital approval, private listener retrieval after delisting')


with tempfile.TemporaryDirectory() as folder,sync_playwright() as pw:
    os.environ.update(VP3_DISPATCH_MODE='private-test',VP3_DISPATCH_STORAGE=str(Path(folder)/'register'),
        VP3_DISPATCH_ORIGIN='http://127.0.0.1',VP3_DISPATCH_SITE='test-cloud',VP3_DISPATCH_CENTS='999',
        VP3_DISPATCH_SELLERS='vp3:11,stoneward:1',VP3_DISPATCH_MAKERS='vp3:11,stoneward:1',
        VP3_DISPATCH_WORKER=str(ROOT/'tools/vp3m/dispatch.mjs'))
    with pw.chromium.launch(executable_path=os.getenv('CHROMIUM_EXECUTABLE')) as browser:
        with subprocess.Popen(['node','--input-type=module','-e',VP3],cwd=ROOT,stdin=subprocess.PIPE,
                              stdout=subprocess.PIPE,text=True) as proc:
            try:
                base,cookie,csrf,source,vault=json.loads(proc.stdout.readline())
                exercise(browser,base,Path(source),Path(vault),cookie,csrf)
                os.environ.update(VP3_DISPATCH_ORIGIN=base,VP3_DISPATCH_SITE='test-stoneward')
                with sf['serve'](seconds=3) as (site,other):
                    exercise(browser,other,site,site.parent/'vault')
            finally:
                proc.stdin.close()
