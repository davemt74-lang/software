// VP3M reader. Sources are immutable Blob snapshots or pinned HTTP ranges.
// Playback accepts only individually authenticated blocks. Full verification
// separately checks the complete inventory, factory and rendition digests.
import {ascii, big, BLOCK, bytes, decode, encode, ENVELOPE, equal, geometry, hex, join, list,
    requireValid as check} from './wire.mjs'
import {installedTrust,digest} from './trust.mjs'
import {openGCM,unlock} from './owner.mjs'
import {validateIndex,validateCues,validateFact} from './schema.mjs'
import {streamHash} from './stream-hash.mjs'
import * as media from './media.mjs'

export async function headerOf(file) {
    check(file instanceof Blob || (file?.kind==='vp3m-immutable-ranges' && Object.isFrozen(file)))
    check(Number.isSafeInteger(file.size) && file.size>=48 && file.size<=268435456)
    const header=new Uint8Array(await file.slice(0,48).arrayBuffer())
    return {header,...geometry(header,file.size)}
}

async function parse(file,options) {
    const {root,snapshot,retained=null,backup,secret,device=null,hash=streamHash,signal}=options
    const active=()=>check(!signal?.aborted,'range_cancelled')
    active()
    const {header,directory,factory,mediaStart,personal}=await headerOf(file)
    const read=async (offset,length)=>{
        active()
        const data=new Uint8Array(await file.slice(offset,offset+length).arrayBuffer())
        active()
        check(bytes(length,data))
        return data
    }
    check(root && snapshot,'trust_required')
    const trust=await installedTrust(root,snapshot,retained)
    // Historical recovery must not reinstate withdrawn recording statements.
    // An override is accepted only as a signed successor of the core trust.
    const evidenceTrust=options.evidenceSnapshot ?
        await installedTrust(root,options.evidenceSnapshot,snapshot) : trust
    const signed=await read(48,directory+64)
    const indexBytes=signed.subarray(0,directory),seal=signed.subarray(directory)
    await trust.seal(header,indexBytes,seal)
    check(personal,'claim_needed')
    const sealed=join(header,indexBytes,seal),binding=await digest(sealed)
    const license=await unlock(await read(factory,ENVELOPE),backup,secret,header,binding,trust,device)
    const clear=await openGCM(license.key,big(0,12),join(ascii('VP3/1/index'),header),indexBytes)
    let index
    try { index=decode(clear) } finally { clear.fill(0) }
    check(list(7,index) && equal(index[1],license.unit) && equal(index[2],license.root))
    if (file.kind==='vp3m-immutable-ranges') check(file.unit===hex(index[1]),'range_changed')
    const record=index[4]
    check(list(4,record) && list(11,record[2]) && equal(record[2][2],license.edition))
    await trust.record(record,'edition',record[2][1])
    check(equal(license.editionHash,await digest(encode(record))))
    const {assets,storage,tracks}=validateIndex(index,factory,mediaStart)
    // Only describe an authenticated VP3M 1.0 inventory. Unknown required
    // codecs or tabs stop at validateIndex. A profile never authorizes playback
    // by itself, nor does it attest to bytes not yet read from a provisional file.
    const audio=assets.filter(row=>row[1]==='mp3').map(row=>row[4])
    const values=i=>[...new Set(audio.map(detail=>detail[i]))].sort((a,b)=>a-b)
    const profile={format:'VP3M 1.0',audio:'MPEG-1 Layer III',rates:values(0),channels:values(1)}
    let seq=1, cursor=mediaStart
    const order=tracks.map(row=>hex(row[0]))
    const sound=new Map(tracks.map(t=>[hex(t[0]),hex(t[7])]))
    const locations=new Map(), damaged=new Set()
    let closed=false, verification
    for (let i=0;i<storage.length;i++) {
        const [assetId,method,stored,hashes]=storage[i]
        const blocks=hashes.map((expected,j)=>{
            const length=Math.min(BLOCK,stored-j*BLOCK)
            const offset=cursor
            cursor+=length+16
            return {offset,length,expected,number:seq++}
        })
        locations.set(hex(assetId),{blocks,asset:assets[i],method,stored})
    }
    check(cursor===factory)
    function available(name) {
        active()
        check(!closed && locations.has(name) && !damaged.has(name),'incomplete')
    }
    async function block(name,b,whole=null) {
        if (!whole) available(name)
        const data=await read(b.offset,b.length+16)
        if (whole) whole.update(data)
        try {
            const aad=join(ascii('VP3/1/block'),binding,big(b.number,4),big(b.length,4))
            const raw=await openGCM(license.key,big(b.number,12),aad,data)
            check(equal(await digest(raw),b.expected))
            if (!whole) available(name)
            return raw
        } catch {
            active()
            damaged.add(name)
            throw new Error('incomplete')
        }
    }

    // A tab may be opened before the background walk reaches it. Apply the
    // same digest, structure, cue and evidence checks on both paths.
    async function tabData(asset,method,buffer) {
        const [aid,type,size,expected]=asset
        const raw=method===1 ? await media.inflate(buffer,size) : buffer
        check(raw.length===size && equal(await digest(raw),expected),'incomplete')
        if (type==='cues') return validateCues(decode(raw,1048576),index,aid)
        if (type==='fact') {
            const w=decode(raw,65536)
            check(list(4,w))
            try {
                const fact=await evidenceTrust.record(w,'fact',w[2]?.[2])
                return validateFact(fact,index,aid)
            } catch { return null }
        }
        await media.validateMedia(asset,raw)
        return raw
    }
    async function readTab(name) {
        available(name)
        const {asset,blocks,stored,method}=locations.get(name)
        check(['text','png','jpeg','cues'].includes(asset[1]))
        const data=new Uint8Array(stored)
        let p=0
        for(const b of blocks) {
            const raw=await block(name,b)
            data.set(raw,p)
            p+=raw.length
            raw.fill(0)
        }
        try {
            const out=await tabData(asset,method,data)
            available(name)
            if(asset[1]==='text') return new TextDecoder('utf-8',{fatal:true,ignoreBOM:true}).decode(out)
            if(asset[1]==='cues') return out
            return new Blob([out],{type:'image/'+asset[1]})
        } catch (err) {
            damaged.add(name)
            throw err
        }
    }
    function track(occurrence) {
        const asset=sound.get(occurrence)
        check(asset,'incomplete')
        const [,,bytes,,detail]=locations.get(asset).asset
        const [rate,channels,frames,head,tail]=detail
        const samples=frames*1152-head-tail
        return {asset,bytes,rate,channels,samples,duration:samples/rate,detail:structuredClone(detail)}
    }
    // Byte positions are relative to this occurrence's signed listening
    // rendition. Authenticate every containing block, including partial edges.
    async function audioRange(occurrence,start,end) {
        const name=sound.get(occurrence)
        available(name)
        const {asset,blocks}=locations.get(name)
        check(Number.isSafeInteger(start) && Number.isSafeInteger(end) &&
            start>=0 && end>start && end<=asset[2] && end-start<=8*BLOCK,'capacity')
        const out=new Uint8Array(end-start)
        let p=0
        for(let i=Math.floor(start/BLOCK);i*BLOCK<end;i++) {
            const raw=await block(name,blocks[i])
            const piece=raw.subarray(Math.max(0,start-i*BLOCK),end-i*BLOCK)
            out.set(piece,p)
            p+=piece.length
            raw.fill(0)
        }
        available(name)
        check(p===out.length,'incomplete')
        return out
    }
    async function* audioFrom(occurrence,sample=0) {
        const name=sound.get(occurrence)
        available(name)
        const {blocks,asset}=locations.get(name)
        const [rate,channels,frames,head,tail,seeks]=asset[4]
        const {frame,offset,discard}=media.seekPlan(asset[4],sample)
        // A seek starts at a signed independent MPEG frame. Rebase the
        // remaining seek entries so a new rolling verifier checks the exact
        // suffix, even before the complete rendition has been verified.
        const suffix=frame ? [rate,channels,frames-frame,0,tail,
            seeks.filter(([f])=>f>=frame).map(([f,p])=>[f-frame,p-offset])] : asset[4]
        const parser=media.mp3Verifier([asset[0],'mp3',asset[2]-offset,asset[3],suffix])
        const samples=frames*1152-head-tail-sample
        const first=Math.floor(offset/BLOCK)
        for(let i=first;i<blocks.length;i++) {
            const raw=await block(name,blocks[i])
            const data=i===first ? raw.subarray(offset%BLOCK) : raw
            try {
                parser.push(data)
                if (i===blocks.length-1) parser.finish()
            } catch {
                damaged.add(name)
                raw.fill(0)
                throw new Error('incomplete')
            }
            available(name)
            yield {data,samples,discard:i===first?discard:0,trimEnd:i===blocks.length-1?tail:0}
        }
    }

    function view(status,digests={},cues={},facts=[],evidenceUnavailable=[]) {
        active()
        const info={status,profile:structuredClone(profile),unit:hex(index[1]),order:order.slice(),damaged:[...damaged],
            digests,cues,evidenceUnavailable,rights:3,generation:trust.generation}
        const content={edition:record[2],children:index[3],
            facts:facts.filter(f=>Object.hasOwn(digests,hex(f[6])))}
        const result={info,content:structuredClone(content),track,audioFrom,audioRange,readTab}
        if (status==='usable' && license.local) result.local=license.local
        return result
    }
    async function walk() {
        const factoryDigest=hash(factory)
        factoryDigest.update(sealed)
        const digests={}, cues={}, facts=[], evidenceUnavailable=[]
        let localized=false
        for (const [name,{asset,blocks,method,stored}] of locations) {
            const [,type,size,expected]=asset
            const audio=type==='mp3', parser=audio?media.mp3Verifier(asset):null
            const hasher=audio?hash(size):null, buffer=audio?null:new Uint8Array(stored)
            let at=0
            for (const b of blocks) {
                let piece
                try { piece=await block(name,b,factoryDigest) }
                catch (e) {
                    if (e.message!=='incomplete') throw e
                    localized=true
                    continue
                }
                if (!damaged.has(name)) {
                    if (audio) {
                        hasher.update(piece)
                        try { parser.push(piece) } catch { damaged.add(name) }
                    } else { buffer.set(piece,at); at+=piece.length }
                }
                piece.fill(0)
            }
            if (damaged.has(name)) continue
            try {
                if (audio) {
                    parser.finish()
                    check(equal(await hasher.digest(),expected))
                } else {
                    const data=await tabData(asset,method,buffer)
                    if (type==='cues') cues[name]=data
                    if (type==='fact') {
                        if (data) facts.push(data)
                        else evidenceUnavailable.push(name)
                    }
                }
                digests[name]=hex(expected)
            } catch (err) {
                if (err.message==='unsupported' || err.message==='capacity') throw err
                damaged.add(name)
            }
        }
        check(equal(await factoryDigest.digest(),license.factoryHash) || localized)
        for (const name of damaged) {
            delete digests[name]
            delete cues[name]
        }
        return view(damaged.size?'incomplete':'usable',digests,cues,facts,evidenceUnavailable)
    }
    // Keep the fast-open result provisional. The full result alone can
    // supply signed findings and a durable device grant. Existing playback
    // handles observe any damage identified by a concurrent complete walk.
    function verify() {
        verification??=walk().catch(error=>{
            closed=true
            return failure(error)
        })
        return verification
    }
    return {...view('provisional'),verify}
}

function failure(error) {
    const reason=error.name==='NotSupportedError'?'unsupported':error.message
    const known=['capacity','unsupported','trust_required','claim_needed','locked',
        'trust_conflict','trust_history','trust_rollback',
        'range_changed','range_unavailable','range_expired','range_cancelled']
    return {info:{status:known.includes(reason)?reason:'invalid'}}
}

export async function openAlbum(file,options={}) {
    try { return await parse(file,options) }
    catch (error) { return failure(error) }
}

export async function readAlbum(file,options={}) {
    const opened=await openAlbum(file,options)
    return opened.verify ? opened.verify() : opened
}
