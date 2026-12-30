"""Cross-store private output checks with disposable signed A-B-A albums.
Run python3 tests/vp3-private-output.py ../stoneward [--engine webkit].
Requires Node 24, FFmpeg, PHP and Playwright. Device changes are simulated.
"""

import argparse
import os
from pathlib import Path
import runpy
import subprocess
import tempfile
from time import monotonic

from playwright.sync_api import sync_playwright, expect

ROOT = Path(__file__).resolve().parents[1]
site = runpy.run_path(str(ROOT / 'tests/vp3-music-offline.py'))['site']
expect.set_options(timeout=30000)


def fixtures(folder):
    # The album has chapter cues through 311 s. The film has its own AAC tone,
    # so a paused MP3 alone cannot establish that interrupted output is safe.
    marker = folder / 'marker.mp3'
    ffmpeg = ['ffmpeg', '-v', 'error', '-nostdin', '-f', 'lavfi', '-i']
    subprocess.run(ffmpeg + ['sine=frequency=450:sample_rate=48000:duration=312',
                              '-ac', '2', '-c:a', 'libmp3lame', '-b:a', '256k', '-reservoir', '0',
                              '-write_xing', '0', '-id3v2_version', '0', marker], check=True)
    subprocess.run(ffmpeg + ['color=c=teal:s=32x32:r=10:d=12', '-f', 'lavfi', '-i',
                              'sine=frequency=730:sample_rate=48000:duration=12', '-ac', '2',
                              '-c:v', 'libx264', '-profile:v', 'baseline', '-pix_fmt', 'yuv420p',
                              '-c:a', 'aac', '-movflags', '+faststart', folder / 'output.mp4'], check=True)
    subprocess.run(['node', ROOT / 'tests/vp3-player-fixture.mjs', folder, marker,
                    '--edition', '--recovery', '--output-qa'], check=True)


# Delay one real operation without changing its results. Observe scheduled
# Web Audio starts and keep the actual Media Session callbacks to dispatch
# out of order. No production-only switches or device enrollment.
OBSERVE = """
if (window === window.top) {
    const q=window.qa={group:'A',starts:0,actions:{},hold:null}
    navigator.mediaDevices.enumerateDevices=async()=>[
        {kind:'audiooutput',deviceId:'default',groupId:q.group},
        {kind:'audiooutput',deviceId:'a',groupId:'A'},
        {kind:'audiooutput',deviceId:'b',groupId:'B'}]
    q.change=()=>{
        q.group=q.group==='A'?'B':'A'
        navigator.mediaDevices.dispatchEvent(new Event('devicechange'))
        return !document.getElementById('output-warning').hidden
    }
    const original=AudioBufferSourceNode.prototype.start
    AudioBufferSourceNode.prototype.start=function(...args){
        q.starts++
        return original.apply(this,args)
    }
    for(const [name,target,method] of [
        ['decode', OfflineAudioContext.prototype, 'decodeAudioData'],
        ['film', Blob.prototype, 'arrayBuffer']
    ]){
        const read=target[method]
        target[method]=function(...args){
            const value=read.apply(this,args)
            if(q.hold!==name)return value
            q.hold=null
            return value.then(result=>new Promise(resolve=>{
                q.release=()=>{q.release=null;resolve(result)}
            }))
        }
    }
    if(!navigator.mediaSession) Object.defineProperty(navigator,'mediaSession',{value:{}})
    const system=navigator.mediaSession, install=system.setActionHandler?.bind(system)
    system.setActionHandler=(name,handler)=>{
        q.actions[name]=handler
        install?.(name,handler)
    }
    // Hold the real sandbox controller's next Play request in transit.
    addEventListener('message',e=>{
        if(e.data!=='vp3-controller-ready-v1'||e.ports.length!==1)return
        const port=e.ports[0]
        port.addEventListener('message',event=>{
            if(!q.queuePlay || JSON.parse(event.data).action!=='play')return
            q.queuePlay=false
            event.stopImmediatePropagation()
            const receive=port.onmessage
            q.deliver=()=>receive.call(port,event)
        })
    })
}
"""


