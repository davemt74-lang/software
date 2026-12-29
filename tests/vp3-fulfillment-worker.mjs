// node tests/vp3-fulfillment-worker.mjs ../stoneward
// Real worker processes use silent MPEG frames, test signers and local guest
// profiles. No original audio, deployment credentials or live payments.
import assert from 'node:assert/strict'
import {spawnSync} from 'node:child_process'
import {randomBytes,createHash} from 'node:crypto'
import {openAsBlob} from 'node:fs'
import {mkdtemp,writeFile,readFile,readdir,rm,stat,symlink} from 'node:fs/promises'
import {tmpdir} from 'node:os'
import {resolve,join} from 'node:path'
import {fileURLToPath,pathToFileURL} from 'node:url'
import {readAlbum} from '../assets/vp3m/reader.mjs'
import {hex,ENVELOPE} from '../assets/vp3m/wire.mjs'
import {createGuest,recoverGuest,answerGuest} from '../assets/vp3m-guest.mjs'

const other=await import(pathToFileURL(resolve(process.argv[2],'assets/vp3m/reader.mjs')))
const base=await mkdtemp(join(tmpdir(),'vp3-issue-'))
const id=()=>randomBytes(16).toString('hex')
const hash=value=>createHash('sha256').update(value).digest('hex')
const party={environment:'test'}
const fault=async (op,input)=>run(op,input,true)

async function run(op,input,failure=false) {
    const dir=await mkdtemp(join(base,op+'-'))
    const file=name=>join(dir,name)
    const get=name=>readFile(file(name))
    const worker=['prepare','build'].includes(op)?'build-edition':'dispatch'
    const path=fileURLToPath(new URL('../tools/vp3m/'+worker+'.mjs',import.meta.url))
    await writeFile(file('input.json'),JSON.stringify(input),{mode:0o600})
    const output=spawnSync(process.execPath,[path,op,dir],{encoding:'utf8',timeout:30000})
    assert.equal(output.status,failure?1:0,op+': '+output.stdout+output.stderr)
    assert(!output.stdout.includes(base))
    const result=JSON.parse(output.stdout)
    const names=(await readdir(dir)).sort()
    assert.equal(Boolean(result.error),failure)
    if(failure || op==='challenge') assert.deepEqual(names,['input.json'])
    if(!failure && op==='factory') assert.deepEqual(names,['factory.vp3','input.json','review.html',
        'root','snapshot.vp3t','unit.private'])
    if(!failure && op==='personal') assert.deepEqual(names,['input.json','media.vp3'])
    for(const name of names) assert.equal((await stat(file(name))).mode&0o077,0)
    return {dir,file,get,result}
}

async function release(kind) {
    const audio=Buffer.alloc(960*64)
    for(let i=0;i<audio.length;i+=960) audio.set([255,251,228,0],i)
    const path=join(base,id()),digest=hash(audio)
    await writeFile(path,audio)
    const {result:preview}=await run('prepare',{path,digest})
    const key=id(),draft={title:'Silent rehearsal',artist:'Studio',kind,notes:'Test edition',
        fields:[['Take','Frozen']],photos:[],tracks:Array.from({length:kind==='single'?1:2},
            (_,i)=>({id:id(),source:key,title:'Play '+i,lyrics:'Lyric '+i,notes:''})),
        sources:{[key]:{origin:'unknown',parts:[],credit:'Studio'}}}
    const files={[key]:{path,digest,revision:id(),quality:preview.quality,detail:preview.detail,approved:preview.digest}}
    const build=await run('build',{...party,draft,files,enableDispatch:true})
    const {edition,dispatchDigest}=build.result
    assert.equal(hash(await build.get('dispatch.private')),dispatchDigest)
    const previewCopy=await readAlbum(await openAsBlob(build.file('media.vp3')),{
        root:await build.get('root'),snapshot:await build.get('snapshot.vp3t'),
        backup:await build.get('backup.vp3b'),secret:(await build.get('secret')).toString()})
    assert.equal(previewCopy.info.status,'usable')
    // No follow-up step may need the original, artist test owner, preview
    // wrapper, source catalog or its local position.
    await rm(path)
    for(const name of ['backup.vp3b','secret','media.vp3','review.html','input.json']) await rm(build.file(name))
    return {input:{...party,edition,dispatchDigest,dispatch:build.file('dispatch.private')},previewCopy}
}

