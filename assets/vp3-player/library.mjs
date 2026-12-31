// Personal Music has no pairing or site-account dependency. Album bytes stay
// in VP3M form. A separate local passphrase protects the device grant, display
// metadata, publisher pins and bookmarks even if a phone changes hands.
import {ascii,encode,decode,equal,hex,MAX} from '../vp3m/wire.mjs'
import {forget,clearedAccess} from './private-state.mjs'
import {digest} from '../vp3m/trust.mjs'
import {headerOf} from '../vp3m/reader.mjs'

const MiB=1048576
const random=n=>crypto.getRandomValues(new Uint8Array(n))
const token=()=>hex(random(16))
const fail=reason=>{throw Error(reason)}
const assert=(ok,reason='storage')=>{if(!ok) fail(reason)}
let opening
function database() {
    if(opening) return opening
    return opening=new Promise((resolve,reject)=>{
        const req=indexedDB.open('vp3-personal-music-v1',1)
        req.onupgradeneeded=()=>{
            for(const name of ['state','albums','staging','pieces']) req.result.createObjectStore(name)
        }
        req.onerror=req.onblocked=()=>{opening=null;reject(Error('storage'))}
        req.onsuccess=()=>{
            const db=req.result
            db.onversionchange=()=>{db.close();opening=null}
            resolve(db)
        }
    })
}
// Any condition checked before promotion or deletion is read inside the same
// transaction as the write. This also works without navigator.locks.
async function tx(names,mode,run) {
    const db=await database()
    return new Promise((resolve,reject)=>{
        const t=db.transaction(names,mode)
        let value,error
        const stop=reason=>{error=reason;t.abort()}
        t.onabort=()=>reject(Error(error||(t.error?.name==='QuotaExceededError'?'space':'storage')))
        t.oncomplete=()=>resolve(value)
        try {run(n=>t.objectStore(n),v=>{value=v},stop)}
        catch {stop('storage')}
    })
}
const get=(name,key)=>tx([name],'readonly',(store,done)=>{
    const r=store(name).get(key)
    r.onsuccess=()=>done(r.result)
})
const all=scope=>tx(['albums'],'readonly',(store,done)=>{
    const r=store('albums').getAll(IDBKeyRange.bound(scope+':',scope+':~'))
    r.onsuccess=()=>done(r.result)
})
const range=id=>IDBKeyRange.bound([id,-1],[id,256])
function drop(store,id) {
    store('pieces').delete(range(id))
    store('staging').delete(id)
}
function bootstrap() {
    return tx(['state','staging','pieces'],'readwrite',(store,done,stop)=>{
        const state=store('state'),fence=state.get('erase'),r=state.get('install')
        r.onsuccess=()=>{
            if(fence.result && fence.result.phase!=='cleared') return stop('reset_interrupted')
            if(fence.result) state.delete('erase')
            if(r.result) done(r.result)
            else {
                const first={salt:random(24),epoch:token()}
                state.put(first,'install')
                done(first)
            }
        }
        // Interrupted tabs never create playable rows. Reclaim only abandoned
        // staging, never a retained purchase. Age is not used for ownership.
        const list=store('staging').openCursor()
        list.onsuccess=()=>{
            const c=list.result
            if(!c) return
            if(c.value.started<Date.now()-86400000) drop(store,c.key)
            c.continue()
        }
    })
}
export async function enter(phrase) {
    assert(typeof phrase==='string' && phrase.trim().length>=12 && phrase.length<=256,'phrase')
    const {salt,epoch}=await bootstrap()
    const source=ascii(phrase.normalize('NFC'))
    const base=await crypto.subtle.importKey('raw',source,'PBKDF2',false,['deriveBits'])
    source.fill(0)
    const derived=new Uint8Array(await crypto.subtle.deriveBits(
        {name:'PBKDF2',salt,iterations:600000,hash:'SHA-256'},base,256))
    const key=await crypto.subtle.importKey('raw',derived,'AES-GCM',false,['encrypt','decrypt'])
    derived.fill(0)
    // A fixed per-install lookup token is derived with a separate operation,
    // never by storing encryption key bytes.
    const index=await crypto.subtle.deriveBits({name:'PBKDF2',salt:encode(['lookup',salt]),
        iterations:600000,hash:'SHA-256'},base,256)
    return {key,scope:hex(new Uint8Array(index)),epoch}
}
async function seal(vault,tag,fields,limit) {
    const iv=random(12),data=encode(fields,limit)
    try {
        return [iv,await crypto.subtle.encrypt({name:'AES-GCM',iv,additionalData:ascii(tag)},vault.key,data)]
    } finally {data.fill(0)}
}
async function open(vault,tag,[iv,box],limit) {
    const bytes=new Uint8Array(await crypto.subtle.decrypt({name:'AES-GCM',iv,additionalData:ascii(tag)},vault.key,box))
    try {return decode(bytes,limit)} finally {bytes.fill(0)}
}
export async function listCopies(vault) {
    const rows=await all(vault.scope)
    const copies=[]
    for(const row of rows) {
        try {
            const [title,artist,unit,size,player,listener,version,grant,root,snapshot,checks,revision]=
                await open(vault,row.id,row.sealed)
            let position=[0,0]
            // A damaged bookmark cannot strand a working album or its export.
            if(row.mark) try {position=await open(vault,row.id+'/position',row.mark)} catch {}
            const device=unit?{key:row.key,player,listener,version,grant}:null
            const copy={id:row.id,label:row.label,title,artist,unit,size,device,root,snapshot,checks,
                position:[position[0],position[1]/1000],backed:false,revision:row.revision||null}
            // A legacy boolean verifies no particular trust history. An unreadable
            // optional archive must not destroy access through the device grant.
            if(device && row.archive) try {
                const archive=await open(vault,row.id+'/archive',row.archive)
                const [current,incident,proof]=archive
                copy.archive={current,incident,proof}
                if(row.verification && !row.checking && (revision||null)===copy.revision) {
                    const stamp=await open(vault,row.id+'/verification',row.verification)
                    copy.backed=equal(stamp,await coverage(copy,archive))
                }
            } catch {copy.backed=false}
            copies.push(copy)
        } catch {copies.push({id:row.id,label:row.label,unreadable:true})}
    }
    return copies
}
export async function preflight(size) {
    assert(Number.isSafeInteger(size)&&size>=48&&size<=MAX,'capacity')
    let usage
    try {usage=await navigator.storage?.estimate?.()} catch {}
    // Promotion only changes an index entry. It never doubles the media.
    if(usage && Number.isFinite(usage.quota) && Number.isFinite(usage.usage))
        assert(usage.quota-usage.usage>=size+Math.ceil(size*.05)+2*MiB,'space')
}
export async function discard(id) {
    return tx(['staging','pieces'],'readwrite',store=>{
        const r=store('staging').get(id)
        r.onsuccess=()=>{if(r.result) drop(store,id)}
    })
}
export async function clearStaging() {
    return tx(['staging','pieces'],'readwrite',store=>{
        const list=store('staging').openKeyCursor()
        list.onsuccess=()=>{
            const c=list.result
            if(c) {drop(store,c.key); c.continue()}
        }
    })
}
const current=signal=>assert(!signal?.aborted,'cancelled')
async function piece(copy,i) {
    const bytes=await get('pieces',[copy.id,i])
    assert(bytes?.byteLength===Math.min(MiB,copy.size-i*MiB) &&
        equal(await digest(bytes),copy.checks[i]),'incomplete')
    return new Uint8Array(bytes)
}
// Buffer only the chunks intersecting the requested range. Reads of an
// already-retained album never consult the physical drive or an HTTP URL.
export function source(copy,signal) {
    let cached=-1,buffer
    return Object.freeze({kind:'vp3m-immutable-ranges',size:copy.size,unit:copy.unit,
        slice(start,end) {
            assert(Number.isSafeInteger(start)&&Number.isSafeInteger(end)&&start>=0&&
                end>start&&end<=copy.size&&end-start<=4*MiB+128,'capacity')
            return {async arrayBuffer(){
                current(signal)
                const out=new Uint8Array(end-start)
                for(let n=Math.floor(start/MiB);n*MiB<end;n++) {
                    const bytes=cached===n?buffer:await piece(copy,n)
                    current(signal)
                    cached=n
                    buffer=bytes
                    const a=Math.max(start,n*MiB)
                    out.set(bytes.subarray(a-n*MiB,Math.min(MiB,end-n*MiB)),a-start)
                }
                return out.buffer
            }}
        }})
}
export async function stage(file,vault,unit,signal,progress) {
    const {personal}=await headerOf(file)
    assert(personal===!!unit,'invalid')
    await preflight(file.size)
    current(signal)
    const id=token(),copy={id,size:file.size,unit,checks:[]}
    await tx(['state','staging'],'readwrite',(store,done,stop)=>{
        const r=store('state').get('install')
        r.onsuccess=()=>{
            if(r.result?.epoch!==vault.epoch) return stop('cancelled')
            store('staging').add({started:Date.now()},id)
        }
    })
    try {
        for(let offset=0;offset<file.size;offset+=MiB) {
            current(signal)
            const end=Math.min(file.size,offset+MiB)
            const bytes=await file.slice(offset,end).arrayBuffer()
            assert(bytes.byteLength===end-offset,'incomplete')
            const i=copy.checks.push(await digest(bytes))-1
            await tx(['staging','pieces'],'readwrite',(store,done,stop)=>{
                const r=store('staging').get(id)
                r.onsuccess=()=>{
                    if(!r.result || signal.aborted) return stop('cancelled')
                    store('pieces').add(bytes,[id,i])
                }
            })
            progress(Math.floor(100*end/file.size))
        }
        current(signal)
        return copy
    } catch(err) {
        await discard(id).catch(()=>{})
        throw err
    }
}
// The caller must verify the staged source with the reader before promotion.
// The signed unit identifies a purchase. A different purchase of the same
// release remains distinct. A duplicate never overwrites the working copy.
export async function promote(vault,copy,proof,signal) {
    const {device,root,snapshot,title,artist,result}=proof
    const factory=!copy.unit
    assert(factory ? !device && !result :
        result?.info?.status==='usable' && result.info.unit===copy.unit &&
        result.local?.grant && device,'invalid')
    const listener=result?.local?.listener
    const row={id:copy.id,key:device?.key||null}
    // Retain earlier credentials. A verified replacement uses the same
    // purchase identity and a new generation, never a second sale.
    const generation=result?.local?.version
    const identity=factory ? copy.checks[0] : generation===1?ascii(copy.unit):encode([copy.unit,generation])
    row.label=vault.scope+':'+hex(await digest(encode([vault.scope,identity])))
    row.sealed=await seal(vault,row.id,[title,artist,copy.unit,copy.size,device?.player||null,
        listener||null,result?.local?.version||0,result?.local?.grant||null,root||null,snapshot||null,copy.checks])
    if(!factory && proof.trust) {
        const archive=evidence(proof.trust,result)
        row.archive=await seal(vault,row.id+'/archive',archive)
    }
    const owner=listener?hex(await digest(encode([vault.scope,listener]))):null
    current(signal)
    return tx(['state','albums','staging'],'readwrite',(store,done,stop)=>{
        const state=store('state'),albums=store('albums'),staging=store('staging')
        const epoch=state.get('install'),staged=staging.get(row.id),holder=state.get(vault.scope)
        const duplicate=albums.get(row.label)
        duplicate.onsuccess=()=>{
            if(epoch.result?.epoch!==vault.epoch || !staged.result || signal.aborted) return stop('cancelled')
            if(owner && holder.result && owner!==holder.result) return stop('holder')
            if(duplicate.result) return stop('duplicate')
            if(owner) state.put(owner,vault.scope)
            albums.add(row,row.label)
            staging.delete(row.id)
        }
    })
}
export async function removeCopy(copy) {
    return tx(['albums','pieces','staging'],'readwrite',(store,done,stop)=>{
        const r=store('albums').get(copy.label)
        r.onsuccess=()=>{
            if(r.result?.id!==copy.id) return stop('cancelled')
            store('albums').delete(copy.label)
            drop(store,copy.id)
        }
    })
}
// Clear the current library and commit an erasure fence together. Until
// the old reader's separate database is checked, a new profile cannot enroll.
// A power loss leaves either the old transaction or a resumable quarantine.
const stores=['state','albums','staging','pieces']
export async function eraseState() {
    return tx(['state'],'readwrite',(store,done)=>{
        const state=store('state'),read=state.get('erase')
        read.onsuccess=()=>{
            const prior=read.result
            if(!prior) return done('none')
            if(prior.phase==='cleared') return done('cleared')
            if(prior.phase==='requested') state.put({phase:'interrupted',id:prior.id},'erase')
            done('interrupted')
        }
    })
}
export async function reset() {
    const id=token()
    await tx(stores,'readwrite',store=>{
        for(const name of stores) store(name).clear()
        store('state').put({phase:'requested',id},'erase')
    })
    const generation=await forget()
    assert(await clearedAccess(generation),'reset_interrupted')
    await tx(stores,'readwrite',(store,done,stop)=>{
        const state=store('state')
        const counts=stores.map(name=>store(name).count())
        const fence=state.get('erase')
        fence.onsuccess=()=>{
            if(fence.result?.id!==id || counts.some((req,i)=>req.result!==(i?0:1)))
                return stop('reset_interrupted')
            // Only a statement about this browser's two database inventories.
            // No hardware proof, serial, listener, clock or prior identifier.
            state.put({phase:'cleared'},'erase')
        }
    })
}
async function amend(copy,change) {
    return tx(['albums'],'readwrite',store=>{
        const r=store('albums').get(copy.label)
        r.onsuccess=()=>{
            if(r.result?.id===copy.id && change(r.result)) store('albums').put(r.result,copy.label)
        }
    })
}
export async function remember(vault,copy,writer,position,takeOver) {
    const mark=await seal(vault,copy.id+'/position',[position[0],Math.round(position[1]*1000)])
    return amend(copy,row=>{
        if(row.writer && !takeOver && writer!==row.writer) return false
        row.writer=writer
        row.mark=mark
        return true
    })
}
// Save only signed records actually consumed by the independent reader.
// Neither a portable credential, its secret nor an unchecked sidecar is stored.
function evidence({current,incident,proof},result) {
    const witnessed=result.info.recovery==='witness'
    assert(current instanceof Uint8Array && ['witness','current'].includes(result.info.recovery),'invalid')
    if(witnessed) assert(incident instanceof Uint8Array && proof instanceof Uint8Array,'history_required')
    return [current,witnessed?incident:null,witnessed?proof:null]
}
async function coverage(copy,archive) {
    const {id,unit,device,root,snapshot,checks,revision}=copy
    return digest(encode([id,unit,device.listener,device.version,root,snapshot,checks,revision,archive]))
}
// Clear the old attestation before reading a new kit. A crash, failed check,
// concurrent correction or a second attempt cannot restore a stale badge.
function changeCheck(copy,signal,change) {
    return tx(['albums'],'readwrite',(store,done,stop)=>{
        const req=store('albums').get(copy.label)
        req.onsuccess=()=>{
            const row=req.result
            if(signal.aborted) return stop('cancelled')
            if(row?.id!==copy.id || (row.revision||null)!==copy.revision || !change(row))
                return stop('history_changed')
            store('albums').put(row,copy.label)
        }
    })
}
export async function beginBackup(copy,signal) {
    const attempt=token()
    copy.backed=false
    await changeCheck(copy,signal,row=>{
        delete row.backed
        delete row.verification
        row.checking=attempt
        return true
    })
    return attempt
}
export async function verifiedBackup(vault,copy,signal,attempt,trust,result) {
    assert(result.info.status==='usable' && result.info.unit===copy.unit &&
        equal(trust.root,copy.root) && equal(trust.snapshot,copy.snapshot),'invalid')
    const archive=evidence(trust,result)
    const saved=await seal(vault,copy.id+'/archive',archive)
    const stamp=await seal(vault,copy.id+'/verification',await coverage(copy,archive))
    await changeCheck(copy,signal,row=>{
        if(!attempt || row.checking!==attempt) return false
        delete row.checking
        row.archive=saved
        row.verification=stamp
        return true
    })
    copy.archive={current:archive[0],incident:archive[1],proof:archive[2]}
    copy.backed=true
}
export async function exportCopy(copy,signal,progress) {
    const parts=[]
    for(let i=0;i<copy.checks.length;i++) {
        current(signal)
        parts.push(new Blob([await piece(copy,i)]))
        progress(Math.floor(100*parts.length/copy.checks.length))
    }
    current(signal)
    const album=new Blob(parts,{type:'application/octet-stream'})
    assert(album.size===copy.size,'incomplete')
    return album
}
export async function compareBackup(copy,file,signal) {
    assert(file.size===copy.size,'incomplete')
    for(let i=0;i<copy.checks.length;i++) {
        current(signal)
        const bytes=await file.slice(i*MiB,(i+1)*MiB).arrayBuffer()
        assert(equal(await digest(bytes),copy.checks[i]),'incomplete')
    }
}

