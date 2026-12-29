// VP3U 1.0. Authenticated sidecars correct evidence only. They never
// overwrite a purchase, alter media or change a device's listening rights.
import {ascii,bytes,decode,encode,equal,hex,id,join,list,requireValid as check,uint} from './wire.mjs'
import {digest} from './trust.mjs'
import {licenseContext,openGCM,recover} from './owner.mjs'
import {validateFact} from './schema.mjs'
import {eligibleFact} from './reader.mjs'

const prefix=Uint8Array.of(86,80,51,85,1,0,0,0)
const mib=1048576,clearLimit=mib-56
const same=(a,b)=>equal(encode(a),encode(b))
const info=binding=>join(ascii('VP3/1/update'),binding)
const validReason=s=>s===null || (typeof s==='string' && s.length>0 && ascii(s).length<=256 &&
    !/[\x00-\x08\x0b-\x1f\ud800-\udfff]/u.test(s))

function inventory(records,files) {
    check(Array.isArray(records) && Array.isArray(files) &&
        records.length+files.length<=1024,'capacity')
    let size=0
    for(const raw of records) {
        check(raw instanceof Uint8Array && raw.length && raw.length<=clearLimit,'invalid_update')
        size+=raw.length
    }
    for(const file of files) {
        const n=file instanceof Blob?file.size:file instanceof Uint8Array?file.length:0
        check(n>56 && n<=mib,'invalid_update')
        size+=n
    }
    check(size<=16*mib,'capacity')
}

async function unseal(file,context,owner) {
    const raw=file instanceof Blob?new Uint8Array(await file.arrayBuffer()):new Uint8Array(file)
    check(equal(raw.subarray(0,8),prefix),'invalid_update')
    const [key,nonce]=await licenseContext(owner.key,owner.pk,raw.subarray(8,40),info(context.binding))
    return openGCM(key,nonce,join(prefix,context.header),raw.subarray(40))
}

// Reuse the existing HPKE suite, always with a fresh sender key and a separate
// context from the owner envelope. Only the subject's public key is required.
export async function encryptUpdate({header,binding,recipient},bundle) {
    check(bytes(48,header) && bytes(32,binding) && bytes(32,recipient))
    inventory([bundle],[])
    const [v,subject,rows]=decode(bundle,clearLimit)
    check(v===1 && equal(subject,binding) && Array.isArray(rows) && rows.length>=1 && rows.length<=64)
    const pair=await crypto.subtle.generateKey('X25519',false,['deriveBits'])
    const enc=new Uint8Array(await crypto.subtle.exportKey('raw',pair.publicKey))
    const [key,iv]=await licenseContext(pair.privateKey,recipient,enc,info(binding),true)
    const box=await crypto.subtle.encrypt({name:'AES-GCM',iv,additionalData:join(prefix,header)},key,bundle)
    return join(prefix,enc,new Uint8Array(box))
}

function statements({edition,facts}) {
    const result=new Map()
    for(const fact of facts) {
        const match=edition[10].find(([key])=>equal(key,fact[1]))
        check(match)
        const asset=edition[8].find(row=>equal(row[0],match[1]) && row[1]==='fact')
        check(asset && eligibleFact(fact,edition))
        const entry={original:fact,fact,asset:match[1],anchor:asset[3],parent:asset[3],rows:new Map(),
            asOf:fact[16],serial:0,state:'original',changes:[],ids:new Set([hex(fact[1])])}
        result.set(hex(fact[1]),entry)
    }
    return result
}

// Check replacement identity, original subject and non-expansion even when
// the immediately preceding serial is still on another drive.
function restricted(before,after) {
    check(same(before.slice(2,10),after.slice(2,10)) && same(before.slice(11,13),after.slice(11,13)))
    check(same(before.slice(14,16),after.slice(14,16)) && same(before[17],after[17]))
    check(after[16]>=before[16])
    if(before[10]===null) check(after[10]===null)
    else check(after[10]!==null && after[10].every(([a,b])=>before[10].some(([lo,hi])=>lo<=a && b<=hi)))
}

async function collect(row,map,{edition,trust}) {
    check(list(4,row) && list(11,row[2]))
    const [v,issuer,eid,sid,source,serial,parent,when,state,replacement,reason]=
        await trust.record(row,'update',row[2][1])
    check(v===1 && id(issuer) && id(sid) && equal(eid,edition[2]) && uint(serial) && serial>=1 &&
        bytes(32,parent) && uint(when) && validReason(reason) &&
        ['disputed','withdrawn','confirmed','corrected'].includes(state))
    const chain=map.get(hex(sid))
    check(chain && equal(issuer,chain.original[2]) && equal(source,chain.anchor) && when>=chain.original[16])
    if(serial===1) check(equal(parent,source))
    if(state==='corrected') {
        const next=await trust.record(replacement,'fact',issuer)
        check(list(18,next) && id(next[1]) && !edition[10].some(([key])=>equal(key,next[1])))
        // The asset in the signed edition belongs to the original finding.
        // Validate the new body against the same signed slot and subject.
        const test=next.slice()
        test[1]=sid
        validateFact(test,[null,null,null,null,[null,null,edition]],chain.asset)
        restricted(chain.original,next)
        check(next[16]<=when && eligibleFact(next,edition))
    } else check(replacement===null)
    const hash=await digest(encode(row,clearLimit))
    if(!chain.rows.has(serial)) chain.rows.set(serial,new Map())
    chain.rows.get(serial).set(hex(hash),{row,hash})
}

