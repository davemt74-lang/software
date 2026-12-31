// A separate, disposable lab store. It never opens an owner's library. A
// reboot between request and verification must not create a fresh owner.
const name='vp3-hardware-rehearsal-v1'
const phases=['empty','owned','requested','cleared','verified','second']
const keys=['profile','library','wallet','art','history','queue']
const token=()=>Array.from(crypto.getRandomValues(new Uint8Array(16)),x=>x.toString(16).padStart(2,'0')).join('')
const valid=s=>typeof s==='string' && /^[0-9a-f]{32}$/.test(s)
const check=ok=>{ if (!ok) throw Error('Quarantine') }

function connect() {
    return new Promise((resolve,reject)=>{
        const request=indexedDB.open(name,1)
        request.onerror=()=>reject(Error('Unavailable'))
        request.onupgradeneeded=()=>{
            const db=request.result
            const control=db.createObjectStore('control')
            db.createObjectStore('samples')
            control.add({phase:'empty',revision:token()},'lab')
        }
        request.onsuccess=()=>{
            const db=request.result
            db.onversionchange=()=>db.close()
            resolve(db)
        }
    })
}

// All actions compare the previous state under a write lock. Reading and
// checking a cleared store must occur in a new transaction after the erase.
export async function step(action='inspect', expected) {
    const db=await connect()
    try {
        check(db.objectStoreNames.length===2)
        return await new Promise((resolve,reject)=>{
            const tx=db.transaction(['control','samples'],action==='inspect'?'readonly':'readwrite',{durability:'strict'})
            const control=tx.objectStore('control'), samples=tx.objectStore('samples')
            const state=control.get('lab'), count=control.count(), ids=samples.getAllKeys(undefined,7), values=samples.getAll(undefined,7)
            let result
            tx.oncomplete=()=>resolve(result)
            tx.onabort=()=>reject(Error('Quarantine'))
            values.onsuccess=()=>{
                try {
                    const {phase,revision}=state.result
                    check(count.result===1 && valid(revision) && phases.includes(phase))
                    const held=['owned','requested','second'].includes(phase)
                    if (held) {
                        check(ids.result.length===keys.length && keys.every(k=>ids.result.includes(k)))
                        check(values.result.every(valid))
                    } else check(ids.result.length===0)
                    let next=phase
                    if (action!=='inspect') {
                        check(expected===revision)
                        if (action==='seed' && phase==='empty' || action==='replace' && phase==='verified') {
                            for (const key of keys) samples.add(token(),key)
                            next=phase==='empty'?'owned':'second'
                        } else if (action==='request' && ['owned','second'].includes(phase)) {
                            next='requested'
                        } else if (action==='erase' && phase==='requested') {
                            for (const key of keys) samples.delete(key)
                            next='cleared'
                        } else if (action==='verify' && phase==='cleared') {
                            next='verified'
                        } else throw Error('Sequence')
                    }
                    const marker={phase:next,revision:phase===next?revision:token()}
                    if (phase!==next) control.put(marker,'lab')
                    result={...marker,quarantine:['requested','cleared'].includes(next)}
                } catch { tx.abort() }
            }
        })
    } finally { db.close() }
}
