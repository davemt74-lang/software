"""Exercise an actual encrypted A-B-A test album with synthesized tone markers.
Use --sustain to measure 312 seconds continuously in each selected browser.
The WebKit mobile profile is a simulation. It does not test physical audio,
OS backgrounding, Bluetooth, cellular interruptions or a real iPhone.
"""
import argparse
import json
from pathlib import Path
from tempfile import TemporaryDirectory
import os
import statistics
import subprocess
import time

from playwright.sync_api import sync_playwright

ROOT=Path(__file__).resolve().parents[1]
parser=argparse.ArgumentParser()
parser.add_argument('store',type=Path,nargs='?',default=ROOT)
parser.add_argument('--engine',choices=['chromium','webkit'])
parser.add_argument('--bundled',action='store_true',help='Require the embedded offline MP3 decoder')
parser.add_argument('--edition',action='store_true',help='Use the encrypted Phase 8 edition with captions and a signed issue')
parser.add_argument('--sustain',action='store_true')
args=parser.parse_args()

def fixture(tmp):
    signal=tmp/'marker.mp3'
    # A different integer frequency each second. A stalled or repeated signal
    # cannot pass merely by incrementing a JavaScript playback timer.
    subprocess.run(['ffmpeg','-v','error','-f','lavfi','-i',
        'aevalsrc=0.3*sin(2*PI*(500+8*floor(t))*t):s=48000:d=312',
        '-ac','2','-c:a','libmp3lame','-b:a','256k','-reservoir','0',
        '-write_xing','0','-id3v2_version','0','-f','mp3',signal],check=True)
    subprocess.run(['node',ROOT/'tests/vp3-player-fixture.mjs',tmp,signal, *(['--edition'] if args.edition else [])],check=True)
    return tmp/'0'


BOOT="""async () => {
    const [{PrivateAudio},{openAlbum}]=await Promise.all([
        import('/assets/vp3-player/audio.mjs'),import('/assets/vp3m/reader.mjs')]);
    const [file,root,snapshot,backup,key]=document.querySelector('input').files;
    const bytes=async f=>new Uint8Array(await f.arrayBuffer());
    const album=window.album=await openAlbum(file,{root:await bytes(root),snapshot:await bytes(snapshot),
        backup:await bytes(backup),secret:await key.text()});
    if(album.info.status!=='provisional') throw Error(album.info.status);
    const audio=window.audio=new PrivateAudio();
    const original=AudioContext.prototype.createGain;
    window.records=[];window.events=[];
    // A passive test tap observes the actual output gain node inside the
    // audio graph. The test does not modify the renderer or derive the
    // measured frequency from the signed cue sheet.
    AudioContext.prototype.createGain=function() {
        const out=original.call(this);
        window.ctx=this;
        const node=window.tap=this.createScriptProcessor(8192,1,1);
        node.onaudioprocess=e=>{
          const data=e.inputBuffer.getChannelData(0);
          let crossings=0,energy=0;
          for(let i=0;i<data.length;i++) {
             energy+=data[i]*data[i];
             if(i&&data[i-1]<0&&data[i]>=0)++crossings;
          }
          records.push([audio.currentTime,energy/data.length,crossings*e.inputBuffer.sampleRate/data.length]);
        };
        out.connect(node);
        node.connect(this.destination);
        return out;
    };
    for(const event of ['statechange','error','ended'])
        audio.addEventListener(event,e=>events.push([event,audio.status,audio.currentTime,e.detail]));
    window.ids=album.info.order;
    audio.load(album,ids[0]);
    document.querySelector('button').onclick=()=>audio.play();
    return [audio.duration,ids.length];
}"""


def pitch(points,second):
    window=[hz for stamp,energy,hz in points if second+.3<=stamp<second+.94 and energy>.01]
    assert window,(second,points[-3:])
    value=statistics.median(window)
    expected=500+8*second
    assert abs(value-expected)<=12,(second,expected,value)
    return round(value)


