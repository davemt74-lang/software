// Private development trial. Inputs are calibrated, short envelope summaries
// supplied by a consenting capture host. This module has no capture, network,
// storage or signing capability. Never place a trial result in listener data.
const withheld=()=>({status:'withheld',scope:null})
const token=n=>Array.from(crypto.getRandomValues(new Uint8Array(n)),x=>x.toString(16).padStart(2,'0')).join('')
const key=(s,n)=>typeof s==='string' && s.length===n && /^[a-f0-9]+$/.test(s) && !/^0+$/.test(s)
const finite=(n,a,b)=>Number.isFinite(n) && n>=a && n<=b
const mean=items=>items.reduce((a,b)=>a+b,0)/items.length

function signal(input,kind,cue) {
    if(input?.kind!==kind || !key(input.route,32) ||
        !finite(input.latencyMs,0,250) || !finite(input.uncertaintyMs,0,50) ||
        !finite(input.atMs,cue.atMs,cue.atMs+1200) || !Array.isArray(input.shape) ||
        input.shape.length!==8 || !Array.from(input.shape).every(n=>finite(n,0,1))) return null
    const t=input.atMs-input.latencyMs
    if(t-input.uncertaintyMs<cue.atMs+100 || t+input.uncertaintyMs>cue.atMs+900) return null
    const baseline=input.shape.slice(0,4)
    if(Math.max(...baseline)-Math.min(...baseline)>0.13) return null
    const change=mean(input.shape.slice(4,7))-mean(baseline)
    if((cue.gesture==='pause'?-change:change)<0.25) return null
    const center=mean(input.shape)
    const shape=input.shape.map(n=>n-center)
    const scale=Math.hypot(...shape)
    return {t,shape:shape.map(n=>n/scale)}
}
export function evaluate(cue,event) {
    // Positive permissions and negative confounders are both required.
    if(event?.id!==cue.id || event.revision!==cue.revision || event.digest!==cue.digest ||
        event.consent!==true || event.continuous!==true || event.verifiedPath!==true ||
        event.isolated!==true || event.leakage!==false || event.backing!==false ||
        event.variation!==false || event.replayed!==false) return withheld()
    const a=signal(event.first,'dry',cue),b=signal(event.second,'acoustic',cue)
    if(!a || !b || event.first.route!==cue.route || event.second.route===cue.route ||
        Math.abs(a.t-b.t)>80) return withheld()
    const correlation=a.shape.reduce((sum,x,i)=>sum+x*b.shape[i],0)
    // A duplicated route, including a level-only change, is not corroboration.
    if(correlation<0.9 || correlation>=0.99999) return withheld()
    const lo=Math.floor(Math.min(a.t-event.first.uncertaintyMs,b.t-event.second.uncertaintyMs))
    const hi=Math.ceil(Math.max(a.t+event.first.uncertaintyMs,b.t+event.second.uncertaintyMs))+1
    return {status:'matched',scope:[lo,hi]}
}

// A host may select an accessible response gesture and a flexible interval.
// The display instant is unpredictable until capture is underway. Times are
// milliseconds relative to the beginning of capture. Start a new challenge
// after an interruption or permission change.
export function beginCue({consent,recording,gesture,startMs,endMs,route,revision,digest}={}) {
    if(consent!==true || recording!==true || !['accent','pause'].includes(gesture) ||
        !key(route,32) || !key(revision,32) || !key(digest,64) ||
        !Number.isInteger(startMs) || !Number.isInteger(endMs) ||
        startMs<0 || endMs-startMs<1500 || endMs>28800000) throw Error('cue_unavailable')
    const start=performance.now()
    const position=crypto.getRandomValues(new Uint32Array(1))[0]/4294967296
    const atMs=startMs+100+Math.floor(position*(endMs-startMs-1100))
    const cue={id:token(16),route,revision,digest,gesture,atMs}
    let closed=false
    return Object.freeze({
        id:cue.id,gesture,atMs,
        cancel(){closed=true},
        finish(event) {
            if(closed) return withheld()
            closed=true
            const elapsed=performance.now()-start+startMs
            if(elapsed> endMs+10000 || elapsed<atMs+100) return withheld()
            const out=evaluate(cue,event)
            return out.scope && out.scope[1]>elapsed?withheld():out
        }
    })
}

// A rehearsal tests only the decision logic with generated measurements.
// It is never a recording, identity or performer certificate.
export function rehearseCue(scenario) {
    const cue={id:token(16),route:token(16),revision:token(16),digest:token(32),gesture:'pause',atMs:2500}
    const event={...cue,consent:true,continuous:true,verifiedPath:true,isolated:true,
        leakage:false,backing:false,variation:false,replayed:false,
        first:{kind:'dry',route:cue.route,atMs:2900,latencyMs:25,uncertaintyMs:12,
            shape:[0.62,0.60,0.61,0.59,0.08,0.06,0.08,0.07]},
        second:{kind:'acoustic',route:token(16),atMs:2924,latencyMs:45,uncertaintyMs:19,
            shape:[0.58,0.59,0.57,0.55,0.15,0.13,0.1,0.11]}}
    switch(scenario) {
        case 'clean': break
        case 'duplicate': event.second.shape=event.first.shape;break
        case 'removed': event.verifiedPath=false;break
        case 'leak': event.leakage=true;break
        case 'drift': event.second.atMs+=140;break
        case 'interruption': event.continuous=false;break
        case 'backing': event.backing=true;break
        case 'declined': event.consent=false;break
        case 'playback': event.replayed=true;break
        case 'route': event.second.route=cue.route;break
        default: return withheld()
    }
    return evaluate(cue,event)
}
