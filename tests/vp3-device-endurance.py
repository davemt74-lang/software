"""Single-host 15-minute endurance rehearsal. Only generated VP3M QA markers.
Runs isolated profiles with virtual devices, never a real user's microphone or camera.
Usage: python3 tests/vp3-device-endurance.py ../stoneward fixtures [seconds]"""
from pathlib import Path
from contextlib import ExitStack, contextmanager
import subprocess,sys,os,time,socket,tempfile,sqlite3,json
from playwright.sync_api import sync_playwright, expect

cloud=Path(__file__).resolve().parents[1]
peer=Path(sys.argv[1]).resolve()
fixture=Path(sys.argv[2]).resolve()
duration=int(sys.argv[3]) if len(sys.argv)>3 else 905
@contextmanager
def server(root):
    with socket.socket() as s:
        s.bind(('127.0.0.1',0))
        addr='127.0.0.1:'+str(s.getsockname()[1])
    with subprocess.Popen(['php','-S',addr,'-t',str(root)],stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL) as proc:
        try:
            for _ in range(100):
                try:
                    with socket.create_connection(('127.0.0.1',int(addr.split(':')[1])),.2):break
                except OSError:time.sleep(.05)
            yield 'http://'+addr
        finally:proc.terminate()

def start(p,url,d):
    # Measure the browser audio clock independently from the reader's seek bar.
    # This is test instrumentation only. No substitution for the output path.
    p.add_init_script('''{
        const native=window.AudioContext, contexts=[];
        window.AudioContext=class extends native {
            constructor(...args){super(...args);contexts.push(this)}
        };
        window.contextTimes=()=>contexts.map(c=>({seconds:c.currentTime,state:c.state}))
    }''')
    p.goto(url+'/vp3-player.php')
    p.set_input_files('#file',d/'media.vp3')
    p.set_input_files('#backup',d/'backup.vp3b')
    p.fill('#secret',(d/'secret').read_text().strip())
    p.set_input_files('#proof',[d/'root',d/'snapshot.vp3t'])
    p.click('#open')
    expect(p.locator('#verification')).to_contain_text('verified',ignore_case=True,timeout=30000)
    p.click('#repeat')
    p.evaluate("""()=>{
        window.report={order:[],stops:0,start:0,last:0,max:0,progress:0,prior:0};
        let r=window.report;
        setInterval(()=>{
            const position=Number(document.querySelector('#seek').value);
            const tracks=Array.from(document.querySelectorAll('.track'));
            const index=tracks.findIndex(b=>b.getAttribute('aria-current')==='true');
            const now=performance.now();
            if(index>=0 && index!==r.order.at(-1))r.order.push(index);
            if(position!==r.prior){
                if(!r.start)r.start=now;
                if(r.last)r.max=Math.max(r.max,now-r.last);
                if(position>r.prior)r.progress+=position-r.prior;
                r.last=now;r.prior=position
            }
            if(r.last && now-r.last>3000)r.stops++;
        },120)
    }""")

def lab(p,url):
    p.route('**/synthetic-load',lambda route:route.fulfill(content_type='text/html',body='<video muted playsinline></video>'))
    p.goto(url+'/synthetic-load')
    p.evaluate("""async()=>{
        const {FilesetResolver,PoseLandmarker}=await import('/assets/mediapipe/vision_bundle.mjs');
        const fs=await FilesetResolver.forVisionTasks('/assets/mediapipe/wasm');
        const pose=await PoseLandmarker.createFromOptions(fs,{baseOptions:{
            modelAssetPath:'/assets/mediapipe/pose_landmarker_lite.task',delegate:'CPU'},runningMode:'VIDEO',numPoses:1});
        const input=await navigator.mediaDevices.getUserMedia({audio:true,video:{width:320,height:240,frameRate:12}});
        const video=document.querySelector('video');video.srcObject=input;await video.play();
        const ctx=new AudioContext();
        await ctx.resume();
        const meter=ctx.createAnalyser(),audio=new Uint8Array(meter.fftSize)
        ctx.createMediaStreamSource(input).connect(meter);
        let n=0,voice=0,held=0,max=0;
        const canvas=document.createElement('canvas');canvas.width=320;canvas.height=240;const surface=canvas.getContext('2d',{willReadFrequently:true});let timer=setInterval(()=>{
            const img=new VideoFrame(video);held++;
            try{
                const t=performance.now();
                surface.drawImage(img,0,0,320,240);pose.detectForVideo(surface.getImageData(0,0,320,240),t);
                meter.getByteTimeDomainData(audio);
                if(audio.some(v=>Math.abs(v-128)>1)) voice++;
                max=Math.max(max,performance.now()-t);n++
            } finally {img.close();held--}
        },180);
        window.sample=()=>({n,voice,held,max});
        window.done=()=>{clearInterval(timer);input.getTracks().forEach(t=>t.stop());pose.close();ctx.close()}
    }""")
    p.wait_for_function('sample().n>3',timeout=12000)

