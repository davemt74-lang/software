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

// Apply the installed policy independently of the evidence author's wording.
// A signature on a declaration cannot promote a private comparison to identity.
export function eligibleFact(fact,edition) {
    if(fact[15]!=='1.0') return false
    const origin=edition[9].find(r=>equal(r[1],fact[4]) && equal(r[2],fact[5]) && equal(r[3],fact[6]))
    if(!origin) return false
    const parts=origin[6],part=fact[8] && parts.find(p=>equal(p[0],fact[8]) && equal(p[1],fact[9]))
    if(fact[8] && (!part || part[2]!==fact[12])) return false
    if(!part && fact[12]!=='mix') return false
    if(fact[11]==='declared') {
        if(fact[14]==='declaration') return true
        const declaration=/^Artist declaration · (capture|import|sample|synth|generated|mix|unknown)$/.exec(fact[14])
        return Boolean(declaration && (!part || part[3]===declaration[1]))
    }
    if(fact[11]==='captured' && fact[14]!=='Capture log') return false
    if(fact[11]==='matched' && fact[14]!=='Private test render comparison') return false
    if(!fact[10]?.length || !['captured','matched'].includes(fact[11])) return false
    if(fact[11]==='matched' && origin[4]!=='complete') return false
    if(fact[11]==='captured' && !(part?part[3]==='capture':parts.length===1 && parts[0][3]==='capture')) return false
    const selected=new Set(),byId=new Map(parts.map(p=>[hex(p[0]),p]))
    function supported(p) {
        if(!p || p[3]==='unknown' || p[4]!=='documented' || !p[8]?.length) return false
        if(selected.has(p)) return true
        selected.add(p)
        return p[7].every(([name,rev])=>{
            const parent=byId.get(hex(name))
            return parent && equal(parent[1],rev) && supported(parent)
        })
    }
    const inputs=part?[part]:parts
    if(!inputs.every(supported)) return false
    // Coverage must actually reach the output. Earlier or derived layers
    // cannot fill a missing interval for the selected part.
    const covers=rows=>{
        const spans=rows.slice().sort((a,b)=>a[2]-b[2])
        let i=0
        for(const [start,end] of fact[10]) {
            let position=start
            while(i<spans.length && spans[i][2]<=position) {
                position=Math.max(position,spans[i][3])
                if(position>=end) break
                i++
            }
            if(position<end) return false
        }
        return true
    }
    return part ? [...selected].every(p=>covers(p[8])) : covers(inputs.flatMap(p=>p[8]))
}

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
    const profile={format:assets.some(a=>a[1]==='mp4')?'VP3M 1.1':'VP3M 1.0',audio:'MPEG-1 Layer III',rates:values(0),channels:values(1)}
    const issueBytes=index[6].find(([tag])=>tag==='vp3.issue.1')?.[1]
    let issue=null
    if(issueBytes) {
        try {
            const w=decode(issueBytes,4096)
            const body=await evidenceTrust.record(w,'issue')
            check(list(8,body) && body[0]===1 && equal(body[1],license.unit) &&
                equal(body[2],license.edition) && equal(body[3],license.editionHash) &&
                bytes(16,body[4]) && body[4].some(Boolean) && !equal(body[4],body[1]))
            const [,,,,run,number,total,issued]=body
            check([number,total,issued].every(Number.isSafeInteger) && number>=1 && number<=total &&
                total<=100 && issued>=record[2][3])
            issue={run:hex(run),number,total,issued,edition:hex(license.edition)}
        } catch { /* An invalid optional issue never revokes the purchase. */ }
    }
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
                const validated=validateFact(fact,index,aid)
                check(eligibleFact(validated,record[2]))
                return validated
            } catch { return null }
        }
        await media.validateMedia(asset,raw)
        return raw
    }
    async function readTab(name) {
        available(name)
        const {asset,blocks,stored,method}=locations.get(name)
        check(['text','png','jpeg','cues','mp4'].includes(asset[1]))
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
            return new Blob([out],{type:asset[1]==='mp4'?'video/mp4':'image/'+asset[1]})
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
        if (status==='usable') {
            if(license.local) result.local=license.local
            if(issueBytes) {
                info.issue=structuredClone(issue)
                info.issueInvalid=!issue
            }
            // Keep authoritative data separate from mutable display copies.
            // Only public record fields are available through this handle.
            result.recordingContext=()=>{
                active()
                check(!closed && !damaged.size,'incomplete')
                return {edition:structuredClone(record[2]),facts:structuredClone(content.facts),
                    binding:binding.slice(),header:header.slice(),trust:evidenceTrust,
                    issue:structuredClone(issue),version:license.version,recipient:license.recipient.slice()}
            }
        }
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
