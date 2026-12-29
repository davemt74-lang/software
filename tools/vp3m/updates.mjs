// Private test issuer only. Never trust a statement ID, raw replacement
// body or recording scope supplied by an editor without the signed inventory.
import {randomBytes} from 'node:crypto'
import {bytes,decode,encode,equal,hex,id,list,requireValid as check,uint} from '../../assets/vp3m/wire.mjs'
import {digest} from '../../assets/vp3m/trust.mjs'
import {validateFact} from '../../assets/vp3m/schema.mjs'
import {eligibleFact} from '../../assets/vp3m/reader.mjs'
import {encryptUpdate,validateHistory,packUpdates} from '../../assets/vp3m/corrections.mjs'

async function signed(key,kind,body) {
    const row=[kind,key.kid,body]
    return [...row,await key.sign(encode(['VP3/1/record',...row]))]
}

export async function signIssue({environment,unit,edition,trust,distribution,run,number,total,issued}) {
    check(environment==='test','test_only')
    check(id(unit) && typeof run==='string' && /^[0-9a-f]{32}$/.test(run))
    const runId=Buffer.from(run,'hex')
    const manifest=await trust.record(edition,'edition',edition[2][1])
    check(id(runId) && !equal(runId,unit) && id(manifest[2]) && uint(issued) && issued>=manifest[3] &&
        uint(number) && uint(total) && number>=1 && number<=total && total<=100)
    trust.maySign(distribution.kid,'distribution')
    const body=[1,unit,manifest[2],await digest(encode(edition)),runId,number,total,issued]
    const card=await signed(distribution,'issue',body)
    await trust.record(card,'issue')
    return ['vp3.issue.1',encode(card,4096)]
}

async function contextFor(input) {
    const {environment,record,trust,edition,sources}=input
    check(environment==='test','test_only')
    const manifest=await trust.record(edition,'edition',edition[2][1])
    let {binding,header}=input
    if(record!==undefined) {
        const fixed=decode(record,1024)
        try {
            check(list(10,fixed) && fixed[0]==='VP3/test/stock/v1' &&
                equal(fixed[3],manifest[2]) && equal(fixed[4],await digest(encode(edition))))
            binding=fixed[5]
            header=fixed[6]
        } finally {if(bytes(32,fixed[8])) fixed[8].fill(0)}
    }
    check(bytes(32,binding) && bytes(48,header))
    const facts=[]
    for(const [,aid] of manifest[10]) {
        const asset=manifest[8].find(row=>equal(row[0],aid))
        const blob=sources.get(hex(aid))
        check(asset?.[1]==='fact' && blob instanceof Blob && blob.size===asset[2] && blob.size<=65536)
        const raw=new Uint8Array(await blob.arrayBuffer())
        check(equal(await digest(raw),asset[3]))
        const record=decode(raw,65536)
        const body=await trust.record(record,'fact',record[2][2])
        validateFact(body,[null,null,null,null,edition],aid)
        check(eligibleFact(body,manifest))
        facts.push(body)
    }
    return {edition:manifest,facts,binding,header,trust}
}

export async function signCorrection(input) {
    const {trust,statement,evidence,issued,action,records=[],range,credit,reason=null}=input
    const context=await contextFor(input)
    const previous=await validateHistory(context,records)
    const chain=previous.chains.get(statement)
    check(chain && !previous.pending && ![...previous.chains.values()].some(c=>c.rows.size!==c.serial))
    const {fact,original,anchor,parent,serial,asOf}=chain
    check(uint(issued) && issued>=asOf)
    trust.maySign(evidence.kid,'evidence',fact[2])
    let replacement=null
    if(action==='corrected') {
        const newer=fact.slice()
        newer[1]=randomBytes(16)
        if(range!==undefined) newer[10]=range
        if(credit!==undefined) newer[13]=credit
        newer[16]=issued
        replacement=await signed(evidence,'fact',newer)
    } else check(range==null && credit==null)
    const update=await signed(evidence,'update',[1,fact[2],fact[3],original[1],anchor,
        serial+1,parent,issued,action,replacement,reason])
    const [result]=packUpdates(context.binding,[update])
    const checked=await validateHistory(context,[...records,result])
    check(checked.chains.get(statement).serial===serial+1)
    return result
}

export async function sealUpdates(input) {
    const {environment,recipient,records}=input
    check(environment==='test','test_only')
    check(bytes(32,recipient) && Array.isArray(records))
    if(!records.length) return []
    const context=await contextFor(input)
    const retained=records.map(raw=>new Uint8Array(raw))
    const {chains}=await validateHistory(context,retained)
    // A partial or conflicting source register must be repaired before
    // replacement. A genuine signed dispute still travels with the copy.
    for(const chain of chains.values()) check(chain.serial===chain.rows.size)
    const files=[]
    for(const record of retained)
        files.push(await encryptUpdate({...context,recipient},record))
    return files
}
