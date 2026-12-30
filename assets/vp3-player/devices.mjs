import {authorizePort} from './control.mjs'

// Only the owner page can attach a controller. A sandboxed client receives
// one port, no reference to the engine, its media or the owner database.
export function devicePanel({owner,play,advance,seek,select,canSelect}) {
    const $=id=>document.getElementById(id)
    const slot=$('control-client'),start=$('allow-control'),stop=$('end-control')
    const note=$('control-note'),warning=$('output-warning')
    let active,blocked=false
    function disconnect() {
        const old=active
        active=null
        old?.stop.abort()
        old?.connection?.disconnect()
        clearTimeout(old?.timer)
        slot.replaceChildren()
        start.hidden=false
        stop.hidden=true
        note.textContent=old?'Controls ended. Your album stays open.':'No controller connected.'
    }
    function interrupt() {
        const s=owner()
        if(!s?.engine) return
        blocked=true
        disconnect()
        s.engine.pause()
        s.film?.pause()
        warning.hidden=false
        start.disabled=true
    }
    function sessionReady(s) {
        return !blocked && !document.hidden && !document.body.classList.contains('masked') &&
            owner()===s && !!s.engine?.occurrence && !s.controller.signal.aborted
    }
    function open() {
        const s=owner()
        if(!s || !sessionReady(s) || active || !/^https?:$/.test(location.protocol)) return
        const frame=document.createElement('iframe')
        frame.title='Temporary controls'
        frame.setAttribute('sandbox','allow-scripts')
        frame.referrerPolicy='no-referrer'
        frame.src='/assets/vp3-player/controller.php'
        const a=active={stop:new AbortController()}
        start.hidden=true
        stop.hidden=false
        note.textContent='Starting local controls…'
        a.timer=setTimeout(()=>{if(active===a) disconnect()},8000)
        window.addEventListener('message',function ready(e) {
            if(e.source!==frame.contentWindow || active!==a || a.connection) return
            if(e.origin!=='null' || e.data!=='vp3-controller-ready-v1' || e.ports.length!==1 ||
                !sessionReady(s)) return disconnect()
            clearTimeout(a.timer)
            a.stop.abort()
            try {
                a.connection=authorizePort(e.ports[0],{v:1,format:s.album.info.profile.format,
                    requires:['occurrence','session-only','bounded-seek']},{
                    active:()=>active===a && frame.isConnected && sessionReady(s),
                    count:()=>s.tracks.length,
                    durationMs:()=>Math.floor(s.engine.duration*1000),
                    playing:()=>!s.engine.paused,
                    apply(action,value) {
                        switch(action) {
                            case 'play': play(s);break
                            case 'pause': s.engine.pause();break
                            case 'next': advance(s,1,false,!s.engine.paused);break
                            case 'previous': advance(s,-1,false,!s.engine.paused);break
                            case 'seek': seek(s,value/1000);break
                            case 'select':
                                if(!canSelect(s,value)) throw Error('unavailable')
                                select(s,value,!s.engine.paused);break
                        }
                    }
                },{onEnd(){if(active===a) disconnect()}})
                if(active===a) note.textContent='Controls active for this album · Up to 1 hour'
            } catch {disconnect()}
        },{signal:a.stop.signal})
        slot.replaceChildren(frame)
    }
    start.onclick=open
    stop.onclick=disconnect
    $('devices').ontoggle=()=>{if(!$('devices').open && active) disconnect()}
    document.addEventListener('visibilitychange',()=>{if(document.hidden && active) disconnect()})
    $('output-confirm').onclick=()=>{
        if(!document.hidden) {blocked=false;start.disabled=false;warning.hidden=true}
    }
    // Do not request microphone permission to enumerate devices. A browser may
    // withhold output IDs. In that case require confirmation on any route change.
    let outputs=null
    async function outputChange(initial=false){
        const media=navigator.mediaDevices
        let ids=[]
        try {
            const rows=await media.enumerateDevices()
            ids=rows.filter(d=>d.kind==='audiooutput'&&d.deviceId&&d.deviceId!=='default')
                .map(d=>d.deviceId).sort()
        } catch {}
        const signature=ids.length?JSON.stringify(ids):null
        if(!initial && (!signature || signature!==outputs)) interrupt()
        outputs=signature
    }
    if(navigator.mediaDevices?.addEventListener) {
        navigator.mediaDevices.addEventListener('devicechange',()=>outputChange())
        outputChange(true)
    }
    return {
        disconnect,interrupt,
        get blocked(){return blocked},
        reset(){
            disconnect()
            blocked=false
            warning.hidden=true
            start.disabled=false
            $('devices').open=false
            $('local-controls').hidden=!/^https?:$/.test(location.protocol)
            $('reader-capability').textContent=''
        }
    }
}
