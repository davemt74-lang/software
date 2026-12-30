// Private device grants are bound by VP3M to this player, listener and envelope.
// No bearer code, backup, portable key, title, art, lyrics or audio is persisted.
import {newDeviceKey} from '../vp3m/owner.mjs'
import {digest} from '../vp3m/trust.mjs'
import {hex,ENVELOPE} from '../vp3m/wire.mjs'

export async function fileKey(file) {
    const end=await file.slice(file.size-ENVELOPE,file.size).arrayBuffer()
    return hex(await digest(end))
}

export async function installation() {
    return {key:await newDeviceKey(),player:crypto.getRandomValues(new Uint8Array(16))}
}

let opening
function database() {
    if (opening) return opening
    return opening=new Promise((resolve,reject)=>{
        const req=indexedDB.open('vp3-reader-local-v1',1)
        req.onupgradeneeded=()=>req.result.createObjectStore('copies')
        req.onblocked=req.onerror=()=>reject(Error('storage'))
        req.onsuccess=()=>{
            req.result.onversionchange=()=>{ req.result.close(); opening=null }
            resolve(req.result)
        }
    })
}
async function transact(mode,action) {
    const db=await database()
    return new Promise((resolve,reject)=>{
        const tx=db.transaction('copies',mode)
        const req=action(tx.objectStore('copies'))
        tx.oncomplete=()=>resolve(req.result)
        tx.onerror=tx.onabort=()=>reject(Error('storage'))
    })
}
// Forget invalidates even a pending, slow full verification in another tab.
const epochKey='!epoch'
export const savedAccess=()=>transact('readonly',s=>s.count(IDBKeyRange.bound('0','g')))
export function recall(id) {
    return transact('readonly',store=>{
        const item=store.get(id),stamp=store.get(epochKey)
        return {get result(){return {saved:item.result,epoch:stamp.result}}}
    })
}
export const forget=()=>transact('readwrite',store=>{
    store.clear()
    const value=hex(crypto.getRandomValues(new Uint8Array(16)))
    store.put(value,epochKey)
    return {result:value}
})
// Count every record, including keys outside the old player lookup range.
export function clearedAccess(expected) {
    return transact('readonly',store=>{
        const count=store.count(),stamp=store.get(epochKey)
        return {get result(){return !!expected && count.result===1 && stamp.result===expected}}
    })
}
export function keep(id,data,epoch) {
    return transact('readwrite',store=>{
        const stamp=store.get(epochKey)
        stamp.onsuccess=()=>{
            if(stamp.result!==epoch) return store.transaction.abort()
            store.put(data,id)
        }
        return stamp
    })
}
// The last active tab owns updates. Closing an older tab must not rewind it.
export function bookmark(id,player,position,writer,takeOver) {
    return transact('readwrite',store=>{
        const req=store.get(id)
        req.onsuccess=()=>{
            const item=req.result
            if(item && hex(item.device.player)===player && (takeOver||item.writer===writer))
                store.put({...item,position,writer},id)
        }
        return req
    })
}
