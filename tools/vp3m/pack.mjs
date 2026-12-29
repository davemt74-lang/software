// Offline VP3 packaging tool. No HTTP entry point, database or retail keys.
// Accept only an issuer-reserved test unit, an approved inventory and exact
// asset Blobs. Write to a private staging directory outside the document root.
import {randomBytes,createHash} from 'node:crypto'
import {open,unlink,link} from 'node:fs/promises'
import {openAsBlob} from 'node:fs'
import {deflateSync} from 'node:zlib'
import {ascii,big,BLOCK,bytes,decode,encode,ENVELOPE,equal,geometry,hex,id,join,LICENSE,list,MAGIC,
    MAX,requireValid as check,uint} from '../../assets/vp3m/wire.mjs'
import {digest} from '../../assets/vp3m/trust.mjs'
import {licenseContext} from '../../assets/vp3m/owner.mjs'
import {validateIndex,validateFact,validateCues} from '../../assets/vp3m/schema.mjs'
import {validateMedia,mp3Verifier} from '../../assets/vp3m/media.mjs'

const sha=()=>createHash('sha256')
const uuid=()=>new Uint8Array(randomBytes(16))
const seal=async(key,iv,additionalData,plain)=>new Uint8Array(
    await crypto.subtle.encrypt({name:'AES-GCM',iv,additionalData},key,plain))
async function* blocks(source) {
    for(let pos=0;pos<source.size;pos+=BLOCK)
        yield new Uint8Array(await source.slice(pos,pos+BLOCK).arrayBuffer())
}

// No replacement of existing bytes, even during a simultaneous retry.
async function stage(target,work) {
    const temp=target+'.'+hex(uuid())+'.part'
    const fd=await open(temp,'wx',0o600)
    let closed=false
    try {
        const answer=await work(async data=>{
            let p=0
            while (p<data.length) {
                const n=(await fd.write(data,p,data.length-p)).bytesWritten
                check(n>0)
                p+=n
            }
        })
        await fd.sync()
        await fd.close()
        closed=true
        await link(temp,target)
        return answer
    } finally {
        if (!closed) await fd.close()
        await unlink(temp)
    }
}

async function measured(asset,source,trust,proofs) {
    const [aid,type,size,expected]=asset
    check(source instanceof Blob && uint(size) && size===source.size && size>0 && size<MAX)
    let method=0
    if (type==='mp3') {
        const parser=mp3Verifier(asset), raw=sha()
        for await (const block of blocks(source)) { parser.push(block); raw.update(block) }
        parser.finish()
        check(equal(expected,raw.digest()))
    } else {
        const max={mp4:24*1048576,png:8388608,jpeg:8388608,text:1048576,cues:1048576,fact:65536}
        check(Object.hasOwn(max,type) && size<=max[type])
        const raw=new Uint8Array(await source.arrayBuffer())
        check(equal(expected,await digest(raw)))
        if (type==='fact') {
            const w=decode(raw,65536)
            trust.maySign(w[1],'evidence',w[2][2])
            proofs.push([validateFact,await trust.record(w,'fact',w[2][2]),aid])
        } else if (type==='cues') proofs.push([validateCues,decode(raw,1048576),aid])
        else await validateMedia(asset,raw)
        if (type==='text'||type==='cues') {
            const z=deflateSync(raw)
            if (z.length<size && z.length*64>=size) { method=1; source=new Blob([z]) }
        }
    }
    const hashes=[]
    for await(const piece of blocks(source)) hashes.push(await digest(piece))
    return {storage:[aid,method,source.size,hashes],source}
}

export async function packFactory(input,target) {
    return testAssignment(target,await assemble(input,target))
}

