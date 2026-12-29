// Server-only disposable test vault. Neither file is an export. The caller
// pins the file digest separately and owns authorization, storage and locks.
// An edition snapshot contains only the exact approved delivery assets, never
// the original takes, client identities, recording proofs or listener keys.
import {createHash,createPrivateKey,createPublicKey,sign} from 'node:crypto'
import {openAsBlob,createWriteStream} from 'node:fs'
import {lstat,writeFile} from 'node:fs/promises'
import {isAbsolute,join} from 'node:path'
import {pipeline} from 'node:stream/promises'
import {big,decode,encode,hex,list,number,requireValid as check,uint} from '../../assets/vp3m/wire.mjs'
import {installedTrust} from '../../assets/vp3m/trust.mjs'

const sha=()=>createHash('sha256')
const editionTag='VP3/test/dispatch/v1'
const stockTag='VP3/test/reservation/v1'
const MiB=1048576
const options={mode:0o600,flag:'wx'}

function signer(der) {
    const key=createPrivateKey({key:der,type:'pkcs8',format:'der'})
    check(key.asymmetricKeyType==='ed25519')
    const pk=Buffer.from(createPublicKey(key).export({format:'jwk'}).x,'base64url')
    return {kid:sha().update(pk).digest().subarray(0,16),sign:bytes=>sign(null,bytes,key)}
}

async function verifiedFile(file,digest,max) {
    check(isAbsolute(file) && typeof digest==='string' && /^[0-9a-f]{64}$/.test(digest))
    const info=await lstat(file)
    check(info.isFile() && info.size>4 && info.size<=max)
    const blob=await openAsBlob(file),hash=sha()
    for await (const data of blob.stream()) hash.update(data)
    check(hash.digest('hex')===digest,'vault_changed')
    return blob
}

export async function saveDispatch(directory,{environment,root,snapshot,distribution,purchase,edition,sources,evidence}) {
    check(environment==='test')
    const d=distribution.testKey(),p=purchase.testKey(),hash=sha()
    const e=evidence?.testKey()
    const header=encode([editionTag,root,snapshot,d,p,encode(edition),...(e?[e]:[])],6*MiB)
    try {
        const parts=async function* () {
            const length=big(header.length,4)
            hash.update(length).update(header)
            yield length
            yield header
            for(const [key,,size,expected] of edition[2][8]) {
                const blob=sources.get(hex(key))
                check(blob.size===size,'source_changed')
                const asset=sha()
                for await (const data of blob.stream()) {
                    hash.update(data)
                    asset.update(data)
                    yield data
                }
                check(asset.digest('hex')===hex(expected),'source_changed')
            }
        }
        await pipeline(parts(),createWriteStream(join(directory,'dispatch.private'),{flags:'wx',mode:0o600}))
        return hash.digest('hex')
    } finally { header.fill(0); d.fill(0); p.fill(0); e?.fill(0) }
}

export async function openDispatch(job) {
    check(job.environment==='test')
    const blob=await verifiedFile(job.dispatch,job.dispatchDigest,278*MiB+4)
    const length=number(new Uint8Array(await blob.slice(0,4).arrayBuffer()),0,4)
    check(length>0 && length<=6*MiB && length+4<blob.size)
    const bytes=new Uint8Array(await blob.slice(4,4+length).arrayBuffer())
    let d,p,e
    try {
        const fields=decode(bytes,6*MiB)
        check((list(6,fields) || list(7,fields)) && fields[0]===editionTag)
        const [,root,snapshot,distributionKey,purchaseKey,approval]=fields
        d=distributionKey
        p=purchaseKey
        e=fields[6]
        const trust=await installedTrust(root,snapshot),edition=decode(approval)
        const manifest=await trust.record(edition,'edition',edition[2][1])
        check(hex(manifest[2])===job.edition,'edition_changed')
        const distribution=signer(d)
        trust.maySign(distribution.kid,'distribution')
        trust.maySign(signer(p).kid,'purchase')
        const sources=new Map()
        let position=4+length
        for(const [key,,size] of manifest[8]) {
            check(uint(size) && size>0 && position+size<=blob.size)
            sources.set(hex(key),blob.slice(position,position+size))
            position+=size
        }
        check(position===blob.size)
        // packReservedUnit checks every asset against its signed digest.
        return {root,snapshot,trust,distribution,edition,sources,evidence:e?signer(e):null,
            async reserve(directory,record) {
                const contents=encode([stockTag,root,snapshot,p,record])
                try {
                    await writeFile(join(directory,'unit.private'),contents,options)
                    return sha().update(contents).digest('hex')
                } finally { contents.fill(0) }
            },
            dispose(){ p.fill(0) }}
    } catch(e) {
        if (p instanceof Uint8Array) p.fill(0)
        throw e
    } finally {
        if (d instanceof Uint8Array) d.fill(0)
        if (e instanceof Uint8Array) e.fill(0)
        bytes.fill(0)
    }
}

export async function openReservation(job) {
    check(job.environment==='test')
    const blob=await verifiedFile(job.private,job.unitDigest,MiB)
    const bytes=new Uint8Array(await blob.arrayBuffer())
    let fields
    try {
        fields=decode(bytes,MiB)
        check(list(5,fields) && fields[0]===stockTag)
        const [,root,snapshot,der,record]=fields
        const trust=await installedTrust(root,snapshot),purchase=signer(der)
        trust.maySign(purchase.kid,'purchase')
        return {trust,purchase,record}
    } finally {
        bytes.fill(0)
        if (fields?.[3] instanceof Uint8Array) fields[3].fill(0)
    }
}
