// Both trusted publication adapters and both readers. No live data.
import assert from 'node:assert/strict'
import {randomBytes} from 'node:crypto'
import {resolve} from 'node:path'
import {pathToFileURL} from 'node:url'
import {readFile,writeFile,mkdir} from 'node:fs/promises'
import {decode,encode,equal,hex} from '../assets/vp3m/wire.mjs'
import {digest} from '../assets/vp3m/trust.mjs'
import {signCorrection,signIssue,sealUpdates} from '../tools/vp3m/updates.mjs'
import {encryptUpdate,packUpdates} from '../assets/vp3m/corrections.mjs'
import {makeUpdates,signed} from './vp3m-updates-fixture.mjs'

const here=new URL('../',import.meta.url),peer=pathToFileURL(resolve(process.argv[2])+'/')
for(const file of ['vp3m/reader','vp3m/corrections','vp3m/trust','vp3m/owner','vp3-builder/cue-trial']) {
    const path='assets/'+file+'.mjs'
    assert.deepEqual(await readFile(new URL(path,here)),await readFile(new URL(path,peer)))
}
const brands={VP3:here,Stoneward:peer}
const object=raw=>new Blob([raw])
const hash=async raw=>hex(await digest(raw))
const key=()=>randomBytes(16).toString('hex')
const read=async(folder,name)=>import(new URL(name+'.mjs',folder))

async function rehearse(folder) {
    const {beginCue,rehearseCue}=await read(folder,'assets/vp3-builder/cue-trial')
    assert.equal(rehearseCue('clean').status,'matched')
    for(const fault of ['duplicate','removed','leak','drift','route','backing','interruption','declined','playback','unrecognized'])
        assert.deepEqual(rehearseCue(fault),{status:'withheld',scope:null})
    const args={revision:key(),digest:key()+key(),recording:true,consent:true,route:key(),
        gesture:'accent',startMs:0,endMs:1500}
    for(const bad of [{consent:false},{recording:false},{revision:'name'},{digest:'secret'},{endMs:100}])
        assert.throws(()=>beginCue({...args,...bad}))
    const cue=beginCue(args),cancelled=beginCue(args)
    assert.notEqual(cue.id,cancelled.id)
    cancelled.cancel()
    const event={...args,id:cue.id,continuous:true,verifiedPath:true,isolated:true,leakage:false,
        backing:false,variation:false,replayed:false,
        first:{kind:'dry',route:args.route,atMs:cue.atMs+300,latencyMs:20,uncertaintyMs:10,
            shape:[.09,.08,.08,.09,.57,.63,.58,.54]},
        second:{kind:'acoustic',route:key(),atMs:cue.atMs+310,latencyMs:21,uncertaintyMs:15,
            shape:[.11,.13,.11,.1,.49,.54,.54,.57]}}
    assert.equal(cancelled.finish(event).status,'withheld')
    await new Promise(resolve=>setTimeout(resolve,900))
    const result=cue.finish(event)
    assert.equal(result.status,'matched')
    assert.deepEqual(Object.keys(result),['status','scope'])
    assert.equal(cue.finish(event).status,'withheld')
}

async function timeline(f) {
    const {first,other,context,narrow,binding}=f
    const {evidence}=context
    const base=decode(narrow)[2][0]
    const anchor=base[2][4]
    const rows=[base]
    for(let i=2;i<=64;i++) {
        const [v,issuer,edition,sid]=base[2]
        rows.push(signed(evidence,'update',[v,issuer,edition,sid,anchor,i,await digest(encode(rows.at(-1))),
            130+i,i===64?'withdrawn':'confirmed',null,null]))
    }
    const otherChange=await signCorrection({...context,statement:other,action:'corrected',
        issued:199,credit:'A new keys',range:null})
    const pages=packUpdates(binding,[...rows,decode(otherChange)[2][0]])
    assert.deepEqual(pages.map(raw=>decode(raw)[2].length),[64,1])
    const seal=(records,who=f.old)=>sealUpdates({...context,records,recipient:who.recipient})
    const [a,b]=await seal(pages),fresh=await seal(pages,f.fresh)
    const disputed=await signCorrection({...context,statement:first,action:'disputed',issued:131})
    const confirmed=await signCorrection({...context,statement:first,action:'confirmed',issued:132,
        records:[disputed]})
    const fork=await signCorrection({...context,statement:first,action:'withdrawn',issued:135})
    const relative=records=>signCorrection({...context,statement:first,records,issued:135,action:'corrected',
        range:[[0,21*48000]],credit:'Wider'})
    await assert.rejects(relative([narrow]))
    await assert.rejects(signCorrection({...context,statement:first,records:[narrow],issued:135,
        action:'corrected',range:null}))
    await assert.rejects(signCorrection({...context,statement:first,action:'confirmed',issued:119}))
    await assert.rejects(signCorrection({...context,statement:other,action:'corrected',issued:138,range:[[0,1]]}))
    await assert.rejects(signIssue({...f.cardArgs,number:101}))
    await assert.rejects(signIssue({...f.cardArgs,environment:'live'}))
    await assert.rejects(seal([narrow,fork]))
    await assert.rejects(seal([confirmed]))
    await assert.rejects(sealUpdates({...context,records:pages,recipient:f.old.recipient,environment:'live'}))
    const [wrappedDispute,wrappedConfirm]=await seal([disputed,confirmed])
    const [wrappedFork]=await seal([fork])
    return {pages,a,b,fresh,wrappedConfirm,wrappedDispute,wrappedFork}
}

