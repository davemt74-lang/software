// A local, synthetic click track for testing browser output timing. This does
// not read the Music library or listen through a microphone.
function reference() {
    const rate=48000
    const wave=new ArrayBuffer(44+2*rate), view=new DataView(wave)
    const text=(at,value)=>[...value].forEach((s,i)=>view.setUint8(at+i,s.charCodeAt(0)))
    const word=(at,value)=>view.setUint16(at,value,true)
    const dword=(at,value)=>view.setUint32(at,value,true)
    text(0,'RIFF'); dword(4,wave.byteLength-8); text(8,'WAVEfmt ')
    dword(16,16); word(20,1); word(22,1); dword(24,rate); dword(28,rate*2)
    word(32,2); word(34,16); text(36,'data'); dword(40,wave.byteLength-44)
    let random=31
    for (let i=0;i<rate;i++) {
        const n=i%(rate/2)
        random=(1664525*random+1013904223)>>>0
        const pulse=n<2400 ? Math.sin(Math.PI*n/2400) : 0
        view.setInt16(44+2*i,Math.round(650*pulse*(random/2147483648-1)),true)
    }
    return wave
}

export function outputTrial(seconds, update, finish) {
    if (![6,900].includes(seconds)) throw Error('duration')
    const requested=performance.now()
    const context=new AudioContext()
    let source, timer, watchdog, running=false, ended=false
    let start=0, wall=0, first=null, previous=0, tick=0, stalls=0, drift=0, lastReport=-1
    const results=()=>({
        method:'synthetic-waveform', requestedSeconds:seconds, sampleRate:context.sampleRate,
        renderSeconds:Math.round(previous*1000)/1000, firstSignalMs:first,
        worstClockSkewMs:Math.round(drift), observedStalls:stalls, audibleOutputVerified:false
    })
    const stop=reason=>{
        if (ended) return
        ended=true
        clearInterval(timer)
        clearTimeout(watchdog)
        context.onstatechange=null
        context.removeEventListener('sinkchange',changed)
        navigator.mediaDevices?.removeEventListener('devicechange',changed)
        document.removeEventListener('visibilitychange',visibility)
        window.removeEventListener('pagehide',changed)
        if (source) {
            source.onended=null
            source.disconnect()
            try { source.stop() } catch {}
        }
        const result=results()
        if (reason==='ended' && (first===null || previous<seconds-0.05)) reason='incomplete'
        void context.close().catch(()=>{})
        finish({...result,reason})
    }
    const changed=()=>stop('interrupted')
    const visibility=()=>{ if (document.hidden) changed() }
    context.addEventListener('sinkchange',changed)
    navigator.mediaDevices?.addEventListener('devicechange',changed)
    document.addEventListener('visibilitychange',visibility)
    window.addEventListener('pagehide',changed)
    context.onstatechange=()=>{if (running && context.state!=='running') changed()}
    watchdog=setTimeout(changed,10000+seconds*1000)
    async function run() {
        await context.resume()
        const buffer=await context.decodeAudioData(reference())
        if (ended) return
        if (context.state!=='running' || document.hidden) return changed()
        const meter=context.createAnalyser()
        meter.fftSize=4096
        const block=new Float32Array(meter.fftSize)
        source=context.createBufferSource()
        source.buffer=buffer
        source.loop=true
        source.connect(meter)
        meter.connect(context.destination)
        start=context.currentTime
        wall=tick=performance.now()
        running=true
        function sample() {
            if (ended) return
            const now=performance.now(), elapsed=Math.min(context.currentTime-start,seconds)
            meter.getFloatTimeDomainData(block)
            if (first===null && block.some(v=>Math.abs(v)>0.001)) first=Math.round(now-requested)
            if (now-tick>250 || ((now-tick)>15 && elapsed<=previous && elapsed<seconds)) stalls++
            drift=Math.max(drift,Math.abs((now-wall)-elapsed*1000))
            previous=elapsed
            tick=now
            if (Math.floor(elapsed)!==lastReport) {
                lastReport=Math.floor(elapsed)
                update(results())
            }
        }
        source.onended=()=>{sample();stop('ended')}
        source.start(start)
        source.stop(start+seconds)
        timer=setInterval(sample,40)
    }
    void run().catch(()=>stop('unavailable'))
    return ()=>stop('stopped')
}