def exercise(browser, options, repo, src):
    with site(repo) as (base, _), browser.new_context(**options) as ctx:
        errors = []
        p = ctx.new_page()
        p.on('pageerror', lambda err: errors.append(str(err)))
        p.add_init_script(OBSERVE)
        p.goto(base + '/vp3-player.php')
        p.set_input_files('#file', src / 'media.vp3')
        expect(p.locator('#restore')).to_be_visible()
        p.set_input_files('#backup', src / 'backup.vp3b')
        p.fill('#secret', (src / 'secret').read_text().strip())
        p.set_input_files('#proof', [src / 'root', src / 'snapshot.vp3t'])
        p.click('#open')
        expect(p.locator('#verification')).to_contain_text('verified', ignore_case=True)
        output, warning = p.locator('#output'), p.locator('#output-warning')
        movie = p.locator('#panel video')

        def wait(predicate, arg=None):
            # Page CSP prohibits eval in injected polling callbacks.
            deadline = monotonic() + 12
            while not p.evaluate(predicate, arg):
                if monotonic() > deadline:
                    raise AssertionError(predicate)
                p.wait_for_timeout(50)

        def change():
            assert p.evaluate('qa.change()'), 'output did not block synchronously'
            expect(warning).to_be_visible()
            expect(output).to_have_text('Paused')

        def quiet():
            previous = p.evaluate('qa.starts')
            p.wait_for_timeout(250)
            expect(output).to_have_text('Paused')
            assert p.evaluate('qa.starts') == previous, 'audio scheduled during interruption'

        def confirm():
            p.click('#output-confirm')
            expect(warning).to_be_hidden()
            quiet()

        def ready():
            wait("""()=>{
                const v=document.querySelector('#panel video')
                return v && v.controls && v.src.startsWith('blob:') && v.readyState && !v.seeking
            }""")
            assert movie.evaluate('v=>v.paused && !v.muted && v.volume>0')

        def blocked_film():
            expect(movie).to_have_count(1)
            assert movie.evaluate("v=>v.paused && v.muted && !v.controls && !v.hasAttribute('src')")
            mark = movie.evaluate('v=>{v.play().catch(()=>{}); return v.currentTime}')
            quiet()
            assert movie.evaluate("v=>v.paused && v.muted && !v.controls && !v.hasAttribute('src')")
            assert abs(movie.evaluate('v=>v.currentTime') - mark) < .025
            expect(warning).to_be_visible()

        p.click('#devices summary')
        p.click('#allow-control')
        control = p.frame_locator('#control-client iframe')
        expect(control.locator('output')).to_have_text('Paused')
        p.click('#play')
        expect(output).to_have_text('Playing')
        assert p.evaluate('qa.starts>0')
        control.locator('button[value=pause]').click()
        expect(output).to_have_text('Paused')
        p.evaluate('()=>{qa.queuePlay=true;qa.oldPlay=qa.actions.play;qa.oldNext=qa.actions.nexttrack}')
        control.locator('button[value=play]').click()
        wait('typeof qa.deliver === "function"')
        expect(output).to_have_text("Paused")
        expect(p.locator("#now")).to_contain_text("Rising Signal")
        p.click('#play')
        expect(output).to_have_text('Playing')
        # Change just the default group, keeping both physical outputs listed.
        change()
        expect(p.locator('#control-client iframe')).to_have_count(0)
        expect(p.locator('#allow-control')).to_be_disabled()
        p.evaluate("""()=>{
            document.getElementById('output-confirm').click()
            qa.deliver();qa.oldPlay();qa.oldNext()
        }""")
        expect(warning).to_be_visible()
        p.click('#play')
        quiet()
        expect(p.locator('#now')).to_contain_text('Rising Signal')
        confirm()
        # Neither confirming locally nor a callback queued on the old route
        # may restart playback. A fresh owner play action remains usable.
        p.evaluate('qa.oldPlay();qa.oldNext()')
        quiet()
        expect(p.locator('#now')).to_contain_text('Rising Signal')

        p.evaluate("qa.hold='decode'")
        p.click('#play')
        wait('typeof qa.release === "function"')
        starts = p.evaluate('qa.starts')
        change()
        confirm()
        p.evaluate('qa.release()')
        quiet()
        assert p.evaluate('qa.starts') == starts, 'stale audio decode started'
        p.click('#play')
        expect(output).to_have_text('Playing')
        p.click('#play')
        expect(output).to_have_text('Paused')
        print('PASS', src.name, 'to', repo.name, 'default-only switch, controller, OS actions, delayed decode', flush=True)

        # Interrupt the encrypted film read before the element receives a URL.
        p.evaluate("qa.hold='film'")
        p.locator('#tabs button').filter(has_text='Studio film').first.click()
        wait('typeof qa.release === "function"')
        change()
        p.evaluate('qa.release()')
        blocked_film()
        confirm()
        ready()
        movie.evaluate('v=>v.play()')
        wait("document.querySelector('#panel video').currentTime>0.4")
        # Capture the time and issue the device notification in the same task.
        position = movie.evaluate("""v=>{
            if(v.paused || v.muted || !v.volume)throw Error('film did not play with audio')
            const t=v.currentTime
            if(!qa.change())throw Error('film not blocked synchronously')
            return t
        }""")
        blocked_film()
        confirm()
        ready()
        assert abs(movie.evaluate('v=>v.currentTime') - position) < .25, 'lost film position'
        movie.evaluate('v=>v.play()')
        wait("v=>document.querySelector('#panel video').currentTime>v+.1", arg=position)
        movie.evaluate('v=>v.muted=true')
        change()
        confirm()
        wait("""()=>{
            const v=document.querySelector('#panel video')
            return v && v.readyState && v.controls && v.paused && v.muted
        }""")
        p.click('#close')
        assert not errors, errors
        print('PASS', src.name, 'to', repo.name, 'deferred film, active AAC film, source removal, time and mute preference', flush=True)


if __name__ == '__main__':
    cli = argparse.ArgumentParser()
    cli.add_argument('peer', type=Path)
    cli.add_argument('--engine', choices=['chromium', 'webkit'], default='chromium')
    args = cli.parse_args()
    with tempfile.TemporaryDirectory() as folder, sync_playwright() as pw:
        fixtures(Path(folder))
        launch = {'executable_path': os.getenv('CHROMIUM_EXECUTABLE')} if args.engine == 'chromium' else {}
        mobile = {k: v for k, v in pw.devices['iPhone 11'].items() if k != 'default_browser_type'}
        with getattr(pw, args.engine).launch(**launch) as browser:
            for host, name in [(ROOT, 'Stoneward'), (args.peer.resolve(), 'VP3')]:
                exercise(browser, mobile if args.engine == 'webkit' else {}, host, Path(folder) / name)