async function cross(host,fixture,chain) {
    const {old,fresh,narrow,wrapped,first,context,binding,header}=fixture
    const {readRecovery}=await read(host,'assets/vp3m/recovery-trust')
    const {eligibleFact}=await read(host,'assets/vp3m/reader')
    const {newDeviceKey}=await read(host,'assets/vp3m/owner')
    const {reviewUpdates,exportUpdates}=await read(host,'assets/vp3m/corrections')
    const device={key:await newDeviceKey(),player:randomBytes(16)}
    const media=object(old.media)
    const before=await hash(old.media)
    const original=await readRecovery(media,{...old.options,device})
    assert.equal(original.info.status,'usable')
    assert.equal(original.info.issue.number,37)
    assert.equal(original.info.issue.total,100)
    const originalCard=structuredClone(original.info.issue)
    const {facts,edition}=original.content
    assert.equal(facts.length,3)
    for(const modification of [
        (m,f)=>f[15]='unsupported',
        (m,f)=>f[14]='Human performance verified',
        (m,f)=>f[11]='matched',
        (m,f)=>f[12]='mix',
        (m,f)=>{f[8]=f[9]=null;f[14]='declaration';f[11]='declared'},
        (m,f)=>{f[11]='declared';f[14]='Artist declaration · synth'},
        (m,f)=>{
            const [voice,keys]=m[9][0][6]
            voice[7].push(keys.slice(0,2))
            keys[8][0][3]=10001
        },
        (m,f)=>m[9][0][6][0][8][0][3]=10001,
        (m,f)=>m[9][0][6][0][7].push(m[9][0][6][2].slice(0,2)),
    ]) {
        const [m,f]=structuredClone([edition,facts[0]])
        modification(m,f)
        assert.equal(eligibleFact(f,m),false)
    }
    original.content.facts[0][13]='Untrusted display'
    original.info.issue.number=99
    const initial=await reviewUpdates(original)
    assert.equal(initial.facts[0][13],'A first')
    assert.equal(initial.issues[0].number,37)
    const apply=(files,records=[])=>reviewUpdates(original,{...old.options,files,records})
    const altered=await apply([object(wrapped),wrapped])
    assert.equal(altered.records.length,1)
    const [a,b,again]=fixture.tracks.map(t=>hex(t[0]))
    assert.deepEqual(altered.occurrences[a],altered.occurrences[again])
    assert.equal(altered.occurrences[b][0][13],'B only')
    assert.equal(altered.occurrences[a][0][13],'Shorter')
    assert.deepEqual(altered.occurrences[a][0][10],[[0,960000]])
    const conflict=await apply([chain.wrappedFork],altered.records)
    assert.equal(conflict.disputed,1)
    assert.equal(conflict.occurrences[a].length,1)
    assert.equal(conflict.occurrences[a][0][13],'A other')
    assert.equal(conflict.occurrences[b][0][13],'B only')
    assert.equal((await apply([wrapped],conflict.records)).disputed,1)
    const gap=await apply([chain.wrappedConfirm])
    assert.equal(gap.pending,1)
    assert.equal(gap.occurrences[a].length,1)
    const resolved=await apply([chain.wrappedDispute],gap.records)
    assert.equal(resolved.pending,0)
    assert.equal(resolved.occurrences[a].length,2)
    assert.equal(resolved.history.find(row=>row.id===first).state,'confirmed')
    const backwards=await apply([chain.b])
    const done=await apply([chain.a],backwards.records)
    assert.equal(done.records.length,2)
    assert.equal(done.history.find(row=>row.id===first).serial,64)
    assert.equal(done.history.find(row=>row.id===first).state,'withdrawn')
    assert.equal(done.occurrences[a].length,1)
    assert.equal(done.occurrences[a][0][13],'A new keys')
    assert.deepEqual(done.occurrences[a],done.occurrences[again])
    assert.equal(done.occurrences[b][0][13],'B only')
    const retained=await readRecovery(media,{root:old.options.root,snapshot:old.options.snapshot,
        device:{...device,...original.local}})
    assert.equal(retained.info.status,'usable')
    const resumed=await reviewUpdates(retained,{records:done.records})
    assert.deepEqual(resumed.history,done.history)
    assert.deepEqual((await apply([wrapped],resumed.records)).history,done.history)
    const exported=await exportUpdates(retained,resumed.records)
    assert.equal(exported.length,2)
    assert.ok(!equal(exported[0],chain.a))
    assert.deepEqual((await apply(exported)).history,done.history)
    assert.equal(await hash(old.media),before)
    assert.equal((await reviewUpdates(original)).facts.length,3)
    const after=await readRecovery(object(fresh.media),fresh.options)
    assert.equal(after.info.status,'usable')
    assert.deepEqual(after.info.issue,originalCard)
    assert.deepEqual((await reviewUpdates(after,{...fresh.options,files:chain.fresh})).history,done.history)
    await assert.rejects(reviewUpdates(after,{...old.options,files:[wrapped]}))
    await assert.rejects(reviewUpdates(after,{...fresh.options,files:[wrapped]}))
    await assert.rejects(apply([chain.fresh[0]]))
    const bad=wrapped.slice()
    bad[bad.length-1]^=1
    await assert.rejects(apply([bad]))
    await assert.rejects(apply([wrapped.subarray(0,34)]))
    await assert.rejects(apply([new Uint8Array(1048577)]))
    for(const change of [
        row=>row[1]=randomBytes(16),row=>row[2]=randomBytes(16),row=>row[3]=randomBytes(16),
        row=>row[4]=randomBytes(32),row=>row[5]=0,row=>row[6]=randomBytes(32),
        row=>row[7]=90,row=>row[8]='invented',row=>row[10]='X'.repeat(257),
        row=>row[9][2][12]='mix',
        row=>{row[9][2][17]=[];row[9]=signed(context.evidence,'fact',row[9][2])},
        row=>{row[9][2][10]=[[0,61*48000]];row[9]=signed(context.evidence,'fact',row[9][2])}
    ]) {
        const candidate=decode(narrow)[2][0][2]
        change(candidate)
        const row=signed(context.evidence,'update',candidate)
        const encrypted=await encryptUpdate({binding,header,recipient:old.recipient},
            encode([1,binding,[row]]))
        await assert.rejects(apply([encrypted]))
    }
}

