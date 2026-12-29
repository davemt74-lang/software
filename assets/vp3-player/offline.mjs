// This module runs only in the independently launchable Music shortcut.
const html=document.documentElement
const status=document.getElementById('offline-status')
const worker=new URL('music-worker.php',location.href)
const scope=new URL('./',location.href)
const cached=html.dataset.cachedMusic==='true'
const offline=cached&&!navigator.onLine
html.dataset.offlineLaunch=String(offline)
html.dataset.offlineReady='false'

async function prepareMusic() {
    if(!isSecureContext || !navigator.serviceWorker) throw Error('Browser storage unavailable')
    const service=navigator.serviceWorker
    let registration=await service.getRegistration(location.href)
    if(registration?.scope!==scope.href || registration.active?.scriptURL!==worker.href) {
        registration=await service.register(worker,{scope:scope.href,updateViaCache:'none'})
        const pending=registration.installing||registration.waiting
        if(pending) await new Promise((resolve,reject)=>{
            const check=()=>{
                if(pending.state==='activated') resolve()
                if(pending.state==='redundant') reject(Error('Installation interrupted'))
            }
            pending.onstatechange=check
            check()
        })
    }
    const current=registration.active
    if(current?.scriptURL!==worker.href) throw Error('Music is not installed')
    const channel=new MessageChannel()
    try {
        const ready=new Promise(resolve=>{channel.port1.onmessage=event=>resolve(event.data?.ready===true)})
        current.postMessage('vp3-static-check',[channel.port2])
        if(!await ready) throw Error('Music files unavailable')
    } finally { channel.port1.close() }
}
const timeout=new Promise((_,reject)=>setTimeout(()=>reject(Error('Setup delayed')),30000))
Promise.race([prepareMusic(),timeout]).then(()=>{
    html.dataset.offlineReady='true'
    status.textContent=offline?'Music opened offline':'Music is saved · Add to Home Screen'
    if(!offline && window.matchMedia('(display-mode: standalone)').matches)
        status.textContent='Music is saved · Test offline'
    document.getElementById('offline-test').hidden=!cached||offline
    window.dispatchEvent(new Event('vp3-offline-ready'))
},()=>{
    status.textContent='Offline setup incomplete · Open this page online to retry'
    document.getElementById('offline-setup').open=true
})

// A device may still report a connection when both sites are unreachable.
// Offer an explicit reachability check only on a cache-backed launch.
// No online check is required to open local music.
const check=document.getElementById('offline-check')
check.onclick=async()=>{
    if(!cached||html.dataset.offlineReady!=='true'||check.disabled) return
    const result=document.getElementById('offline-result')
    check.disabled=true
    const controller=new AbortController()
    const timer=setTimeout(()=>controller.abort(),8000)
    try {
        await fetch(new URL('music.php',scope),{method:'HEAD',cache:'no-store',credentials:'omit',
            referrerPolicy:'no-referrer',redirect:'manual',signal:controller.signal})
        result.textContent='Site reachable. Close Music, disconnect and reopen the shortcut.'
    } catch {
        if(controller.signal.aborted) result.textContent='Check timed out. Try again while disconnected.'
        else {
            html.dataset.offlineLaunch='true'
            status.textContent='Music opened from local storage'
            result.textContent='Site unreachable. Open a saved album to test playback.'
            check.hidden=true
            window.dispatchEvent(new Event('vp3-offline-ready'))
        }
    } finally {
        clearTimeout(timer)
        check.disabled=false
    }
}
