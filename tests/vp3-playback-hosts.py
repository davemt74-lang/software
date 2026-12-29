"""Phase 5 host handoff checks. Use local fixtures and silent guest tracks.

Run python3 -B software/tests/vp3-playback-hosts.py stoneward from their parent.
These tests inspect what leaves each public host. The player suite separately
checks the owner credentials, decoder, file import and private playback.
"""
from contextlib import contextmanager
import json
from pathlib import Path
import runpy
import subprocess
import sys
import tempfile
from playwright.sync_api import expect, sync_playwright


VP = Path(__file__).resolve().parents[1]
SF = Path(sys.argv[1]).resolve()
stream = runpy.run_path(str(SF / 'tests/live-streaming.py'))

# Record exactly what an unrelated destination handler could see. An empty
# referrer and an unadorned target prevent public page state and credentials
# from becoming player inputs. Neither fixture replaces the public player.
receiver = """<?php
header('Content-Type: application/json');
echo json_encode([$_SERVER['REQUEST_METHOD'], $_SERVER['REQUEST_URI'],
    $_SERVER['HTTP_REFERER'] ?? null, file_get_contents('php://input')]);
"""


@contextmanager
def hosts():
    fixture = """
        import {startMusicDiscoveryFixture} from './tests/music-discovery-fixture-v1.mjs';
        import {musicAnalyticsFixture} from './tests/music-analytics-fixture-v1.mjs';
        const artist=await startMusicDiscoveryFixture({research:false});
        try {
            const workspace=await musicAnalyticsFixture();
            try {
                console.log(JSON.stringify([artist.base,artist.root,workspace.base,workspace.root]));
                for await(const _ of process.stdin)break;
            } finally {workspace.close();}
        } finally {artist.close();}
    """
    with subprocess.Popen(['node','--input-type=module','-e',fixture],cwd=VP,
            text=True,stdin=subprocess.PIPE,stdout=subprocess.PIPE) as process:
        try:
            artist,root,workspace,ws_root=json.loads(process.stdout.readline())
            with tempfile.TemporaryDirectory(prefix='vp3-player-hosts-') as temp:
                site=Path(temp)
                stream['seed'](site)
                for folder in [site,Path(root),Path(ws_root)]:
                    (folder/'vp3-player.php').write_text(receiver)
                with stream['server'](site) as url:
                    yield artist,workspace,site,url
        finally:
            process.stdin.close()


def follow(page, selector):
    anchor=page.locator(selector+' a[data-open-vp3]')
    expect(anchor).to_have_text('Open .vp3')
    assert anchor.get_attribute('target') in [None, '_self']
    with page.expect_navigation() as response:
        anchor.click()
    assert response.value.status==200
    assert response.value.json()==['GET','/vp3-player.php',None,'']


def check(browser,engine,artist,workspace,site,url):
    phone=engine=='webkit'
    view={'width':390,'height':844} if phone else {'width':1366,'height':900}
    page=browser.new_page(viewport=view,is_mobile=phone,has_touch=phone,service_workers='block')
    page.set_default_timeout(18000)
    page.set_extra_http_headers({'X-User':'11'})
    page.goto(workspace+'/music-workspace.php?workspace=1')
    follow(page,'.music-actions')
    page.goto(artist+'/dawn-ensemble?music_track=501#music-track-501')
    follow(page,'[data-profile-music]')
    page.close()
    print('PASS',engine,'Workspace and artist music open private reader without URL state or referrer')

    stream['cli'](site,"sf_site_settings_update(['homepage_template'=>'live_streaming','guest_song_previews'=>true]);")
    page=browser.new_page(viewport=view,is_mobile=phone,has_touch=phone,service_workers='block')
    page.set_default_timeout(18000)
    page.goto(url+'/?view=music')
    page.click('#play')
    page.wait_for_function('()=>{const a=document.querySelector("#persistentAudio");return !a.paused && a.currentTime>.1}')
    assert page.evaluate('persistentAudio.duration>59.9 && persistentAudio.duration<=60')
    page.click('#player [data-action=queue]')
    # Pause the public engine on explicit handoff, even before navigation.
    page.evaluate("""document.addEventListener('click',e=>{
        if(e.target.closest('[data-open-vp3]')) e.preventDefault()
    },{once:true})""")
    page.click('#sheet a[data-open-vp3]')
    page.wait_for_function('()=>document.querySelector("#persistentAudio").paused')
    assert page.evaluate('document.documentElement.scrollWidth<=innerWidth')
    follow(page,'#sheet')
    page.goto(url+'/?view=music')
    if phone:
        page.click('[data-action=menu]')
    follow(page,'#sheet' if phone else '#rail')
    print('PASS',engine,'60 s public limit, sticky player queue pause, streaming navigation, isolated handoff')
    stream['cli'](site,"sf_site_settings_update(['homepage_template'=>'classic']);")
    page.goto(url+'/?view=music')
    assert page.locator('#queueDrawer a[data-open-vp3]').count()==1
    follow(page,'.module')
    page.goto(url+'/')
    page.click('#menuButton')
    follow(page,'#menuPanel')
    print('PASS',engine,'main menu and queue expose private reader')
    page.close()


def cache_boundary():
    # A public fallback must not mask an offline failure or expose a cached
    # private response. Dispatch realistic navigation and same-origin GETs.
    js = """
        import fs from 'node:fs';
        import vm from 'node:vm';
        import assert from 'node:assert/strict';
        const scope='https://store.example.invalid/music/';
        for(const file of process.argv.slice(1)){
            const handlers=[];
            const self={registration:{scope}, location:new URL(scope+'service-worker.js'),
                addEventListener:(type,fn)=>{if(type==='fetch') handlers.push(fn)}};
            vm.runInNewContext(fs.readFileSync(file,'utf8'),{URL,self,location:self.location,console});
            assert.ok(handlers.length);
            for(const path of ['vp3-player.php','vp3-player.php?offline=1','vp3-claim.php',
                    'vp3-claim.php?name=media.vp3','vp3-claim.php?name=snapshot.vp3t']){
                for(const mode of ['navigate','same-origin']){
                    const request={method:'GET',mode,url:scope+path};
                    for(const handler of handlers){
                        handler({request,respondWith:()=>assert.fail('private fallback for '+path)});
                    }
                }
            }
        }
    """
    subprocess.run(['node','--input-type=module','-e',js,SF/'service-worker.js',
        VP/'phone-service-worker-v1.js'],check=True)
    print('PASS public service workers leave player, private claims and downloads alone')


if __name__=='__main__':
    cache_boundary()
    with hosts() as pair, sync_playwright() as pw:
        for engine in ('chromium','webkit'):
            browser=stream['launch'](pw,engine)
            try:
                check(browser,engine,*pair)
            finally:
                browser.close()
