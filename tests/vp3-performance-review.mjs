// Private QA only. One-use signer keys and opaque test identifiers.
import assert from 'node:assert/strict'
import {generateKeyPairSync,randomBytes,sign} from 'node:crypto'
import {readFile} from 'node:fs/promises'
import {resolve} from 'node:path'
import {pathToFileURL} from 'node:url'

const id=()=>randomBytes(16).toString('hex')
const at=()=>Math.floor(Date.now()/1000)
const keys=new Map()
function principal() {
    const {privateKey,publicKey}=generateKeyPairSync('ed25519')
    const who=id()
    keys.set(who,privateKey)
    return {id:who,publicKey}
}
const reviewer=()=>({...principal(),trained:true,independent:true})
const applicant=principal(), witness=principal(), one=reviewer(), two=reviewer()
const roster={environment:'test',applicant,seller:id(),performer:applicant.id,witness,reviewers:[one,two]}
const claim={edition:id(),track:id(),revision:id(),part:id(),partRevision:id(),digest:id()+id(),samples:96000,
    start:24000,end:48000,role:'voice',edits:['tuning','comping'],evidence:id()+id(),inspection:true,display:true}
const checks={authority:true,approvedCredit:true,declaration:true,originalTakes:true,sessionHistory:true,
    timing:true,corroboration:true,conflictsResolved:true,editsDisclosed:true,approvedBounce:true,
    exactRelease:true,noSubstitution:true,independent:true}
const action=(person,type,rest={})=>({actor:person.id,type,issued:at(),...rest})
const submit=()=>action(applicant,'submit')
const seen=()=>action(witness,'witness',{account:'observed'})
const appeal=()=>action(applicant,'appeal',{reason:'scope'})
const accept=(who=one)=>action(who,'decide',{outcome:'support',reason:'traced',checks})
const abstain=(who=one)=>action(who,'decide',{outcome:'uncertain',reason:'conflict',
    checks:{...checks,conflictsResolved:false}})
const auth=(desk,input,key=keys.get(input.actor))=>sign(null,desk.payload(input),key)
const send=(desk,input)=>desk.apply(input,auth(desk,input))
const local=new URL('../tools/vp3m/performance-review.mjs',import.meta.url)
const peer=pathToFileURL(resolve(process.argv[2],'tools/vp3m/performance-review.mjs'))
assert.deepEqual(await readFile(local),await readFile(peer))
for(const [name,url] of Object.entries({VP3:local,Stoneward:peer})) {
    const {openReview}=await import(url)
    for(const bad of [{environment:'live'},{reviewers:[one]},{reviewers:[one,one]},
        {reviewers:[one,{...two,publicKey:applicant.publicKey}]},{seller:two.id},{performer:one.id},
        {witness:{...witness,id:one.id}},{witness:{...witness,publicKey:one.publicKey}},
        {reviewers:[one,{...two,independent:false}]},{reviewers:[one,{...two,trained:false}]}])
        assert.throws(()=>openReview({...roster,...bad},claim))
    for(const bad of [{role:'mix'},{role:'programming'},{edits:['replacement']},{start:claim.end},
        {end:claim.samples+1},{inspection:false},{display:false},{digest:'file'},{name:'private'},
        {aiScore:1},{notes:'private'},{recording:new Uint8Array(64)}])
        assert.throws(()=>openReview(roster,{...claim,...bad}))
    const desk=openReview(roster,claim)
    const request=submit(), signed=auth(desk,request)
    assert.throws(()=>desk.payload({...request,issued:0}))
    assert.throws(()=>desk.payload({...request,issued:at()+3600}))
    assert.throws(()=>openReview(roster,claim).apply(request,signed))
    assert.throws(()=>openReview(roster,{...claim,part:id()}).apply(request,signed))
    assert.throws(()=>desk.apply(request,auth(desk,request,keys.get(one.id))))
    assert.equal(desk.apply(request,signed).state,'pending')
    assert.throws(()=>desk.apply(request,signed))
    assert.throws(()=>desk.payload(accept()))
    send(desk,seen())
    for(const invalid of [applicant,witness,reviewer()]) assert.throws(()=>desk.payload(accept(invalid)))
    for(const k of Object.keys(checks))
        assert.throws(()=>desk.payload({...accept(),checks:{...checks,[k]:false}}))
    assert.throws(()=>desk.payload({...accept(),checks:{...checks,model:true}}))
    assert.throws(()=>desk.payload({...accept(),notes:'private'}))
    const denial={...abstain(),outcome:'deny'}, proof=auth(desk,denial)
    assert.throws(()=>desk.apply(accept(),proof))
    assert.throws(()=>desk.apply(denial,auth(desk,denial,keys.get(applicant.id))))
    const denied=desk.apply(denial,proof)
    assert.ok(denied.appealable && denied.state==='denied' && !denied.publicClaim)
    assert.throws(()=>desk.payload({...appeal(),actor:witness.id}))
    assert.equal(send(desk,appeal()).state,'second-review')
    assert.throws(()=>desk.payload(accept()))
    const accepted=send(desk,accept(two))
    assert.equal(accepted.state,'supported')
    assert.ok(!accepted.appealable && !accepted.publicClaim)
    assert.notEqual(accepted.receipt,denied.receipt)
    assert.throws(()=>desk.payload(appeal()))
    assert.throws(()=>desk.payload(accept(two)))
    assert.deepEqual(Object.keys(accepted).sort(),['appealable','asOf','id','policy','publicClaim','receipt','state'])
    assert.equal(send(desk,action(applicant,'withdraw')).state,'closed')
    assert.equal(desk.status().receipt,null)
    assert.throws(()=>desk.payload(submit()))
    const contested=openReview(roster,claim)
    send(contested,submit())
    send(contested,{...seen(),account:'contrary'})
    assert.throws(()=>contested.payload(accept()))
    assert.equal(send(contested,abstain()).state,'second-review')
    assert.throws(()=>contested.payload(accept(two)))
    assert.throws(()=>contested.payload(abstain()))
    assert.equal(send(contested,abstain(two)).state,'withheld')
    contested.close()
    const disputed=openReview(roster,claim)
    send(disputed,submit())
    send(disputed,seen())
    assert.equal(send(disputed,accept()).state,'supported')
    assert.equal(send(disputed,appeal()).state,'second-review')
    assert.equal(send(disputed,{...abstain(two),outcome:'deny'}).state,'denied')
    disputed.close()
    console.log('PASS',name,'private role review, signed witness, denials, appeals, escalation and consent withdrawal')
}
