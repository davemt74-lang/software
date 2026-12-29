// Produce a self-contained test page. Always generate fresh, disposable
// QA credentials locally. Never pass a listener's files to this generator.
import {mkdtemp,readFile,writeFile,rm} from 'node:fs/promises'
import {tmpdir} from 'node:os'
import {join,resolve} from 'node:path'
import {fileURLToPath} from 'node:url'
import {execFileSync} from 'node:child_process'
import {createHash} from 'node:crypto'

const root=fileURLToPath(new URL('..',import.meta.url))
const tmp=await mkdtemp(join(tmpdir(),'vp3-signal-'))
try {
    const mp3=join(tmp,'marker.mp3')
    execFileSync('ffmpeg',['-v','error','-f','lavfi','-i',
        'aevalsrc=0.3*sin(2*PI*(500+8*floor(t))*t):s=48000:d=312',
        '-ac','2','-c:a','libmp3lame','-b:a','256k','-reservoir','0',
        '-write_xing','0','-id3v2_version','0','-f','mp3',mp3])
    execFileSync(process.execPath,[join(root,'tests/vp3-player-fixture.mjs'),tmp,mp3])
    const assets={}
    for(const name of ['wire','noble-edwards','trust','owner','media','schema','stream-hash','reader','audio']) {
        assets[name]=await readFile(join(root,'assets',name==='audio'?'vp3-player':'vp3m',name+'.mjs'),'base64')
    }
    const files={}
    for(const file of ['media.vp3','root','snapshot.vp3t','backup.vp3b','secret']) {
        files[file]=await readFile(join(tmp,'0',file),'base64')
    }
    const css=await readFile(join(root,'assets/vp3-player/player.css'),'utf8')+
        'main{max-width:700px;padding-top:26px}.main,.outline{margin:9px 8px 6px 0}summary{cursor:pointer}'+
        'h2{margin:24px 0 8px;font-size:20px}h1{font-size:36px}output{display:block;font-size:44px;color:var(--green);font-variant-numeric:tabular-nums;margin:18px 0 0}'+
        'progress{width:100%;accent-color:var(--green)}li{line-height:1.6;color:var(--dim)}textarea{width:100%;background:var(--panel);color:var(--fg);border:0;padding:12px;font:13px monospace}'
    const hash=s=>"'sha256-"+createHash('sha256').update(s).digest('base64')+"'"
    const js='('+boot.toString()+')('+JSON.stringify(assets)+')'
    const out=`<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<meta http-equiv="Content-Security-Policy" content="default-src 'none'; connect-src 'none'; base-uri 'none'; style-src ${hash(css)}; script-src blob: ${hash(js)}">
<title>.vp3 · Device check</title><style>${css}</style></head>
<body><main><div class="eyebrow">.vp3 · Device playback check</div>
<h1>Listen for a steady climb</h1>
<p>Use low volume. The test tone rises each second for 5 minutes and 12 seconds. It should never jump back. This checks the encrypted player signal without using a microphone.</p>
<output id="clock">0:00</output>
<progress id="meter" max="312" value="0"></progress>
<p id="message" role="status">Preparing the test copy…</p>
<button class="main" id="start" disabled>Play check</button>
<button class="outline" id="seek" disabled>Go to 1:20</button>
<button class="outline" id="reset" disabled>Restart</button>
<h2>Measured signal</h2><p id="score">Waiting for playback</p>
<ul id="results"></ul>
<details><summary>Physical iPhone checks</summary>
<p>First play through once with the screen on and no seeking. Then run a second pass with the device checks. A missing marker during background use is inconclusive. The browser may suspend measurements.</p>
<ol><li>Lock and unlock during playback. Check private lock-screen controls and listen for restarts.</li>
<li>Take a call, end it and resume. Confirm that the same position continues.</li>
<li>Switch between Bluetooth and the speaker. Check for gaps or duplicate sound.</li></ol>
<p>Record only what you heard during this pass.</p>
<div id="physical"></div></details>
<h2>Local test report</h2>
<p>No recording, login or upload. The report contains timings, marker results, and your device observations.</p>
<button id="copy" class="outline">Copy report</button>
<textarea aria-label="Playback report" rows="9" id="report" readonly></textarea>
<p id="status"></p></main>
<script type="application/json" id="fixture">${JSON.stringify(files)}</script>
<script type="module">${js}</script></body></html>`
    const destination=resolve(process.argv[2])
    await writeFile(destination,out,{flag:'wx',mode:0o600})
    console.log('Created local device check',destination)
} finally { await rm(tmp,{recursive:true,force:true}) }

