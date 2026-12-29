// Node 24. Run from VP3 with the Stoneward checkout supplied as argv[2].
import assert from 'node:assert/strict'
import {randomBytes,createHash} from 'node:crypto'
import {readFile} from 'node:fs/promises'
import {resolve} from 'node:path'
import {pathToFileURL} from 'node:url'
import {makeTrustFixture} from './vp3m-recovery-trust-fixture.mjs'
import {newDeviceKey} from '../assets/vp3m/owner.mjs'
import {ENVELOPE} from '../assets/vp3m/wire.mjs'

const local=new URL('../',import.meta.url)
const peer=pathToFileURL(resolve(process.argv[2])+'/')
for (const name of ['recovery-trust','trust','reader']) {
    const file='assets/vp3m/'+name+'.mjs'
    assert.deepEqual(await readFile(new URL(file,local)),await readFile(new URL(file,peer)))
}
function damaged(value,offset=value.length-1) {
    const bad=new Uint8Array(value)
    bad[offset]^=1
    return bad
}
async function exercise(f,reader) {
    const {openRecovery,readRecovery,recoveryTrust}=reader
    const {root,snapshot,retired,current,media,backup,secret,incident,proof}=f
    const {bundle,entries,policy,receipt,update,purchase,authority}=f.test
    const file=new Blob([media])
    const owner={root,snapshot,backup,secret}
    const known={...owner,current,retained:retired}
    const witnessed={...known,incident,proof}
    const check=async (options,status,input=file)=>{
        const result=await readRecovery(input,options)
        assert.equal(result.info.status,status)
        if (status!=='usable') {
            assert.equal(result.local,undefined)
            assert.equal(result.audioFrom,undefined)
        }
        return result
    }
    const approved=await recoveryTrust(known)
    assert.deepEqual(approved,{generation:3,fingerprint:createHash('sha256').update(current).digest('hex')})
    const pending={...known,current:new Uint8Array(current)}
    const result=recoveryTrust(pending)
    pending.current.fill(0)
    assert.deepEqual(await result,approved)
    await assert.rejects(()=>recoveryTrust({...known,root:null}),/trust_required/)
    await assert.rejects(()=>recoveryTrust({...known,root:randomBytes(32)}),/invalid/)
    await assert.rejects(()=>recoveryTrust({...known,current:damaged(current)}),/invalid/)
    await assert.rejects(()=>recoveryTrust({...known,retained:damaged(retired)}),/invalid/)
    await assert.rejects(()=>recoveryTrust({...known,current:bundle(3,entries.slice(1))}),/trust_history/)
    await assert.rejects(()=>recoveryTrust({...known,snapshot:bundle(2,entries)}),/trust_conflict/)
    await check({...owner,retained:retired},'trust_rollback')
    await check({...owner,current:retired,retained:current},'trust_rollback')
    await check({...owner,current:bundle(2,entries),retained:retired},'trust_conflict')
    await check({...known,current:bundle(4,entries),retained:current},'trust_history')
    await check({...owner,root:undefined},'trust_required')
    await check(owner,'claim_needed',file.slice(0,-ENVELOPE))
    const device={key:await newDeviceKey(),player:randomBytes(16)}
    const original=await check({...owner,device},'usable')
    assert.equal(original.info.recovery,'current')
    const saved={...device,...original.local}
    const old=await check({...owner,current:retired},'usable')
    assert.equal(old.info.generation,2)
    assert.equal(old.content.facts.length,1)
    const optional=await check({...known,current:update('evidence')},'usable')
    assert.equal(optional.info.recovery,'current')
    assert.equal(optional.content.facts.length,0)
    await check(known,'history_required')
    await check({...known,device},'history_required')
    await check({...known,proof},'history_required')
    await check({...known,incident},'history_required')
    await check({...known,snapshot:current},'history_required')
    for (const change of [
        {proof:damaged(proof)},{incident:damaged(incident)},{proof:incident},{incident:proof},
        {witness:randomBytes(32)},{proof:new Uint8Array(4097)},{proof:receipt(99)},
        {proof:receipt(230)},{proof:receipt(240)},{incident:policy(retired)},
        {incident:policy(current,f.witness,301)},{proof:receipt(220,undefined,retired)},
        {incident:policy(current,purchase.pk),proof:receipt(130,purchase)},
        {incident:policy(current,authority.pk),proof:receipt(130,authority)},
        {proof:receipt(130,purchase)}
    ]) await check({...witnessed,...change},'history_required')
    await check(witnessed,'history_required',new Blob([damaged(media)]))
    await check(witnessed,'history_required',new Blob([damaged(media,media.length-ENVELOPE-1)]))
    await check({...witnessed,secret:'wrong'},'locked')
    await check({...witnessed,device:{...saved,grant:damaged(saved.grant)}},'locked')
    await check({...witnessed,device:{...saved,player:randomBytes(16)}},'locked')
    const local=await check({root,snapshot,current,device:saved},'usable')
    assert.equal(local.info.recovery,'device')
    assert.equal(local.local,undefined)
    assert.equal(local.content.facts.length,0)
    const fresh=await openRecovery(file,{...witnessed,device})
    assert.equal(fresh.info.status,'provisional')
    assert.equal(fresh.local,undefined)
    const restored=await fresh.verify()
    assert.equal(restored.info.status,'usable')
    assert.equal(restored.info.generation,3)
    assert.equal(restored.info.recovery,'witness')
    assert.ok(restored.local)
    assert.equal(restored.content.facts.length,0)
    assert.equal(restored.info.evidenceUnavailable.length,1)
    assert.deepEqual(restored.info.order,original.info.order)
    assert.deepEqual(await restored.audioRange(restored.info.order[0],0,960),
        await original.audioRange(original.info.order[0],0,960))
    // Same slice contract as both the private IndexedDB and delivery adapters.
    // A partial last block cannot request one byte outside the original file.
    const ranges=(data,unit=f.unit)=>Object.freeze({
        kind:'vp3m-immutable-ranges',size:data.size,unit,
        slice(start,end) {
            assert.ok(start>=0 && end>start && end<=data.size && end-start<=4194384)
            return data.slice(start,end)
        }
    })
    const staged=await check({...witnessed,device},'usable',ranges(file))
    assert.ok(staged.local)
    assert.equal(staged.info.recovery,'witness')
    const reopened=await check({root,snapshot,current,device:{...device,...staged.local}},'usable',ranges(file))
    assert.equal(reopened.info.recovery,'device')
    assert.equal(reopened.content.facts.length,0)
    await check(witnessed,'history_required',ranges(new Blob([damaged(media)])))
    await check(witnessed,'range_changed',ranges(file,'0'.repeat(32)))
    await check(witnessed,'invalid',{...ranges(file)})
    const interrupted=Object.freeze({...ranges(file),slice(start,end) {
        if (start===1048576) throw Error('range_expired')
        return file.slice(start,end)
    }})
    await check(witnessed,'range_expired',interrupted)
    const altered=damaged(media,media.length-ENVELOPE-1)
    await check({...witnessed,proof:receipt(130,undefined,snapshot,altered)},'incomplete',new Blob([altered]))
    for (const role of ['publisher','purchase','distribution']) {
        const latest=update(role)
        await check({...known,current:latest},'history_required')
        const accepted=await check({...witnessed,current:latest,incident:policy(latest)},'usable')
        assert.equal(accepted.info.recovery,'witness')
        assert.equal(accepted.content.facts.length,1)
    }
    // A different compromised key does not block clean core verification.
    const kid=createHash('sha256').update(f.witness).digest().subarray(0,16)
    const rows=[...entries,[kid,f.witness,'purchase',null,'compromised']]
    const clean=await check({...owner,current:bundle(4,rows)},'usable')
    assert.equal(clean.info.recovery,'current')
}
for (const [brand,base] of [['VP3',local],['Stoneward',peer]]) {
    const {approveEdition}=await import(new URL('tools/vp3m/publish.mjs',base))
    const fixture=await makeTrustFixture(approveEdition)
    for (const [name,reader] of [['VP3',local],['Stoneward',peer]]) {
        await exercise(fixture,await import(new URL('assets/vp3m/recovery-trust.mjs',reader)))
        console.log('PASS',brand,'publisher to',name,'recovery, snapshots, incidents, grants and exact-byte history')
    }
}
