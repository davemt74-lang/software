// VP3M reader. Blob inputs are immutable snapshots. Services, URLs and public
// preview settings are deliberately absent. Only verified assets reach a consumer.
import {ascii, big, BLOCK, bytes, decode, encode, ENVELOPE, equal, geometry, hex, join, list,
    requireValid as check} from './wire.mjs'
import {installedTrust,digest} from './trust.mjs'
import {openGCM,unlock} from './owner.mjs'
import {validateIndex,validateCues,validateFact} from './schema.mjs'
import {streamHash} from './stream-hash.mjs'
import * as media from './media.mjs'

export async function headerOf(file) {
    check(file instanceof Blob && file.size>=48 && file.size<=268435456)
    const header=new Uint8Array(await file.slice(0,48).arrayBuffer())
    return {header,...geometry(header,file.size)}
}

async function parse(file,options) {
    const {root,snapshot,retained=null,backup,secret,device=null,hash=streamHash}=options
    const {header,directory,factory,mediaStart,personal}=await headerOf(file)
    const read=async (offset,length)=>{
        const data=new Uint8Array(await file.slice(offset,offset+length).arrayBuffer())
        check(bytes(length,data))
        return data
    }
    check(root && snapshot,'trust_required')
    const trust=await installedTrust(root,snapshot,retained)
    const indexBytes=await read(48,directory),seal=await read(48+directory,64)
    await trust.seal(header,indexBytes,seal)
    check(personal,'claim_needed')
    const sealed=join(header,indexBytes,seal),binding=await digest(sealed)
    const license=await unlock(await read(factory,ENVELOPE),backup,secret,header,binding,trust,device)
    const clear=await openGCM(license.key,big(0,12),join(ascii('VP3/1/index'),header),indexBytes)
    let index
    try { index=decode(clear) } finally { clear.fill(0) }
    check(list(7,index) && equal(index[1],license.unit) && equal(index[2],license.root))
    const record=index[4]
    check(list(4,record) && list(11,record[2]) && equal(record[2][2],license.edition))
    await trust.record(record,'edition',record[2][1])
    check(equal(license.editionHash,await digest(encode(record))))
    const {assets,storage,tracks}=validateIndex(index,factory,mediaStart)
    const factoryDigest=hash(factory)
    factoryDigest.update(sealed)
    let seq=1, cursor=mediaStart, localized=false
    const order=tracks.map(row=>hex(row[0]))
    const locations=new Map(), damaged=[], digests={}, cues={}, facts=[], evidenceUnavailable=[]
    for (let i=0;i<storage.length;i++) {
        const [assetId,,stored,hashes]=storage[i]
        const blocks=hashes.map((expected,j)=>{
            const length=Math.min(BLOCK,stored-j*BLOCK)
            const offset=cursor
            cursor+=length+16
            return {offset,length,expected,number:seq++}
        })
        locations.set(hex(assetId),{blocks,asset:assets[i]})
    }
    check(cursor===factory)
    async function block(b,whole=null) {
        const data=await read(b.offset,b.length+16)
        if (whole) whole.update(data)
        try {
            const aad=join(ascii('VP3/1/block'),binding,big(b.number,4),big(b.length,4))
            const raw=await openGCM(license.key,big(b.number,12),aad,data)
            check(equal(await digest(raw),b.expected))
            return raw
        } catch { throw new Error('incomplete') }
    }
    for (let i=0;i<assets.length;i++) {
        const asset=assets[i], [aid,type,size,expected]=asset, name=hex(aid)
        const [,method,stored]=storage[i]
        const {blocks}=locations.get(name)
        const audio=type==='mp3', parser=audio?media.mp3Verifier(asset):null
        const hasher=audio?hash(size):null, buffer=audio?null:new Uint8Array(stored)
        let broken=false, at=0
        for (const b of blocks) {
            let piece
            try { piece=await block(b,factoryDigest) }
            catch (e) {
                if (e.message!=='incomplete') throw e
                broken=localized=true
                continue
            }
            if (!broken) {
                if (audio) {
                    hasher.update(piece)
                    try { parser.push(piece) } catch { broken=true }
                } else { buffer.set(piece,at); at+=piece.length }
            }
            piece.fill(0)
        }
        if (broken) { damaged.push(name); continue }
        try {
            if (audio) {
                parser.finish()
                check(equal(await hasher.digest(),expected))
            } else {
                const raw=method===1 ? await media.inflate(buffer,size) : buffer
                check(raw.length===size && equal(await digest(raw),expected))
                if (type==='cues') cues[name]=validateCues(decode(raw,1048576),index,aid)
                else if (type==='fact') {
                    const w=decode(raw,65536)
                    check(list(4,w))
                    try {
                        const fact=await trust.record(w,'fact',w[2]?.[2])
                        facts.push(validateFact(fact,index,aid))
                    } catch { evidenceUnavailable.push(name) }
                } else await media.validateMedia(asset,raw)
            }
            digests[name]=hex(expected)
        } catch (err) {
            if (err.message==='unsupported' || err.message==='capacity') throw err
            damaged.push(name)
        }
    }
    check(equal(await factoryDigest.digest(),license.factoryHash) || localized)
    // Consumer gets metadata copies. Neither keys nor mutable verification state
    // are exposed. Read an exact authenticated compressed audio range for a decoder.
    const authorized=new Set(Object.keys(digests))
    const sound=new Map(tracks.map(t=>[hex(t[0]),hex(t[7])]))
    async function* audioFrom(occurrence,sample=0) {
        const name=sound.get(occurrence)
        check(name && authorized.has(name),'incomplete')
        const {blocks,asset}=locations.get(name)
        const plan=media.seekPlan(asset[4],sample)
        // Discard may span several chunks. Stop at the sample count, even
        // when the final block has fewer decoded samples than the end trim.
        const samples=asset[4][2]*1152-asset[4][3]-asset[4][4]-sample
        const first=Math.floor(plan.offset/BLOCK)
        for(let i=first;i<blocks.length;i++) {
            const raw=await block(blocks[i])
            yield {data:i===first?raw.subarray(plan.offset%BLOCK):raw,samples,
                discard:i===first?plan.discard:0, trimEnd:i===blocks.length-1?asset[4][4]:0}
        }
    }
    async function readTab(name) {
        check(authorized.has(name),'incomplete')
        const {asset,blocks}=locations.get(name)
        check(['text','png','jpeg','cues'].includes(asset[1]))
        const [,method,length]=storage[assets.indexOf(asset)]
        const data=new Uint8Array(length)
        let p=0
        for(const b of blocks) {
            const raw=await block(b)
            data.set(raw,p)
            p+=raw.length
        }
        const out=method===1?await media.inflate(data,asset[2]):data
        check(equal(await digest(out),asset[3]),'incomplete')
        if(asset[1]==='text') return new TextDecoder('utf-8',{fatal:true,ignoreBOM:true}).decode(out)
        if(asset[1]==='cues') return decode(out,1048576)
        return new Blob([out],{type:'image/'+asset[1]})
    }
    const info={status:damaged.length?'incomplete':'usable', unit:hex(index[1]), order, damaged,
        digests,cues, evidenceUnavailable, rights:3, generation:trust.generation}
    const content={edition:record[2],children:index[3],facts:facts.filter(f=>authorized.has(hex(f[6])))}
    const result={info,content:structuredClone(content),audioFrom,readTab}
    if (!damaged.length && license.local) result.local=license.local
    return result
}

export async function readAlbum(file,options={}) {
    try { return await parse(file,options) }
    catch (error) {
        const reason=error.name==='NotSupportedError'?'unsupported':error.message
        const known=['capacity','unsupported','trust_required','claim_needed','locked',
            'trust_conflict','trust_history','trust_rollback']
        return {info:{status:known.includes(reason)?reason:'invalid'}}
    }
}
