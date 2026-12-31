import {authorizePort} from './control.mjs'

// Only the owner page can attach a controller. A sandboxed client receives
// one port, no reference to the engine, its media or the owner database.
export function devicePanel({owner,play,advance,seek,select,canSelect,onConfirm}) {
    const $=id=>document.getElementById(id)
    const slot=$('control-client'),start=$('allow-control'),stop=$('end-control')
    const note=$('control-note'),warning=$('output-warning')
    let active,blocked=false,revision=0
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
        ++revision
        // Silence both paths before doing any asynchronous work. Pausing the
        // engine also invalidates any pending decode and buffered audio.
        s.setFilmBlocked?.(true)
        s.engine.pause()
        disconnect()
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
    $('output-confirm').onclick=e=>{
        const s=owner()
        if(!e.isTrusted || !blocked || !s?.engine || s.controller.signal.aborted ||
            warning.hidden || document.hidden || document.body.classList.contains('masked')) return
        blocked=false
        ++revision
        start.disabled=false
        warning.hidden=true
        s.setFilmBlocked?.(false)
        onConfirm(s)
    }
    // The default can change while every endpoint stays listed. Some browsers
    // also hide groups or IDs. Treat every notification as ambiguous without
    // enumerating hardware or waiting for a potentially stale device list.
    navigator.mediaDevices?.addEventListener?.('devicechange',interrupt)
    return {
        disconnect,interrupt,
        get revision(){return revision},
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
