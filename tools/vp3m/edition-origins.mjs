// Host project inventory and optional private server receipts are separate
// from artist-entered metadata. No microphone recording or raw project path
// is attached. A receipt describes render coverage, never human identity.
import {randomBytes} from 'node:crypto'
import {isDeepStrictEqual as same} from 'node:util'
import {requireValid as check} from '../../assets/vp3m/wire.mjs'

const types=['capture','import','sample','synth','generated','mix','unknown']
const id=()=>randomBytes(16)
const validId=x=>typeof x==='string' && /^[0-9a-f]{32}$/.test(x) && !/^0+$/.test(x)
const validPart=p=>p && typeof p.role==='string' && p.role.trim() && types.includes(p.origin)

// Validate both the complete contributing inventory and what reached the
// rendered signal. An identical project list alone misses muted tracks.
function verifyRender(file,parts,receipt,duration) {
    const test=ok=>check(ok,'invalid_receipt')
    test(receipt.active===true && receipt.consent===true && Number.isSafeInteger(receipt.time) &&
        receipt.time>0 && receipt.time<=Math.floor(Date.now()/1000) &&
        file.revision && receipt.revision===file.revision &&
        receipt.original===file.digest && receipt.approved===file.approved &&
        Array.isArray(receipt.parts) && Array.isArray(receipt.rendered) &&
        parts.length && file.knownParts?.length===parts.length &&
        receipt.parts.length===parts.length && receipt.rendered.length===parts.length)
    const spans=[]
    for (const [i,part] of parts.entries()) {
        test(validId(part.id) && validId(part.revision) && part.origin!=='unknown')
        const expected={id:part.id,revision:part.revision,role:part.role,origin:part.origin,
            parents:part.parents??[],actions:part.actions??[],rate:part.rate,samples:part.samples,ranges:part.ranges}
        test(same(receipt.parts[i],expected) && same(receipt.rendered[i],expected))
        test(Number.isSafeInteger(part.rate) && part.rate>0 && Number.isSafeInteger(part.samples) &&
            part.samples>0 && Array.isArray(part.ranges) && part.ranges.length>0 && part.ranges.length<=256)
        for (const range of part.ranges) {
            test(Array.isArray(range) && range.length===5)
            const [a,b,start,end,route]=range
            test([a,b,start,end].every(Number.isSafeInteger) && 0<=a && a<b && b<=part.samples &&
                0<=start && start<end && end<=duration && typeof route==='string' && route.trim())
            spans.push([start,end])
        }
    }
    let next=0
    for(const [start,end] of spans.sort((a,b)=>a[0]-b[0])) {
        test(start<=next)
        next=Math.max(next,end)
    }
    test(next===duration)
}

function combine(source,known) {
    check(source && types.includes(source.origin) && Array.isArray(source.parts) &&
        source.parts.length<=128 && source.parts.every(validPart),'invalid_source')
    check(Array.isArray(known) && known.length<=128,'parts_changed')
    const inventory=new Map()
    for (const p of known) {
        check(validId(p.id) && validId(p.revision) && !inventory.has(p.id),'parts_changed')
        inventory.set(p.id,p)
    }
    const present=new Set()
    const parts=source.parts.map(p=>{
        if(p.id!=null) {
            check(validId(p.id) && !present.has(p.id),'invalid_source')
            present.add(p.id)
        }
        const fixed=inventory.get(p.id)
        if (!fixed) return p
        check(fixed.revision===p.revision && fixed.role===p.role &&
            (!fixed.origin || fixed.origin==='unknown' || fixed.origin===p.origin),'parts_changed')
        // Derive lineage from the server. The form can add a declaration
        // and a credit, but cannot remove a route or supply a new mapping.
        for(const key of ['parents','actions','rate','samples','ranges']) {
            if(p[key]!=null) check(same(p[key],fixed[key]??[]),'parts_changed')
        }
        return {...fixed,origin:p.origin,credit:p.credit}
    })
    check([...inventory.keys()].every(k=>present.has(k)),'parts_changed')
    return parts
}

export function originFor({file,source,receipt,occurrences,audio,addFact}) {
    const parts=combine(source,file.knownParts??[])
    const [, ,frames,head,tail]=file.detail
    const duration=frames*1152-head-tail
    if(receipt!=null) verifyRender(file,parts,receipt,duration)
    const content=id(),revision=id(),digest=Buffer.from(file.approved,'hex')
    const mix=[content,revision,audio,digest]
    // Random edition-local aliases avoid leaking private host identifiers.
    const aliases=new Map()
    for(const part of parts) if(part.id) aliases.set(part.id,[id(),id()])
    const declaredAt=Math.floor(Date.now()/1000)
    const declare=(keys,role,origin,credit)=>{
        addFact([...mix,...keys,null,'declared',role,credit||null,'Artist declaration · '+origin,'1.0',
            declaredAt,['No independent performance verification']])
    }
    declare([null,null],'mix',source.origin,source.credit)
    if(receipt!=null) addFact([...mix,null,null,[[0,duration]],'matched','mix',null,
        'Private test render comparison','1.0',receipt.time,['No identity or performance verification']])
    const rows=parts.map(part=>{
        const keys=aliases.get(part.id)??[id(),id()]
        const parents=(part.parents??[]).map(parent=>{
            check(aliases.has(parent),'invalid_source')
            return aliases.get(parent)
        })
        declare(keys,part.role,part.origin,part.credit)
        const status=receipt!=null?'documented':part.origin==='unknown'?'unknown':'declared'
        return [...keys,part.role,part.origin,status,part.rate??null,part.samples??null,
            parents,part.ranges??null,part.actions??[]]
    })
    if(!rows.length) rows.push([id(),id(),'mix',source.origin,source.origin==='unknown'?'unknown':'declared',
        null,null,[],null,[]])
    const status=receipt!=null?'complete':rows.every(r=>r[3]==='unknown')?'unknown':'partial'
    return [1,content,revision,audio,status,occurrences,rows]
}