async function boot(modules) {
    const $=id=>document.getElementById(id)
    const bytes=str=>Uint8Array.from(atob(str),c=>c.charCodeAt(0))
    const urls={}
    const clock=t=>Math.floor(t/60)+':'+String(Math.floor(t%60)).padStart(2,'0')
    try {
        for(const [key,value] of Object.entries(modules)) {
            const code=new TextDecoder().decode(bytes(value)).replace(/from '\.\/([a-z-]+)\.mjs'/g,(_,mod)=>"from '"+urls[mod]+"'")
            urls[key]=URL.createObjectURL(new Blob([code],{type:'text/javascript'}))
        }
        const {PrivateAudio}=await import(urls.audio)
        const {openAlbum}=await import(urls.reader)
        const data=JSON.parse($('fixture').textContent)
        $('fixture').remove()
        const album=await openAlbum(new Blob([bytes(data['media.vp3'])]),{
            root:bytes(data.root),snapshot:bytes(data['snapshot.vp3t']),backup:bytes(data['backup.vp3b']),
            secret:new TextDecoder().decode(bytes(data.secret))})
        if(album.info.status!=='provisional') throw Error('open')
        const audio=new PrivateAudio()
        let analyser,started=0,seeked=false,first=null
        const marks=[30,37,44,45,61,86,120,180,240,300,311]
        const log=[],observations={},points=new Map()
        const original=AudioContext.prototype.createGain
        AudioContext.prototype.createGain=function() {
            const gain=original.call(this)
            analyser=this.createAnalyser()
            analyser.fftSize=8192
            analyser.smoothingTimeConstant=0
            gain.connect(analyser)
            AudioContext.prototype.createGain=original
            return gain
        }
        const stamp=()=>Math.round(audio.currentTime*10)/10
        function record(name) {
            if(log.length<100) log.push(stamp()+'s  '+name)
        }
        function report() {
            const lines=[],summary=[]
            let passed=0,failed=0
            for(const [t,values] of points) {
                if(!values.length) continue
                const hz=values.slice().sort((a,b)=>a-b)[Math.floor(values.length/2)]
                const valid=Math.abs(500+8*t-hz)<=12
                if(valid) passed++
                else failed++
                const line=clock(t)+' · '+Math.round(hz)+' Hz · '+(valid?'Match':'Check audio')
                lines.push(line)
                const item=document.createElement('li')
                item.textContent=line
                summary.push(item)
            }
            $('results').replaceChildren(...summary)
            $('score').textContent=passed+' of '+marks.length+' checkpoints matched'+(failed?' · '+failed+' unexpected':'')
            $('report').value=['VP3M 1.0 · Device check',audio.status+' at '+stamp()+'s',
                'First sampled signal in ms '+(first??'pending'),'Seek used '+(seeked?'yes':'no'),
                $('score').textContent,...lines,...log,...Object.entries(observations).map(e=>e.join(' '))].join('\n')
        }
        for(const test of ['Screen lock','Call and resume','Bluetooth']) {
            const row=document.createElement('p')
            const label=document.createElement('label')
            const select=document.createElement('select')
            for(const choice of ['Untested','Passed','Restart','Gap','No audio']) select.add(new Option(choice,choice))
            select.onchange=()=>{observations[test]=select.value;report()}
            label.append(test+' ',select)
            row.append(label)
            $('physical').append(row)
        }
        function reset() {
            audio.load(album,album.info.order[0])
            points.clear()
            started=0
            seeked=false
            first=null
            log.length=0
            for(const item of $('physical').querySelectorAll('select')) item.selectedIndex=0
            for(const key of Object.keys(observations)) delete observations[key]
            $('message').textContent='Ready · Turn the volume down before you start.'
            $('start').textContent='Play check'
            $('clock').textContent='0:00'
            $('meter').value=0
            report()
        }
        $('start').onclick=()=>{
            if(!audio.paused) return audio.pause()
            if(audio.status==='ended') reset()
            if(!started) started=performance.now()
            try { if(navigator.audioSession) navigator.audioSession.type='playback' } catch {}
            audio.play()
        }
        $('seek').onclick=()=>{seeked=true;record('seek to 80s');audio.seek(80);report()}
        $('reset').onclick=reset
        audio.addEventListener('statechange',()=>{
            record(audio.status)
            $('start').textContent=audio.paused?'Play check':'Pause'
            $('message').textContent=({interrupted:'Interrupted · Tap play to resume',playing:'Playing the test signal',ended:'Track finished · Review the report',error:'Playback failed'})[audio.status]||audio.status
            report()
        })
        document.addEventListener('visibilitychange',()=>{record(document.visibilityState);report()})
        addEventListener('pagehide',()=>audio.close())
        const samples=new Float32Array(8192)
        setInterval(()=>{
            const t=audio.currentTime
            $('clock').textContent=clock(t)
            $('meter').value=t
            if(!analyser||audio.paused) return
            const second=Math.floor(t)
            if(first!==null && (!marks.includes(second)||t-second<.35||t-second>.96)) return
            analyser.getFloatTimeDomainData(samples)
            let crossings=0,energy=0
            for(let i=1;i<samples.length;i++) {
                if(samples[i-1]<0&&samples[i]>=0) crossings++
                energy+=samples[i]*samples[i]
            }
            if(energy<1) return
            if(first===null) {first=Math.round(performance.now()-started);report();return}
            if(!points.has(second)) points.set(second,[])
            points.get(second).push(crossings*analyser.context.sampleRate/samples.length)
            report()
        },80)
        $('copy').onclick=async()=>{
            try {
                await navigator.clipboard.writeText($('report').value)
                $('status').textContent='Report copied.'
            } catch { $('report').select();$('status').textContent='Copy the selected report.' }
        }
        reset()
        for(const id of ['start','seek','reset']) $(id).disabled=false
    } catch {
        $('message').textContent='Open this test in a browser with secure local file support or on an HTTPS test site.'
    } finally {
        Object.values(urls).forEach(url=>URL.revokeObjectURL(url))
    }
}