async function assemble({environment,unit,edition,sources,trust,distribution,extensions=[]},target,fileIds) {
    check(environment==='test' && id(unit) && sources instanceof Map)
    const approved=decode(encode(edition)), manifest=approved[2]
    check(list(11,manifest))
    await trust.record(approved,'edition',manifest[1])
    const [,publisher,editionId,,kind,,tracks,,assets]=manifest
    trust.maySign(approved[1],'publisher',publisher)
    const kid=new Uint8Array(distribution.kid)
    trust.maySign(kid,'distribution')
    check(Array.isArray(assets) && assets.length>0 && assets.length<=1024 && sources.size===assets.length)
    check(Array.isArray(tracks) && tracks.length>=1 && tracks.length<=40)
    const countFiles=kind==='single'?1:1+tracks.length
    const ids=fileIds===undefined ? Array.from({length:countFiles},uuid) : fileIds
    check(list(countFiles,ids) && ids.every(id) && new Set([unit,...ids].map(hex)).size===countFiles+1)
    const frozen=new Map(sources), root=new Uint8Array(ids[0]), u=new Uint8Array(unit)
    const children=kind==='single'?[]:tracks.map((t,i)=>[1,new Uint8Array(ids[i+1]),root,u,t[0],3])
    const parts=[],storage=[],proofs=[]
    let total=0,payload=0,count=0
    for(const asset of assets) {
        check(list(5,asset) && id(asset[0]) && uint(asset[2]) && (total+=asset[2])<=272*1048576)
        const row=await measured(asset,frozen.get(hex(asset[0])),trust,proofs)
        storage.push(row.storage)
        parts.push(row.source)
        count+=row.storage[3].length
        payload+=row.source.size+16*row.storage[3].length
        check(count<=2048 && payload<MAX-ENVELOPE)
    }
    const index=[1,u,root,children,approved,storage,extensions]
    const raw=encode(index), d=raw.length+16, length=112+d+payload
    check(length<=MAX-ENVELOPE)
    validateIndex(index,length,112+d)
    for(const [validate,value,aid] of proofs) validate(value,index,aid)
    const header=join(MAGIC,big(1,1),big(0,3),big(d,4),big(length,8),kid,big(0,8))
    // Every attempt starts with a new key. No partial file is resumed.
    const material=randomBytes(32)
    try {
        const aes=await crypto.subtle.importKey('raw',material,'AES-GCM',false,['encrypt'])
        const encrypted=await seal(aes,big(0,12),join(ascii('VP3/1/index'),header),raw)
        const signature=await distribution.sign(join(ascii('VP3/1/seal'),header,encrypted))
        await trust.seal(header,encrypted,signature)
        const sealed=join(header,encrypted,signature), binding=await digest(sealed)
        const fingerprint=await stage(target,async write=>{
            const full=sha().update(sealed)
            await write(sealed)
            let seq=0
            for (const [i,source] of parts.entries()) {
                let local=0
                for await (const plain of blocks(source)) {
                    check(equal(await digest(plain),storage[i][3][local++]))
                    const aad=join(ascii('VP3/1/block'),binding,big(++seq,4),big(plain.length,4))
                    const data=await seal(aes,big(seq,12),aad,plain)
                    full.update(data)
                    await write(data)
                }
            }
            check(seq===count)
            return full.digest()
        })
        return {u,root,children,editionId,editionHash:await digest(encode(approved)),binding,
            header,fingerprint,material,trust,length}
    } catch (error) { material.fill(0); throw error }
}

// Private test stock only. The dispatch register must retain this record in
// its vault, isolated from both the public download and the physical card.
// No listener or personal license exists at the factory step.
export async function packReservedUnit(input,target) {
    const fixed=await assemble(input,target,input.fileIds)
    const {u,root,editionId,editionHash,binding,header,fingerprint,material,length,children}=fixed
    try {
        const record=encode(['VP3/test/stock/v1',u,root,editionId,editionHash,binding,
            header,fingerprint,material,length])
        return {record,digest:hex(fingerprint),bytes:length,rootId:hex(root),
            children:children.map(child=>hex(child[1]))}
    } finally { material.fill(0) }
}

