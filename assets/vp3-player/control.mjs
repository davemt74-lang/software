// The caller authenticates the peer and obtains local consent before attaching
// a private MessagePort. This is a transport capability, never an album grant.
export const CONTROL_LIMIT=16*1024
export const SESSION_LIMIT=3600000
const commandNames=Object.freeze(['status','play','pause','next','previous','seek','select'])
const formats=Object.freeze(['VP3M 1.0','VP3M 1.1'])
const required=Object.freeze(['occurrence','bounded-seek','session-only'])
const fail=()=>{throw Error('unsupported_control')}
export const capabilities=Object.freeze({
    v:1,reader:10,contract:'vp3.music.control.v1',formats,actions:commandNames,features:required,
    codec:'MPEG-1 Layer III',maxControlBytes:CONTROL_LIMIT,maxMediaBytes:268435456,
    output:'local',storage:'owner-only',remoteKeyAccess:false,managedEnrollment:false,
    offline:'local-reader',updates:'owner-reviewed'
})
export function negotiate(peer) {
    // Additional descriptive fields are optional. Dependencies are explicit.
    if(!peer || peer.v!==1 || !formats.includes(peer.format) ||
        !Array.isArray(peer.requires) || peer.requires.length>required.length ||
        !peer.requires.every(k=>required.includes(k))) fail()
    return capabilities
}
export function authorizePort(port,request,host,{now=()=>performance.now(),ttl=SESSION_LIMIT,onEnd=()=>{}}={}) {
    negotiate(request)
    if(!Number.isSafeInteger(ttl)||ttl<1||ttl>SESSION_LIMIT||!host.active()) fail()
    const session=Array.from(crypto.getRandomValues(new Uint8Array(16)),v=>v.toString(16).padStart(2,'0')).join('')
    let last=0,ended=false,start=now(),previous=start,timer
    if(!Number.isFinite(start)) fail()
    function end(){
        if(ended) return
        ended=true
        clearTimeout(timer)
        port.onmessage=port.onmessageerror=null
        try {port.postMessage({v:1,end:true})} catch {}
        port.close()
        onEnd()
    }
    function receive({data}) {
        try {
            const at=now()
            if(ended||!Number.isFinite(at)||at<previous||at-start>=ttl||!host.active()) return end()
            previous=at
            if(typeof data!=='string'||data.length>CONTROL_LIMIT||
               new TextEncoder().encode(data).length>CONTROL_LIMIT) return end()
            const body=JSON.parse(data)
            if(!body || typeof body!=='object'||Array.isArray(body)||body.v!==1||
               body.session!==session||!Number.isSafeInteger(body.seq)||body.seq!==last+1||
               !commandNames.includes(body.action)) return end()
            const {seq,action}=body
            const field=action==='seek'?'ms':action==='select'?'index':null
            // Flat schema. No permitted key or string contains a colon. Reject
            // duplicate JSON names, even if the last value passes validation.
            if(Object.keys(body).length!==(field?5:4)||data.split(':').length!==(field?6:5)) return end()
            const value=field?body[field]:undefined
            if(field && (!Number.isSafeInteger(value)||value<0 ||
                (field==='index'?value>=host.count():value>=host.durationMs()))) return end()
            last=seq
            if(action!=='status') host.apply(action,value)
            if(ended||!host.active()) return end()
            // Never forward arbitrary host responses, errors or browser objects.
            port.postMessage({v:1,seq,playing:host.playing()===true})
        } catch { end() }
    }
    port.onmessage=receive
    port.onmessageerror=end
    port.addEventListener?.('close',end,{once:true})
    timer=setTimeout(end,ttl)
    try {port.postMessage({v:1,session,actions:commandNames})} catch {end()}
    return Object.freeze({disconnect:end})
}
