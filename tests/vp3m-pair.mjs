// Disposable keys and silent MPEG frames only. No production provisioning.
import assert from 'node:assert/strict'
import {generateKeyPairSync,randomBytes,sign,createHash} from 'node:crypto'
import {mkdtemp,mkdir,readFile,writeFile,readdir,rm} from 'node:fs/promises'
import {openAsBlob} from 'node:fs'
import {tmpdir} from 'node:os'
import {dirname,join as path,resolve} from 'node:path'
import {pathToFileURL} from 'node:url'
import {crc32,deflateSync} from 'node:zlib'
import {ascii,encode,decode,hex,join,big,BACKUP,ENVELOPE} from '../assets/vp3m/wire.mjs'
import {installedTrust} from '../assets/vp3m/trust.mjs'
import {newDeviceKey} from '../assets/vp3m/owner.mjs'
import {readAlbum} from '../assets/vp3m/reader.mjs'
import {approveEdition} from '../tools/vp3m/publish.mjs'
import {packFactory} from '../tools/vp3m/pack.mjs'

const peer=resolve(process.argv[2])
const other=await import(pathToFileURL(path(peer,'assets/vp3m/reader.mjs')))
const artist=await import(pathToFileURL(path(peer,'tools/vp3m/publish.mjs')))
const demo=process.argv[3]==='--demo'
const limits=process.argv[3]==='--writer-limits'
const temporary=demo || limits || !process.argv[3]
const base=temporary?await mkdtemp(path(tmpdir(),'vp3m-')):resolve(process.argv[3])
if(!temporary) await mkdir(base,{mode:0o700})
const id=()=>randomBytes(16), sha=b=>createHash('sha256').update(b).digest()
function signer() {
    const {publicKey,privateKey}=generateKeyPairSync('ed25519')
    const pk=Buffer.from(publicKey.export({format:'jwk'}).x,'base64url')
    return {pk,kid:sha(pk).subarray(0,16),sign:b=>sign(null,b,privateKey)}
}
function signed(key,kind,body) {
    const row=[kind,key.kid,body]
    return [...row,key.sign(encode(['VP3/1/record',...row]))]
}
async function profile() {
    const pair=generateKeyPairSync('x25519').privateKey.export({format:'jwk'})
    const recipient=Buffer.from(pair.x,'base64url'),secret=randomBytes(32)
    const owner=encode([1,id(),1,Buffer.from(pair.d,'base64url'),recipient])
    const nonce=randomBytes(12),prefix=join(BACKUP,nonce)
    const key=await crypto.subtle.importKey('raw',secret,'AES-GCM',false,['encrypt'])
    const encrypted=await crypto.subtle.encrypt({name:'AES-GCM',iv:nonce,
        additionalData:join(ascii('VP3/1/backup'),prefix)},key,owner)
    return {recipient,secret:secret.toString('base64url'),backup:join(prefix,new Uint8Array(encrypted))}
}
function png() {
    const chunk=(tag,data)=>{
        const b=join(ascii(tag),data)
        return join(big(data.length,4),b,big(crc32(b),4))
    }
    return join(Uint8Array.of(137,80,78,71,13,10,26,10),
        chunk('IHDR',join(big(1,4),big(1,4),Uint8Array.of(8,2,0,0,0))),
        chunk('IDAT',deflateSync(Uint8Array.of(0,82,112,235))),chunk('IEND',new Uint8Array()))
}
const identity=signer(),distribution=signer(),purchase=signer(),evidence=signer()
let previousEnvelope,previousDevice
const root=identity.pk, issuer=id(),owner=await profile(),wrong=await profile()
// The independent R7 size cases exercise the readers. Also make the writer
// account for every byte of an illustrated edition with a signed statement.
async function writerLimit(request,factory,media,options,target) {
    const padding=n=>Array.from({length:8},(_,i)=>['qa.'+i,new Uint8Array(Math.floor((n+i)/8))])
    const trial=await packFactory({...request,unit:id(),extensions:padding(4096)},factory)
    const size=(await openAsBlob(factory)).size+ENVELOPE
    trial.dispose()
    await rm(factory)
    const length=4096+target-size
    assert(length>=8*256 && length<=8*4096)
    const chosen={...request,extensions:padding(length)}
    if(target>256*1048576) {
        await assert.rejects(()=>packFactory(chosen,factory),/invalid_root/)
        assert.deepEqual(await readdir(dirname(factory)),[])
        console.log('PASS writer refused',target,'bytes before staging')
        return
    }
    const output=await packFactory(chosen,factory)
    await output.savePersonal(media,{recipient:owner.recipient,version:1,issued:125,purchase})
    output.dispose()
    const copy=await openAsBlob(media)
    assert.equal(copy.size,target)
    for(const read of [readAlbum,other.readAlbum]) {
        const album=await read(copy,{...options,hash:()=>createHash('sha256')})
        assert.equal(album.info.status,'usable')
        assert.equal(album.content.facts.length,1)
        assert.equal(album.content.edition[9].length,1)
        assert.equal(album.content.children.length,2)
    }
    await rm(media)
    await rm(factory)
    console.log('PASS writer and both readers',target,'bytes with origin, signed statement, photo and two occurrences')
}
async function exercise(brand,publish,n,target=0) {
    const dir=path(base,brand+'-'+n+(target?'-'+target:''))
    await mkdir(dir,{mode:0o700})
    const publisher=signer(),namespace=id()
    const entries=[[publisher,'publisher',namespace],[purchase,'purchase',null],
        [distribution,'distribution',null],[evidence,'evidence',issuer]]
        .map(([s,role,ns])=>[s.kid,s.pk,role,ns,'active'])
    const bundle=(v,rows)=>encode(signed(identity,'trust',[1,v,100,rows]))
    const snapshot=bundle(1,entries),trust=await installedTrust(root,snapshot)
    const device={key:await newDeviceKey(),player:id()}
    const options={root,snapshot,backup:owner.backup,secret:owner.secret}
    const editionId=id(),unit=id(),revision=id(),content=id(),audio=id(),notes=id(),lyrics=id(),cover=id()
    const frames=limits?279470:640, silence=Buffer.alloc(Math.min(frames,1000)*960)
    for(let i=0;i<silence.length;i+=960) silence.set([255,251,228,0],i)
    const caption='Private album notes\n'.repeat(12)
    const timed=[[10,400,'<script>text only</script>'],[400,815,'Second cue']]
    const sources=new Map(),assets=[]
    function add(key,type,raw,detail=null) {
        assets.push([key,type,raw.length,sha(raw),detail])
        sources.set(hex(key),new Blob([raw]))
    }
    if(limits) {
        const seek=Array.from({length:Math.ceil(frames/400)},(_,i)=>[i*400,i*400*960])
        const blocks=[],hash=createHash('sha256'),chunk=new Blob([silence])
        for(let i=0;i<frames;i+=1000) {
            const count=Math.min(frames-i,1000)*960
            blocks.push(chunk.slice(0,count))
            hash.update(silence.subarray(0,count))
        }
        assets.push([audio,'mp3',frames*960,hash.digest(),[48000,2,frames,211,27,seek]])
        sources.set(hex(audio),new Blob(blocks))
    } else add(audio,'mp3',silence,[48000,2,frames,211,27,[[0,0],[300,288000],[600,576000]]])
    add(notes,'text',ascii(caption))
    add(lyrics,'cues',encode(timed))
    add(cover,'png',png(),[1,1,'Blue dot',null])
    const release=[brand+' private fixture','Test credit',null,'2024-02-29','en',0,cover,notes,[['Scope','Private']]]
    const tracks=Array.from({length:n},(_,i)=>[id(),content,revision,1,1+i,'Silent source',null,audio,
        i%2?[['notes','Notes',null,notes]]:[['lyrics','Cues','en',lyrics]]])
    const part=[id(),id(),'mix','unknown','unknown',null,null,[],null,['unknown']]
    const origin=[1,content,revision,audio,'unknown',tracks.map(t=>t[0]),[part]]
    const statement=id(),claim=id()
    add(claim,'fact',encode(signed(evidence,'fact',[1,statement,issuer,editionId,content,revision,
        audio,assets[0][3],null,null,null,'declared','mix','Fixture','declaration','1.0',120,['Timing unknown']])))
    const manifest=[1,namespace,editionId,120,n===1?'single':n===3?'ep':'album',
        release,tracks,[['photos','Cover',null,[cover]]],assets,[origin],[[statement,claim]]]
    await assert.rejects(()=>publish(manifest,purchase,trust))
    const edition=await publish(manifest,publisher,trust)
    const request={environment:'test',unit,edition,sources,trust,distribution,extensions:[['optional',id()]]}
    const factory=path(dir,'factory.vp3'), media=path(dir,'media.vp3')
    if(limits) return writerLimit(request,factory,media,options,target)
    await assert.rejects(()=>packFactory({...request,environment:'live'},factory))
    const changed=new Map(sources)
    changed.set(hex(notes),new Blob([ascii(caption.replace('P','p'))]))
    await assert.rejects(()=>packFactory({...request,sources:changed},factory))
    const output=await packFactory(request,factory)
    const frozen=await readFile(factory)
    assert.equal(hex(sha(frozen)),output.factoryHash)
    assert(!frozen.includes(release[0]) && !frozen.includes(caption) && !frozen.includes(silence.subarray(0,960)))
    const bound={recipient:owner.recipient,version:1,issued:125,purchase}
    const result=await output.savePersonal(media,bound)
    const file=await readFile(media)
    assert.equal(hex(sha(file)),result)
    assert(frozen.equals(file.subarray(0,-ENVELOPE)))
    const retry=path(dir,'retry.vp3')
    assert.equal(await output.savePersonal(retry,bound),result)
    assert(file.equals(await readFile(retry)))
    await assert.rejects(()=>output.savePersonal(media,bound),{code:'EEXIST'})
    await assert.rejects(()=>output.savePersonal(retry,{...bound,recipient:wrong.recipient}),/already_assigned/)
    assert(file.equals(await readFile(media)) && frozen.equals(await readFile(factory)))
    assert(!(await readdir(dir)).some(p=>p.endsWith('.part')))
    output.dispose()
    const retired=bundle(2,entries.map(v=>[...v.slice(0,4),'retired']))
    const retiredTrust=await installedTrust(root,retired,snapshot)
    await assert.rejects(()=>publish(manifest,publisher,retiredTrust))
    await assert.rejects(()=>installedTrust(root,snapshot,retired),/trust_rollback/)
    await assert.rejects(()=>installedTrust(root,bundle(2,entries),retired),/trust_conflict/)
    await assert.rejects(()=>installedTrust(root,bundle(3,entries.slice(1)),retired),/trust_history/)
    const incident=bundle(3,entries.map(v=>[...v.slice(0,4),v[2]==='evidence'?'compromised':'retired']))
    for(const read of [readAlbum,other.readAlbum]) {
        const good=new Blob([file])
        const opened=await read(good,{...options,device})
        assert(opened.local)
        const saved={...device,...opened.local}
        const replay=async fields=>(await read(good,{root,snapshot,device:{...saved,...fields}})).info.status
        assert.equal(await replay({}),'usable')
        if (previousEnvelope) {
            const swapped=new Blob([frozen,previousEnvelope])
            assert.equal((await read(swapped,options)).info.status,'locked')
            assert.equal((await read(good,{root,snapshot,device:previousDevice})).info.status,'locked')
        }
        if (read===other.readAlbum) previousDevice=saved
        for(const changed of [{key:await newDeviceKey()},{player:id()},{listener:id()},{version:2}])
            assert.equal(await replay(changed),'locked')
        assert.equal((await read(good,{...options,secret:'0'.repeat(64)})).info.status,'locked')
        assert.equal(opened.info.status,'usable')
        assert.equal(opened.info.unit,hex(unit))
        assert.deepEqual(opened.info.profile,{
            format:'VP3M 1.0',audio:'MPEG-1 Layer III',rates:[48000],channels:[2]
        })
        assert.deepEqual(opened.info.order,tracks.map(t=>hex(t[0])))
        assert.equal(opened.content.children.length,n===1?0:n)
        assert.equal(opened.content.facts.length,1)
        assert.equal(await opened.readTab(hex(notes)),caption)
        assert.deepEqual(await opened.readTab(hex(lyrics)),timed)
        assert.deepEqual(new Uint8Array(await (await opened.readTab(hex(cover))).arrayBuffer()),png())
        await assert.rejects(()=>opened.readTab(hex(audio)))
        const first=await opened.audioFrom(opened.info.order[0],360000).next()
        assert.equal(first.value.samples,frames*1152-211-27-360000)
        assert.equal(first.value.discard,360211-300*1152)
        assert.equal(first.value.data[0],255)
        assert.equal((await read(new Blob([frozen]),options)).info.status,'claim_needed')
        assert.equal((await read(good,{...options,...wrong})).info.status,'locked')
        assert.equal((await read(good,{...options,snapshot:retired,retained:snapshot})).info.status,'usable')
        const suppressed=await read(good,{...options,snapshot:incident,retained:retired})
        assert.equal(suppressed.info.status,'usable')
        assert.equal(suppressed.content.facts.length,0)
        const bad=Buffer.from(file)
        bad[frozen.length-17]^=1
        const broken=await read(new Blob([bad]),options)
        assert.equal(broken.info.status,'incomplete')
        assert.deepEqual(broken.info.damaged,[hex(claim)])
        assert.equal(broken.content.facts.length,0)
    }
    previousEnvelope=file.subarray(-ENVELOPE)
    for(const [name,data] of Object.entries({root,secret:owner.secret,'snapshot.vp3t':snapshot,'backup.vp3b':owner.backup}))
        await writeFile(path(dir,name),data,{mode:0o600,flag:'wx'})
    console.log('PASS',brand,n,'occurrences, packaging, both readers, retry, separation, historical trust, damaged evidence')
}
try {
    if(limits) {
        const maximum=256*1048576
        await exercise('vp3',approveEdition,2,maximum-1)
        await exercise('stoneward',artist.approveEdition,2,maximum)
        await exercise('vp3',approveEdition,2,maximum+1)
    } else for (const [brand,approve] of [['vp3',approveEdition],['stoneward',artist.approveEdition]])
        for (const n of [1,2,3,40]) await exercise(brand,approve,n)
    if (demo) {
        const {archive}=await import('./vp3m-archive.mjs')
        await archive(base,peer,resolve(process.argv[4]))
    }
    for(const bad of [[24,0],[25,0,255],[27,0,32,0,0,0,0,0,0],[255],[159,255],[161,0,0],[97,255],[0,0]]) {
        assert.throws(()=>decode(Uint8Array.from(bad)))
    }
} finally { if(temporary) await rm(base,{recursive:true,force:true}) }