// Caller verifies the vault digest and locks the unit for this recipient.
// The full file is checked against the sealed factory hash during the copy.
export async function deliverReservedUnit(input,target,destination) {
    const {environment,trust,unit,edition,record}=input
    check(environment==='test' && id(unit) && id(edition))
    const fields=decode(record,1024)
    const [tag,u,root,editionId,editionHash,binding,header,fingerprint,material,length]=fields
    try {
        check(list(10,fields) && tag==='VP3/test/stock/v1' && equal(unit,u) && equal(edition,editionId) &&
            id(root) && [editionHash,binding,fingerprint,material].every(v=>bytes(32,v)))
        const file=await openAsBlob(target)
        const {directory,mediaStart,personal}=geometry(header,file.size)
        check(!personal && file.size===length)
        const seal=new Uint8Array(await file.slice(0,mediaStart).arrayBuffer())
        check(equal(header,seal.subarray(0,48)) && equal(await digest(seal),binding))
        await trust.seal(header,seal.subarray(48,48+directory),seal.subarray(48+directory))
        const output=testAssignment(target,{u,root,editionId,editionHash,binding,
            header,fingerprint,material,trust,length})
        try {
            const digest=await output.savePersonal(destination,input)
            return {digest,bytes:length+ENVELOPE}
        } finally { output.dispose() }
    } finally { if(bytes(32,material)) material.fill(0) }
}

// Test assignment is private to one process. The application may not use
// this as a durable claim register. Retain the original envelope on retries.
function testAssignment(target,fixed) {
    const {material,fingerprint,length}=fixed
    let owner, pending, disposed=false
    return Object.freeze({
        factoryHash:hex(fingerprint),
        async savePersonal(destination,{recipient,version,issued,purchase}) {
            check(!disposed,'disposed')
            check(bytes(32,recipient) && uint(version) && version>0 && uint(issued))
            const identity=hex(recipient)+'/'+version
            if (!pending) {
                owner=identity
                pending=makeEnvelope(fixed,new Uint8Array(recipient),version,issued,purchase)
                    .finally(()=>material.fill(0))
            }
            check(owner===identity,'already_assigned')
            const envelope=await pending
            const factory=await openAsBlob(target)
            check(factory.size===length)
            return stage(destination,async write=>{
                const full=sha(), personal=sha()
                for await (const data of blocks(factory)) {
                    full.update(data)
                    personal.update(data)
                    await write(data)
                }
                check(equal(full.digest(),fingerprint),'changed_factory')
                await write(envelope)
                return personal.update(envelope).digest('hex')
            })
        },
        dispose(){ disposed=true; if (!pending) material.fill(0) }
    })
}
async function makeEnvelope(fixed,pk,version,issued,purchase) {
    const {u,root,editionId,editionHash,binding,header,fingerprint,material,trust}=fixed
    const kid=new Uint8Array(purchase.kid)
    trust.maySign(kid,'purchase')
    const holder=uuid()
    const recipientHash=await digest(encode(['VP3/1/holder',u,holder,version,pk]))
    const record=['license',kid,[1,uuid(),u,root,editionId,editionHash,binding,fingerprint,
        holder,version,recipientHash,3,issued,material]]
    const keys=await crypto.subtle.generateKey('X25519',false,['deriveBits'])
    const enc=new Uint8Array(await crypto.subtle.exportKey('raw',keys.publicKey))
    const [key,iv]=await licenseContext(keys.privateKey,pk,enc,join(ascii('VP3/1/license'),binding),true)
    const message=encode(['VP3/1/record',...record])
    const padded=new Uint8Array(65480)
    try {
        record.push(await purchase.sign(message))
        await trust.record(record,'license')
        const data=encode(record,65476)
        padded.set(big(data.length,4))
        padded.set(data,4)
        data.fill(0)
        return join(LICENSE,enc,await seal(key,iv,join(LICENSE,header),padded))
    } finally { padded.fill(0); message.fill(0) }
}