function apply(chain,step,entry) {
    const [, , , , , ,parent,when,state,replacement,reason]=entry.row[2]
    check(equal(chain.parent,parent) && when>=chain.asOf)
    if(replacement) {
        const next=replacement[2]
        restricted(chain.fact,next)
        const key=hex(next[1])
        check(!chain.ids.has(key))
        chain.ids.add(key)
        chain.fact=next
    }
    chain.parent=entry.hash
    chain.asOf=when
    chain.serial=step
    chain.state=state
    chain.changes.push({serial:step,state,when,reason})
}

// Server checks and offline imports share the identical sequence rules.
// Callers must carry forward all returned signed bundles, including gaps and
// both branches of a fork. A display summary is never a substitute for them.
export async function validateHistory(context,records) {
    inventory(records,[])
    const chains=statements(context)
    let count=0
    for(const raw of records) {
        const packet=decode(raw,clearLimit)
        check(list(3,packet) && packet[0]===1 && equal(packet[1],context.binding))
        const updates=packet[2]
        check(Array.isArray(updates) && updates.length>=1 && updates.length<=64)
        check((count+=updates.length)<=8192,'capacity')
        for(const update of updates) await collect(update,chains,context)
    }
    const canonical=[],history=[],facts=[],occurrences=Object.create(null)
    let pending=0,disputed=0
    for(const [id,entry] of chains) {
        let halted=false,missing=false,fork=false
        for(const serial of [...entry.rows.keys()].sort((a,b)=>a-b)) {
            const slot=entry.rows.get(serial)
            for(const value of slot.values()) canonical.push(value.row)
            if(slot.size!==1) { fork=true;halted=true }
            if(!halted && serial!==entry.serial+1) { missing=true;halted=true }
            if(!halted) apply(entry,serial,slot.values().next().value)
        }
        const state=fork?'fork':missing?'pending':entry.state
        if(missing) pending++
        if(fork || state==='disputed') disputed++
        const {fact,asOf,serial,changes}=entry
        const targets=context.edition[6].filter(t=>equal(t[1],fact[4]) && equal(t[2],fact[5]) &&
            equal(t[7],fact[6])).map(t=>hex(t[0]))
        history.push({id,role:fact[12],state,serial,asOf,changes,occurrences:targets})
        if(halted || state==='withdrawn' || state==='disputed') continue
        facts.push(fact)
        for(const key of targets) (occurrences[key]??=[]).push(fact)
    }
    return {chains,history,facts,occurrences,pending,disputed,canonical}
}

// Retain a compact set of signed rows, each fitting one transport frame.
// An approval and its signature are never modified to fit the size budget.
export function packUpdates(binding,rows) {
    const result=[]
    let group=[],size=0
    const flush=()=>{
        if(group.length) result.push(encode([1,binding,group],clearLimit))
        group=[]
        size=0
    }
    for(const row of rows) {
        const length=encode(row,clearLimit).length
        if(group.length===64 || size+length+38>clearLimit) flush()
        group.push(row)
        size+=length
    }
    flush()
    inventory(result,[])
    return result
}

export async function reviewUpdates(album,{records=[],files=[],backup,secret}={}) {
    const context=album.recordingContext()
    inventory(records,files)
    const retained=records.map(raw=>new Uint8Array(raw))
    const imports=[...files]
    try {
        if(imports.length) {
            const owner=await recover(backup,secret)
            check(owner.version===context.version && equal(owner.pk,context.recipient))
            for(const file of imports) retained.push(await unseal(file,context,owner))
        }
        const {history,facts,occurrences,pending,disputed,canonical}=await validateHistory(context,retained)
        return {history,facts,occurrences,pending,disputed,records:packUpdates(context.binding,canonical),
            issues:context.issue?[context.issue]:[]}
    } catch(error) {
        throw Error(error.message==='capacity'?'capacity':'invalid_update')
    } finally {
        for(const item of retained) item.fill(0)
    }
}

export async function exportUpdates(album,records) {
    const context=album.recordingContext(),output=[]
    for(const bundle of (await reviewUpdates(album,{records})).records) {
        try {output.push(await encryptUpdate(context,bundle))}
        finally {bundle.fill(0)}
    }
    return output
}