async function checkUnit({input,previewCopy},guest,otherGuest,fileIds) {
    const unit=id()
    const stock=await run('factory',{...input,unit,fileIds})
    const {result}=stock
    if(fileIds) assert.deepEqual([result.rootId,...result.children],fileIds)
    assert.equal(result.unit,unit)
    assert.equal(result.edition,input.edition)
    assert.equal(result.children.length,previewCopy.content.children.length)
    assert.equal(new Set([unit,result.rootId,...result.children]).size,2+result.children.length)
    const contents=await stock.get('factory.vp3')
    assert.equal(result.digest,hash(contents))
    assert.equal(result.bytes,contents.length)
    assert.equal(result.unitDigest,hash(await stock.get('unit.private')))
    const issue={...party,edition:input.edition,unit,recipient:guest.recipient,version:1,
        factory:stock.file('factory.vp3'),private:stock.file('unit.private'),unitDigest:result.unitDigest}
    const delivery=await run('personal',issue)
    const copy=await delivery.get('media.vp3')
    assert.deepEqual(copy.subarray(0,contents.length),contents)
    assert.equal(copy.length,contents.length+ENVELOPE)
    assert.equal(delivery.result.digest,hash(copy))
    assert.equal(delivery.result.bytes,copy.length)
    const {backup,secret}=guest
    const trust={root:await stock.get('root'),snapshot:await stock.get('snapshot.vp3t')}
    const review=await stock.get('review.html')
    for(const secretData of [secret,Buffer.from(backup),guest.listener,guest.recipient,base,issue.unitDigest]) {
        assert(!contents.includes(secretData) && !copy.includes(secretData) && !review.includes(secretData))
    }
    for(const reader of [readAlbum,other.readAlbum]) {
        const factory=new Blob([contents]),personal=new Blob([copy])
        assert.equal((await reader(factory,{...trust,backup,secret})).info.status,'claim_needed')
        assert.equal((await reader(personal,{...trust,...otherGuest})).info.status,'locked')
        assert.equal((await reader(personal,trust)).info.status,'locked')
        const album=await reader(personal,{...trust,backup,secret})
        assert.equal(album.info.status,'usable')
        assert.equal(album.info.unit,unit)
        assert.deepEqual(album.info.order,previewCopy.info.order)
        assert.deepEqual(album.info.digests,previewCopy.info.digests)
        assert.deepEqual(album.content.edition,previewCopy.content.edition)
        assert.deepEqual(album.content.facts,previewCopy.content.facts)
        for(const [i,child] of album.content.children.entries()) {
            assert.equal(hex(child[1]),result.children[i])
            assert.equal(hex(child[2]),result.rootId)
            assert.equal(hex(child[3]),unit)
            assert.notEqual(hex(child[1]),hex(previewCopy.content.children[i][1]))
        }
    }
    return {issue,result,delivery}
}

try {
    const guest=await createGuest(),otherGuest=await createGuest()
    const {backup,secret,recipient}=guest
    const restored=await recoverGuest(new Blob([backup]),secret)
    assert.deepEqual(restored,guest)
    await assert.rejects(()=>recoverGuest(backup,otherGuest.secret))
    await assert.rejects(()=>recoverGuest(backup.slice(1),secret))
    const request={...party,recipient,unit:id()}
    const {challenge,expected}=(await run('challenge',request)).result
    assert.equal(await answerGuest(guest,challenge),expected)
    assert.equal(await answerGuest(restored,challenge),expected)
    assert.notEqual((await run('challenge',request)).result.expected,expected)
    await assert.rejects(()=>answerGuest(otherGuest,challenge))
    for(const patch of [{unit:id()},{recipient:otherGuest.recipient},{ephemeral:hash('test')},
        {ciphertext:'f'.repeat(96)}]) await assert.rejects(()=>answerGuest(guest,{...challenge,...patch}))
    await fault('challenge',{...request,environment:'live'})
    await fault('challenge',{...request,recipient:'0'.repeat(64)})
    console.log('PASS client-held key recovery, one-use proof, profile and unit binding, tamper rejection')

    const album=await release('album'),single=await release('single')
    const first=await checkUnit(album,guest,otherGuest,[id(),id(),id()]),second=await checkUnit(album,otherGuest,guest)
    await checkUnit(single,guest,otherGuest,[id()])
    assert.notEqual(first.result.digest,second.result.digest)
    assert.equal(new Set([first.result.rootId,second.result.rootId,...first.result.children,...second.result.children]).size,6)
    console.log('PASS both readers, sealed single and repeated-track album, exact frozen declarations, owner separation and delisting')

    const factory={...album.input,unit:id()},job=first.issue
    const duplicate=id()
    for(const fileIds of [null,[id()],[id(),duplicate,duplicate],[id(),id(),factory.unit],
        [id(),id(),'0'.repeat(32)],[id(),id(),'B'.repeat(32)]]) await fault('factory',{...factory,fileIds})
    console.log('PASS reserved root and child IDs, 6 invalid File ID inventories rejected')
    for(const patch of [{environment:'live'},{unit:'0'.repeat(32)},{edition:single.input.edition},
        {dispatchDigest:single.input.dispatchDigest},{dispatch:job.factory},{dispatch:job.private}])
        await fault('factory',{...factory,...patch})
    for(const patch of [{environment:'live'},{edition:single.input.edition},{unit:second.issue.unit},
        {recipient:'0'.repeat(64)},{unitDigest:second.issue.unitDigest},{private:second.issue.private},
        {factory:second.issue.factory},{factory:first.delivery.file('media.vp3')},{version:2}])
        await fault('personal',{...job,...patch})
    const link=join(base,'alias')
    await symlink(job.factory,link)
    await fault('personal',{...job,factory:link})
    const broken=await readFile(job.factory)
    broken[broken.length-1]^=1
    await writeFile(job.factory,broken)
    await fault('personal',job)
    console.log('PASS 17 rejected issuance jobs including live mode, mismatched reservations, altered bytes and wrong factory')
} finally { await rm(base,{recursive:true,force:true}) }
