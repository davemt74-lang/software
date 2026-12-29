"""Time actual decoded output of the Phase 5 private player.

Run with the two large disposable A-B-A fixtures from vp3-player-fixture.mjs.
Use synthetic QA files only. Both input modes use the same protected edition.
A fresh reader and AudioContext are created for each trial. The clock starts
after page load and file selection. Automatic browser and OS caches can warm.
The iPhone 11 profile is desktop WebKit emulation. These tests measure PCM at
the output gain node, not physical speakers or an iPhone's audio hardware.
"""
import argparse
from contextlib import contextmanager
import hashlib
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
import json
import math
import os
from pathlib import Path
import re
from threading import Thread
from playwright.sync_api import sync_playwright

ROOT=Path(__file__).resolve().parents[1]
parser=argparse.ArgumentParser()
parser.add_argument('editions',type=Path,help='Parent containing the 118 and 255 test directories')
parser.add_argument('peer',type=Path,nargs='?',default=ROOT)
parser.add_argument('--trials',type=int,default=30)
parser.add_argument('--engine',choices=['chromium','webkit'])
parser.add_argument('--size',choices=['118','255'])
parser.add_argument('--source',choices=['file','http'])
args=parser.parse_args()
if args.trials < 1 or args.trials > 1000:
    parser.error('Select 1 to 1000 trials')


@contextmanager
def server(project,folder):
    files={'/assets/vp3-player/audio.mjs':project/'assets/vp3-player/audio.mjs'}
    files.update({'/assets/vp3m/'+f.name:f for f in (project/'assets/vp3m').glob('*.mjs')})
    unit=(folder/'unit').read_text().strip()
    assert re.fullmatch('[a-f0-9]{32}',unit)
    endpoint='/vp3-claim.php?unit='+unit+'&name=media.vp3'
    media=folder/'media.vp3'
    size=media.stat().st_size
    with media.open('rb') as f:
        etag='"'+hashlib.file_digest(f,'sha256').hexdigest()+'"'
    class Serve(BaseHTTPRequestHandler):
        protocol_version='HTTP/1.1'

        def log_message(self,*args):
            pass

        def do_GET(self):
            if self.path==endpoint:
                match=re.fullmatch(r'bytes=(\d+)-(\d+)',self.headers.get('Range',''))
                if not match:
                    self.send_error(416)
                    return
                start,end=map(int,match.groups())
                if start>end or end>=size or end-start>=524288 or (
                        start>0 and self.headers.get('If-Range')!=etag):
                    self.send_error(416)
                    return
                with media.open('rb') as f:
                    f.seek(start)
                    data=f.read(end-start+1)
                self.send_response(206)
                self.send_header('ETag',etag)
                self.send_header('Content-Range',f'bytes {start}-{end}/{size}')
                self.send_header('Content-Type','application/octet-stream')
            else:
                if self.path=='/':
                    data=b'<meta name="viewport" content="width=device-width"><input type=file multiple><button>Play</button>'
                    mime='text/html'
                elif self.path in files:
                    data=files[self.path].read_bytes()
                    mime='text/javascript'
                else:
                    self.send_error(404)
                    return
                self.send_response(200)
                self.send_header('Content-Type',mime)
            self.send_header('Cache-Control','no-store')
            self.send_header('Content-Length',str(len(data)))
            self.end_headers()
            try:
                self.wfile.write(data)
            except (BrokenPipeError,ConnectionResetError):
                pass  # Retiring a player can cancel a prefetch.

    httpd=ThreadingHTTPServer(('127.0.0.1',0),Serve)
    thread=Thread(target=httpd.serve_forever,daemon=True)
    thread.start()
    try:
        yield 'http://127.0.0.1:'+str(httpd.server_port),endpoint
    finally:
        httpd.shutdown()
        httpd.server_close()
        thread.join()


