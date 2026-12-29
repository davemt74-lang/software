import {evaluate,rehearseCue} from './cue-trial.mjs'

const hex=b=>Array.from(new Uint8Array(b),n=>n.toString(16).padStart(2,'0')).join('')
const random=()=>hex(crypto.getRandomValues(new Uint8Array(16)))
function wave(blocks,rate) {
    const size=blocks.reduce((n,b)=>n+2*b.length,0)
    const bytes=new Uint8Array(44+size),view=new DataView(bytes.buffer)
    bytes.set(new TextEncoder().encode('RIFF    WAVEfmt '))
    bytes.set(new TextEncoder().encode('data'),36)
    for(const [i,n] of [[4,size+36],[16,16],[24,rate],[28,rate*2],[40,size]]) view.setUint32(i,n,true)
    for(const [i,n] of [[20,1],[22,1],[32,2],[34,16]]) view.setUint16(i,n,true)
    let j=44
    for(const block of blocks) for(const sample of block) {
        view.setInt16(j,Math.round(sample*32767),true)
        j+=2
    }
    return bytes
}

// Only a single clear edge in a sustained passage can qualify.
function observe(series,kind,route,at,latency,uncertainty,gesture) {
    const peak=Math.max(...series)
    if(peak<.01) return null
    const levels=series.map(x=>x/peak)
    const edges=[]
    for(let i=4;i<levels.length-3;i++) {
        const d=levels[i]-levels[i-1]
        if((gesture==='pause'?-d:d)>=.25) edges.push(i)
    }
    if(edges.length!==1) return null
    const i=edges[0],time=i*40
    if(time<at || time>at+1200) return null
    return {kind,route,atMs:time,latencyMs:latency,uncertaintyMs:uncertainty+20,shape:levels.slice(i-4,i+4)}
}