// Slot -1 in pieces is separate from immutable purchase chunks [0,255].
// Protect the already authenticated records with the listener's vault key.
// Keep the original encrypted update files for portable export. Never retain
// the portable credential or its secret. Browsing does not load the history.
const historyLimit=36*MiB
export async function readHistory(vault,copy) {
    const row=await get('albums',copy.label)
    assert(row?.id===copy.id,'cancelled')
    const revision=row.revision||null
    const meta=await open(vault,row.id,row.sealed)
    assert((meta[11]||null)===revision,'history_changed')
    const sealed=await get('pieces',[copy.id,-1])
    if(!revision) {
        assert(!sealed,'history_changed')
        return {records:[],files:[],revision}
    }
    const [records,files]=await open(vault,copy.id+'/history/'+revision,sealed,historyLimit)
    assert(Array.isArray(records)&&Array.isArray(files)&&[...files,...records].every(x=>x instanceof Uint8Array))
    return {records,files,revision}
}
export async function writeHistory(vault,copy,{records,files,revision},signal) {
    current(signal)
    const next=token()
    const original=await get('albums',copy.label)
    assert(original?.id===copy.id,'cancelled')
    const meta=await open(vault,copy.id,original.sealed)
    assert((meta[11]||null)===revision,'history_changed')
    meta[11]=next
    const updated=await seal(vault,copy.id,meta)
    const sealed=await seal(vault,copy.id+'/history/'+next,[records,files],historyLimit)
    current(signal)
    await tx(['albums','pieces'],'readwrite',(store,done,stop)=>{
        const r=store('albums').get(copy.label)
        r.onsuccess=()=>{
            const row=r.result
            if(signal.aborted || row?.id!==copy.id) return stop('cancelled')
            if((row.revision||null)!==revision) return stop('history_changed')
            row.sealed=updated
            row.revision=next
            delete row.backed
            delete row.verification
            delete row.checking
            store('pieces').put(sealed,[copy.id,-1])
            store('albums').put(row,copy.label)
        }
    })
    copy.revision=next
    copy.backed=false
    return next
}