BOOT="""async ({endpoint,mode})=>{
    const [{PrivateAudio},{openAlbum},{rangeSource}]=await Promise.all([
        import('/assets/vp3-player/audio.mjs'),import('/assets/vp3m/reader.mjs'),
        import('/assets/vp3m/range-source.mjs')]);
    const [file,root,snapshot,backup,key]=document.querySelector('input').files;
    const bytes=async f=>new Uint8Array(await f.arrayBuffer());
    const gain=AudioContext.prototype.createGain,slice=file.slice.bind(file);
    let trace;
    Object.defineProperty(file,'slice',{value:(a,b)=>{trace.fileBytes+=b-a;return slice(a,b)}});
    AudioContext.prototype.createGain=function() {
        const current=trace;
        const out=gain.call(this),tap=this.createAnalyser(),mute=gain.call(this);
        tap.fftSize=1024;
        mute.gain.value=0;
        out.connect(tap);tap.connect(mute);mute.connect(this.destination);
        current.tap=tap;current.rate=this.sampleRate;
        // Count the PCM in simultaneously connected output source buffers.
        // Decoder scratch buffers and process-level memory are not observable.
        const make=this.createBufferSource.bind(this);
        this.createBufferSource=()=>{
            const source=make();
            const start=source.start.bind(source),disconnect=source.disconnect.bind(source);
            let held=0;
            source.start=(...args)=>{
                held=source.buffer.length*source.buffer.numberOfChannels*4;
                current.pcm+=held;
                current.peakPCM=Math.max(current.peakPCM,current.pcm);
                return start(...args);
            };
            source.disconnect=(...args)=>{
                current.pcm-=held;held=0;
                return disconnect(...args);
            };
            return source;
        };
        return out;
    };
    const wait=ms=>new Promise(resolve=>setTimeout(resolve,ms));
    async function signal(t,at,expected) {
        const data=new Float32Array(1024);
        let measured=0,energy=0;
        while(performance.now()-at<18000) {
            if(t.error) throw Error(t.error);
            if(t.tap) {
                t.tap.getFloatTimeDomainData(data);
                let n=0,first=-1,last=0;
                energy=0;
                for(let i=1;i<data.length;i++) {
                    energy+=data[i]*data[i];
                    if(data[i-1]<0 && data[i]>=0 && Math.abs(data[i]-data[i-1])>.004) {
                        if(first===-1) first=i;
                        last=i;n++;
                    }
                }
                if(n>=3 && energy/data.length>.002) {
                    measured=(n-1)*t.rate/(last-first);
                    if(Math.abs(measured-expected)<Math.max(28,expected*.04))
                        return {latency:performance.now()-at,hz:Math.round(measured)};
                }
            }
            await wait(4);
        }
        throw Error(JSON.stringify({expected,measured,energy,status:t.audio.status,time:t.audio.currentTime}));
    }
    window.prepare=async i=>{
        const t=trace={pcm:0,peakPCM:0,fileBytes:0,control:new AbortController()};
        const start=performance.now();
        const options={root:await bytes(root),snapshot:await bytes(snapshot),
            backup:await bytes(backup),secret:await key.text(),signal:t.control.signal};
        const src=mode==='http'?await rangeSource(endpoint,{signal:t.control.signal}):file;
        const album=await openAlbum(src,options);
        if(album.info.status!=='provisional') throw Error(album.info.status);
        t.read=()=>mode==='http'?src.bytesRead:t.fileBytes;
        t.prefix=t.read();
        t.audio=new PrivateAudio();
        t.audio.addEventListener('error',e=>{t.error=e.detail});
        t.audio.load(album,album.info.order[i%2?2:0]);
        t.open=performance.now()-start;
        t.target=[30,37,44,45,61,86,120,180,240,300][i%10];
        window.run=null;
        return t.open;
    };
    document.querySelector('button').onclick=()=>{
        const t=trace;
        window.run=(async()=>{
            try {
                const start=performance.now();
                const play=t.audio.play();
                const begin=await signal(t,start,500);
                await play;
                const before=t.read(),seeking=performance.now();
                const moving=t.audio.seek(t.target+.2);
                const seek=await signal(t,seeking,500+8*t.target);
                await moving;
                if(t.audio.status!=='playing') throw Error(t.audio.status);
                return {open:t.open,play:begin.latency,seek:seek.latency,
                    openBytes:t.prefix,playBytes:before-t.prefix,seekBytes:t.read()-before,
                    peakPCM:t.peakPCM,startedHz:begin.hz,target:t.target,seekHz:seek.hz};
            } finally {
                t.control.abort();
                await t.audio.close();
            }
        })();
    };
}"""


def summarize(rows):
    result={}
    for key in ['open','play','seek']:
        values=sorted(row[key] for row in rows)
        result[key+'Ms']={f'p{p}':round(values[math.ceil(len(values)*p/100)-1],1) for p in [50,95]}
    for key in ['openBytes','playBytes','seekBytes','peakPCM']:
        result[key+'Max']=max(row[key] for row in rows)
    return result


def exercise(browser,engine,profile,project,label):
    folder=(args.editions/label).resolve()
    with server(project,folder) as (origin,endpoint):
        for mode in [args.source] if args.source else ['file','http']:
            page=browser.new_page(**profile)
            errors=[]
            page.on('pageerror',lambda e:errors.append(str(e)))
            page.goto(origin)
            page.set_input_files('input',[folder/f for f in ('media.vp3','root','snapshot.vp3t','backup.vp3b','secret')])
            page.evaluate(BOOT,{'endpoint':endpoint,'mode':mode})
            rows=[]
            print('Starting',project.name,engine,label,mode,args.trials,flush=True)
            for i in range(args.trials):
                page.evaluate('i=>prepare(i)',i)
                page.click('button')
                row=page.evaluate('async()=>await window.run')
                assert row and not errors,(row,errors)
                assert 0<row['openBytes']<512*1024 and 0<row['peakPCM']<32*1048576,row
                assert 0<row['playBytes']<2*1048576 and 0<row['seekBytes']<2*1048576,row
                rows.append(row)
                if i==0 or (i+1)%10==0:
                    print('TRIAL',i+1,json.dumps(row),flush=True)
            page.close()
            print('PASS',project.name,engine,label,mode,len(rows),json.dumps(summarize(rows)),flush=True)


with sync_playwright() as p:
    for engine in [args.engine] if args.engine else ['chromium','webkit']:
        options={'executable_path':os.environ['CHROMIUM_EXECUTABLE']} if engine=='chromium' else {}
        browser=getattr(p,engine).launch(**options)
        try:
            project=ROOT if engine=='chromium' else args.peer.resolve()
            profile=p.devices['iPhone 11'] if engine=='webkit' else {}
            for label in [args.size] if args.size else ['118','255']:
                exercise(browser,engine,profile,project,label)
        finally:
            browser.close()