export function mountCue(root,sources) {
    function add(parent,tag,label='') {
        const el=document.createElement(tag)
        el.textContent=label
        if(tag==='button') el.type='button'
        parent.append(el)
        return el
    }
    add(root,'p','Optional private experiment. No certification or public result. Closing this panel discards the trial. Skipping it has no effect on distribution.')
    const cases=add(add(root,'label','Simulated input'),'select')
    for(const option of ['clean','duplicate','removed','leak','drift','interruption','backing','declined','playback','route'])
        add(cases,'option',option)
    const test=add(root,'button','Run simulation')
    const simulated=add(root,'p')
    simulated.setAttribute('role','status')
    test.onclick=()=>{simulated.textContent='Simulation only · '+rehearseCue(cases.value).status}
    const settings=add(root,'fieldset')
    add(settings,'legend','Live two-input trial')
    add(settings,'p','Connect a direct pickup on input 1 and a separate room microphone on input 2. Play one steady sound. Respond once to the visual cue. Keep monitors muted. Only a deliberate save creates a local WAV of input 1. The room channel is measured and discarded.')
    const gesture=add(add(settings,'label','Gesture'),'select')
    for(const choice of ['pause','accent']) add(gesture,'option',choice)
    function field(name,min,max) {
        const el=add(add(settings,'label',name),'input')
        Object.assign(el,{type:'number',min,max,step:1})
        return el
    }
    const duration=field('Response window ends (4–12 seconds)',4,12)
    duration.value='7'
    const delay1=field('Direct latency (ms)',0,250)
    const delay2=field('Room latency (ms)',0,250)
    const error=field('Calibration uncertainty (0–30 ms, plus 20 ms sampling allowance)',0,30)
    const consent=add(add(settings,'label','I consent to local capture on calibrated independent inputs. No playback, speaker bleed, backing track or other source is present.'),'input')
    consent.type='checkbox'
    const start=add(settings,'button','Start private capture')
    const stop=add(root,'button','Discard trial')
    const note=add(root,'strong')
    note.setAttribute('role','status')
    const actions=add(root,'div')
    let active,download,check
    function end() {
        const run=active
        active=null
        if(!run) return
        clearTimeout(run.timer)
        run.node?.disconnect()
        if(run.node) run.node.port.onmessage=null
        run.stream?.getTracks().forEach(t=>t.stop())
        run.context?.close().catch(()=>{})
        settings.disabled=false
    }
    function discard(text='') {
        end()
        clearInterval(check)
        if(download) URL.revokeObjectURL(download)
        download=null
        actions.replaceChildren()
        note.textContent=text
        consent.checked=false
    }
    root.addEventListener('toggle',()=>{if(!root.open) discard()})
    document.addEventListener('visibilitychange',()=>{if(document.hidden && active) discard('Stopped · trial discarded')})
    window.addEventListener('pagehide',()=>discard())
    navigator.mediaDevices?.addEventListener?.('devicechange',()=>{if(active) discard('Inputs changed · trial discarded')})
    stop.onclick=()=>discard('Trial discarded')
    settings.oninput=()=>{if(download) discard('Settings changed · start another trial')}
    start.onclick=async()=>{
        const fields=[duration,delay1,delay2,error]
        if(active || !root.open) return
        if(!consent.checked || fields.some(el=>!el.value||!el.checkValidity())) {
            note.textContent='Enter measured latency, uncertainty and consent first.'
            return
        }
        const [seconds,left,right,uncertainty]=fields.map(el=>Number(el.value))
        const action=gesture.value
        discard()
        settings.disabled=true
        const run=active={}
        const interrupted=()=>{if(active===run) discard('Trial withheld · check permission, stereo inputs and uninterrupted capture.')}
        try {
            const ctx=run.context=new AudioContext()
            note.textContent='Waiting for two inputs…'
            await ctx.resume()
            if(run!==active) return
            await ctx.audioWorklet.addModule(new URL('./cue-worklet.mjs',import.meta.url))
            if(run!==active) return
            const stream=await navigator.mediaDevices.getUserMedia({audio:{channelCount:{exact:2},
                echoCancellation:false,autoGainControl:false,noiseSuppression:false}})
            if(run!==active) {stream.getTracks().forEach(t=>t.stop());return}
            run.stream=stream
            const [track]=stream.getAudioTracks()
            const info=track.getSettings()
            if(track.muted || info.channelCount!==2 || info.echoCancellation || info.noiseSuppression || info.autoGainControl ||
                ![44100,48000].includes(ctx.sampleRate)) return interrupted()
            track.onmute=track.onended=interrupted
            ctx.onstatechange=()=>{if(ctx.state!=='running') interrupted()}
            const node=run.node=new AudioWorkletNode(ctx,'vp3-trial')
            const blocks=[],a=[],b=[]
            const target=1500+parseInt(random().slice(0,8),16)/2**32*(seconds*1000-3000)
            let zero,displayed
            note.textContent='Sustain a steady sound…'
            run.timer=setTimeout(interrupted,seconds*1000+3000)
            node.port.onmessage=async({data})=>{
                if(active!==run) return
                if(data.invalid || data.peak>=.999 || !Number.isFinite(data.peak)) return interrupted()
                zero??=data.end-40
                const elapsed=data.end-zero
                if(Math.abs(elapsed-40*(blocks.length+1))>1 || ctx.currentTime*1000-data.end>100) return interrupted()
                blocks.push(data.dry)
                a.push(Math.sqrt(data.dry.reduce((s,x)=>s+x*x,0)/data.dry.length))
                b.push(data.room)
                if(!displayed && elapsed>=target) {
                    displayed=ctx.currentTime*1000-zero
                    note.textContent=action.toUpperCase()+' NOW'
                }
                if(elapsed<seconds*1000-1) return
                try {
                    const bytes=wave(blocks,ctx.sampleRate)
                    const digest=hex(await crypto.subtle.digest('SHA-256',bytes))
                    if(active!==run) return
                    end()
                    const route=random()
                    const first=observe(a,'dry',route,displayed,left,uncertainty,action)
                    const second=observe(b,'acoustic',random(),displayed,right,uncertainty,action)
                    const cue={id:random(),revision:random(),route,digest,gesture:action,atMs:displayed}
                    note.textContent='Recording stopped. No public claim.'
                    const save=add(actions,'a','Save private direct WAV')
                    save.download='Private-direct.wav'
                    save.href=download=URL.createObjectURL(new Blob([bytes],{type:'audio/wav'}))
                    add(actions,'p','To test the draft connection, add this exact file to one track and prepare it. That separate upload sends only your selected WAV to the builder. Keep this panel open.')
                    const result=add(actions,'p')
                    let pinned
                    const update=()=>{
                        const list=(sources()||[]).filter(x=>x.digest===digest)
                        const item=list.length===1?list[0]:null
                        if(!pinned && typeof item?.id==='string' && item.id && /^[0-9a-f]{64}$/.test(item.prepared))
                            pinned={id:item.id,prepared:item.prepared}
                        const verifiedPath=!!pinned && !!item && item.id===pinned.id && item.prepared===pinned.prepared
                        const outcome=evaluate(cue,{...cue,first,second,consent:true,continuous:true,
                            verifiedPath,isolated:true,leakage:false,backing:false,variation:false,replayed:false})
                        result.textContent=outcome.scope?'Private draft match · '+outcome.scope.join('–')+
                            ' ms · Self-reported setup. No identity or published release claim.':'Withheld · No clear response linked to a prepared source.'
                    }
                    update()
                    check=setInterval(update,1000)
                } catch {discard('Trial unavailable')}
            }
            ctx.createMediaStreamSource(stream).connect(node).connect(ctx.destination)
        } catch {interrupted()}
    }
}