with ExitStack() as scope:
    base=scope.enter_context(server(cloud))
    store=scope.enter_context(server(peer))
    temp=Path(scope.enter_context(tempfile.TemporaryDirectory()))
    pw=scope.enter_context(sync_playwright())
    browser=scope.enter_context(pw.chromium.launch(executable_path=os.environ.get('CHROMIUM_EXECUTABLE'),args=[
        '--use-fake-device-for-media-stream','--use-fake-ui-for-media-stream','--autoplay-policy=no-user-gesture-required',
        '--disable-background-timer-throttling','--disable-renderer-backgrounding','--disable-backgrounding-occluded-windows']))
    errors=[]
    def window():
        p=browser.new_page(viewport={'width':1152,'height':830})
        p.on('pageerror',lambda e:(len(errors)<2 and print(str(e)[:200],flush=True),errors.append(str(e)[:135])))
        return p
    camera=window()
    lab(camera,base)
    print('Virtual camera, microphone analyser and real CPU pose inference',camera.evaluate('sample()'),flush=True)
    pages=[window(),window()]
    for p,brand,url in zip(pages,['VP3','Stoneward'],[base,store]):
        start(p,url,fixture/brand)
        print(brand,'ready',flush=True)
    for p in pages:
        p.context.set_offline(True)
        p.click('#play')
        expect(p.locator('#output')).to_have_text('Playing',timeout=10000)
    camera.context.set_offline(True)
    # Disposable write/readback pressure. No storage failover inference.
    ledger=sqlite3.connect(temp/'records')
    ledger.execute('CREATE TABLE receipts(n INTEGER PRIMARY KEY, payload BLOB)')
    begin=time.monotonic()
    n=0
    while time.monotonic()-begin<duration:
        n+=1
        block=os.urandom(16000)
        ledger.execute('INSERT INTO receipts VALUES(?,?)',(n,block))
        ledger.commit()
        if n%15==0:
            with sqlite3.connect(temp/'mirror') as copy:
                ledger.backup(copy)
                assert copy.execute('SELECT payload FROM receipts WHERE n=?',(n,)).fetchone()[0]==block
            copy.close()
            print(n,'seconds',round(time.monotonic()-begin,1),camera.evaluate('sample()'),[p.evaluate('report.progress') for p in pages],flush=True)
        time.sleep(1)
    ledger.close()
    fields=camera.evaluate('sample()')
    camera.evaluate('done()')
    results=[p.evaluate('({...report,audioClocks:contextTimes()})') for p in pages]
    print(json.dumps(dict(seconds=time.monotonic()-begin,virtual=fields,players=results,errors=errors[:5],receipts=n)))
    assert not errors and fields['n']>=duration*2 and fields['held']==0 and fields['voice']>0
    for r in results:
        assert r['progress']>=duration*.98 and r['stops']==0
        if duration>=900:assert r['order'][:4]==[0,1,2,0]
    print('PASS virtual combined playback' if duration>=900 else 'PASS short functional smoke only')