def sustained(page,engine):
    start=time.monotonic()
    page.click('button')
    for until in [30,46,87,120,180,240,301,311,313]:
        page.wait_for_function("""t=>audio.currentTime>=t||audio.status==='error'||audio.status==='ended'""",
                               arg=until,timeout=100000)
        state=page.evaluate('[audio.status,audio.currentTime,records.slice(-2),events.slice(-2)]')
        print('CHECK',engine,round(time.monotonic()-start,1),'s',state,flush=True)
        assert state[0] in ('playing','ended'),state
    points,events=page.evaluate('[records,events]')
    assert [x[1] for x in events if x[0]=='statechange']==['paused','buffering','playing','ended'],events
    assert len([e for e in events if e[0]=='ended'])==1
    # Decoder output, not the time display, is the acceptance criterion.
    marks={at:pitch(points,at) for at in [1,30,37,44,45,61,86,120,180,240,300,310,311]}
    silent=[t for t,power,_ in points if 1<t<311 and power<.01]
    assert not silent,silent[:8]
    print('PASS',engine,'continuous playback, measured marker frequencies in Hz',marks,flush=True)


def controls(page,engine):
    page.evaluate('records.length=0;audio.load(album,ids[2],85.8)')
    page.click('button')
    page.wait_for_function('audio.currentTime>86.95')
    pitch(page.evaluate('records'),86)
    page.evaluate('audio.pause()')
    before=page.evaluate('audio.currentTime')
    page.wait_for_timeout(300)
    assert page.evaluate('audio.currentTime')==before
    page.evaluate('audio.seek(299.8)')
    page.click('button')
    page.wait_for_function('audio.currentTime>300.95')
    pitch(page.evaluate('records'),300)
    page.evaluate('audio.seek(audio.duration-.5)')
    page.wait_for_function("audio.status==='ended'")
    print('PASS',engine,'repeat occurrence seek, pause, 86 and 300 second signals and true end',flush=True)
    # A delayed failure from a previously selected occurrence must not affect
    # the next track, even if it is the same signed recording.
    page.evaluate('''async () => {
        let release,ready;
        const blocked=new Promise(resolve=>release=resolve);
        const started=new Promise(resolve=>ready=resolve);
        audio.load({...album,async *audioFrom(){
            ready();await blocked;throw Error('incomplete');
        }},ids[0]);
        const previous=audio.play();
        await started;
        audio.load(album,ids[2],44.8);
        await audio.play();
        release();
        await previous;
    }''')
    page.wait_for_function('audio.currentTime>45.95')
    assert page.evaluate("audio.occurrence===ids[2]&&audio.status==='playing'")
    pitch(page.evaluate('records'),45)
    # A suspend/resume exercise checks the Web Audio state handling only.
    # Real phone calls and hardware audio route changes need a device pass.
    page.evaluate('ctx.suspend()')
    page.wait_for_function("audio.status==='interrupted'")
    position=page.evaluate('audio.currentTime')
    page.wait_for_timeout(300)
    assert page.evaluate('audio.currentTime')==position
    page.click('button')
    page.wait_for_function('p=>audio.currentTime>p+.35',arg=position)
    page.evaluate('''async () => {
        audio.load({...album,async *audioFrom(){throw Error('incomplete')}},ids[0]);
        await audio.play();
    }''')
    assert page.evaluate("events.filter(e=>e[0]==='error').map(e=>e[3])")==['incomplete']
    assert page.evaluate("audio.status==='error'&&audio.paused&&audio.currentTime===0")
    print('PASS',engine,'stale decoder isolation, suspended audio clock, resume and source failure',flush=True)
    # The smallest legal clip contains only one MPEG frame. The signed B
    # track supplies a silent 960-byte test packet at the same rate.
    page.evaluate('''async () => {
        const packet=await album.audioRange(ids[1],0,960);
        audio.load({
            track:()=>({duration:.024,rate:48000,channels:2,samples:1152,
                detail:[48000,2,1,0,0,[[0,0]]]}),
            async *audioFrom(){yield {data:packet,discard:0}}
        },ids[1]);
        await audio.play();
    }''')
    page.wait_for_function("['error','ended'].includes(audio.status)")
    assert page.evaluate("audio.status==='ended'&&audio.currentTime===.024")
    print('PASS',engine,'single-frame 24 ms clip stopped at its signed end',flush=True)


