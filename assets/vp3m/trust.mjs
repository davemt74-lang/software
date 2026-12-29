// Installed trust is supplied separately. A package can never nominate its own root.
import {verifyAsync} from './noble-edwards.mjs'
import {ascii, bytes, decode, encode, equal, hex, id, join, list, requireValid as check, uint} from './wire.mjs'
export const digest=async data=>new Uint8Array(await crypto.subtle.digest('SHA-256',data))
async function verify(key,signature,message) {
    check(bytes(32,key) && bytes(64,signature))
    // Use the same strict Ed25519 policy on every platform. Pick the
    // provider before verification. Never retry a rejected signature.
    // Some mobile-profile WebKit runtimes cannot process large signed indexes.
    if (message.length>=65536) {
        check(await verifyAsync(signature,message,key,{zip215:false}))
        return
    }
    const pk=await crypto.subtle.importKey('raw',key,'Ed25519',false,['verify'])
    check(await crypto.subtle.verify('Ed25519',pk,signature,message))
}
// Callers supply the expected record domain and an independently authorized key.
export async function statement(w,kind,pk) {
    check(list(4,w) && w[0]===kind && equal(w[1],(await digest(pk)).subarray(0,16)))
    await verify(pk,w[3],encode(['VP3/1/record',kind,w[1],w[2]],4194432))
    return w[2]
}
async function snapshot(root,wire) {
    check(bytes(32,root))
    const body=await statement(decode(wire,1048576),'trust',root)
    check(list(4,body) && body[0]===1 && uint(body[1]) && body[1]>0 && uint(body[2]) &&
        Array.isArray(body[3]) && body[3].length>0 && body[3].length<=4096)
    const keys=new Map()
    for(const row of body[3]) {
        check(list(5,row))
        const [kid,pk,role,ns,state]=row
        check(bytes(32,pk) && !equal(pk,root) && equal(kid,(await digest(pk)).subarray(0,16)) &&
            !keys.has(hex(kid)) && ['active','retired','compromised'].includes(state))
        check(['publisher','evidence'].includes(role) ? id(ns) :
            ['distribution','purchase'].includes(role) && ns===null)
        keys.set(hex(kid),row)
    }
    return {keys,generation:body[1],fingerprint:hex(await digest(wire))}
}
export async function installedTrust(root,wire,retained=null) {
    // Copy mutable buffers before any asynchronous verification.
    check(bytes(32,root) && wire instanceof Uint8Array && wire.length<=1048576,'trust_required')
    const pin=new Uint8Array(root), candidate=new Uint8Array(wire)
    if (retained!==null) check(retained instanceof Uint8Array && retained.length<=1048576,'trust_required')
    const prior=retained===null ? null : new Uint8Array(retained)
    const next=await snapshot(pin,candidate)
    if (prior) {
        const old=await snapshot(pin,prior)
        check(next.generation>=old.generation,'trust_rollback')
        check(next.generation!==old.generation || next.fingerprint===old.fingerprint,'trust_conflict')
        for (const [name,key] of old.keys) {
            const after=next.keys.get(name)
            check(after && equal(encode(key.slice(0,4)),encode(after.slice(0,4))) &&
                (key[4]!=='compromised' || after[4]==='compromised'),'trust_history')
        }
    }
    function resolve(kid,role,ns,signing=false) {
        check(bytes(16,kid))
        const row=next.keys.get(hex(kid))
        check(row && row[2]===role && (row[3]===ns || equal(row[3],ns)) &&
            row[4]!=='compromised' && (!signing || row[4]==='active'),'trust_required')
        return row[1]
    }
    return Object.freeze({
        generation:next.generation, fingerprint:next.fingerprint,
        maySign:(kid,role,namespace=null)=>Boolean(resolve(kid,role,namespace,true)),
        seal:(header,index,sig)=>verify(resolve(header.subarray(24,40),'distribution',null),sig,
            join(ascii('VP3/1/seal'),header,index)),
        record:(w,kind,namespace=null)=>{
            check(list(4,w) && ['edition','fact','license','update','issue'].includes(kind))
            const role=kind==='issue'?'distribution':kind==='edition'?'publisher':kind==='license'?'purchase':'evidence'
            return statement(w,kind,resolve(w[1],role,namespace))
        }
    })
}