for(const [product,folder] of Object.entries(brands)) {
    await rehearse(folder)
    console.log('PASS',product,'private simulated cue and uncertainty, leakage, duplication, replay and consent controls')
    const {approveEdition}=await read(folder,'tools/vp3m/publish')
    const fixture=await makeUpdates({publish:approveEdition})
    const changes=await timeline(fixture)
    if(process.argv[3]==='--export-owner-qa') {
        // Optional input to the isolated HomeServer owner UI and recovery rehearsals.
        // Never overwrite an existing set or mix keys from different test runs.
        const target=resolve(process.argv[4],product)
        await mkdir(target,{mode:0o700})
        const {media,options:{root,snapshot,backup,secret}}=fixture.old
        const bundle={root,'snapshot.vp3t':snapshot,'media.vp3':media,'backup.vp3b':backup,secret,
            ...fixture.recoveryRecords(),'01.vp3u':changes.a,'02.vp3u':changes.b,
            'fork.vp3u':changes.wrappedFork,'dispute.vp3u':changes.wrappedDispute,
            'confirm.vp3u':changes.wrappedConfirm,'narrow.vp3u':fixture.wrapped}
        for(const [name,bytes] of Object.entries(bundle))
            await writeFile(resolve(target,name),bytes,{mode:0o600,flag:'wx'})
    }
    const {readAlbum}=await read(folder,'assets/vp3m/reader')
    const {old}=await makeUpdates({publish:approveEdition,badCard:true})
    const faulty=await readAlbum(object(old.media),old.options)
    assert.equal(faulty.info.status,'usable')
    assert.equal(faulty.info.issueInvalid,true)
    assert.equal(faulty.info.issue,null)
    for(const [reader,host] of Object.entries(brands)) {
        await cross(host,fixture,changes)
        console.log('PASS',product,'to',reader,'signed issue, roles, repeated tracks, 64+1, gap, fork, narrowing, reissue, export and retained grant')
    }
}