def mono(page,engine,folder):
    # Exercise a second sample rate on the same output graph. This narrow
    # decoder test uses the existing QA signal and an independent seek table.
    file=folder/'mono.mp3'
    if not file.exists():
        subprocess.run(['ffmpeg','-v','error','-i',folder.parent/'marker.mp3','-t','15',
            '-ac','1','-ar','44100','-c:a','libmp3lame','-q:a','3','-reservoir','0',
            '-write_xing','0','-id3v2_version','0','-f','mp3',file],check=True)
    script="""import {prepareAudio} from './tools/vp3m/prepare-audio.mjs'
    import {openAsBlob} from 'node:fs'
    const source=await openAsBlob(process.argv[1])
    const {detail}=await prepareAudio(source,{approve:async o=>o.digest,trimStart:1105})
    console.log(JSON.stringify(detail))"""
    detail=json.loads(subprocess.check_output(['node','--input-type=module','-e',script,file],cwd=args.store))
    assert detail[0:2]==[44100,1] and len(detail[5])>=2
    page.set_input_files('input',file)
    page.evaluate("""detail=>{
        const file=document.querySelector('input').files[0]
        const [rate,channels,frames,head,tail,seeks]=detail
        const samples=frames*1152-head-tail
        const track={rate,channels,samples,duration:samples/rate,detail}
        audio.load({track:()=>track,async *audioFrom(id,start){
            const [frame,offset]=seeks.findLast(([n])=>n<=Math.max(0,Math.floor((head+start)/1152)-10))
            yield {data:new Uint8Array(await file.slice(offset).arrayBuffer()),discard:start+head-frame*1152}
        }},'mono',11.75)
        records.length=0
    }""",detail)
    page.click('button')
    page.wait_for_function("audio.status==='ended'||audio.status==='error'")
    assert page.evaluate("audio.status==='ended'&&audio.currentTime===audio.duration")
    pitch(page.evaluate('records'),12)
    print('PASS',engine,'44.1 kHz mono VBR after 48 kHz stereo, seek and true end',flush=True)


def exercise(p,engine,folder):
    options={'executable_path':os.environ['CHROMIUM_EXECUTABLE']} if engine=='chromium' else {}
    browser=getattr(p,engine).launch(**options)
    profile=p.devices['iPhone 11'] if engine=='webkit' else {}
    page=browser.new_page(**profile)
    errors=[]
    page.on('pageerror',lambda e:errors.append(str(e)))
    sources={'/assets/vp3-player/audio.mjs':args.store/'assets/vp3-player/audio.mjs'}
    if args.bundled:
        sources['/assets/vp3-player/offline-decoder.mjs']=args.store/'assets/vp3-player/offline-decoder.mjs'
    sources.update({'/assets/vp3m/'+f.name:f for f in (args.store/'assets/vp3m').glob('*.mjs')})
    def serve(route):
        name=route.request.url.removeprefix('http://localhost')
        if name=='/':
            route.fulfill(body='<input type=file multiple><button>Play</button>',content_type='text/html')
        elif name in sources:
            route.fulfill(path=sources[name],content_type='text/javascript')
        else:
            errors.append(name)
            route.abort()
    page.route('**/*',serve)
    page.goto('http://localhost/')
    page.set_input_files('input',[folder/f for f in ('media.vp3','root','snapshot.vp3t','backup.vp3b','secret')])
    if args.bundled:
        page.evaluate('''async () => {
            const {installDecoder}=await import('/assets/vp3-player/audio.mjs')
            const {decodeWindow}=await import('/assets/vp3-player/offline-decoder.mjs')
            installDecoder(decodeWindow)
            BaseAudioContext.prototype.decodeAudioData=()=>{throw Error('Unexpected native decoder')}
        }''')
    duration,n=page.evaluate(BOOT)
    assert n==3 and 312<=duration<313,(duration,n)
    # WebKit's offline emulation also intercepts local file reads. Deny
    # all page requests after loading the code, including loopback.
    def deny(route):
        errors.append(route.request.url)
        route.abort()
    page.route('**/*',deny)
    if engine=='chromium':
        page.context.set_offline(True)
    if args.sustain:
        sustained(page,engine)
    controls(page,engine)
    if args.bundled:
        mono(page,engine,folder)
    page.evaluate('audio.close()')
    browser.close()
    assert not errors,errors


with TemporaryDirectory() as temp,sync_playwright() as playwright:
    folder=fixture(Path(temp))
    for name in [args.engine] if args.engine else ['webkit','chromium']:
        exercise(playwright,name,folder)
