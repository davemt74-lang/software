// Offline recovery for personal VP3M files. The trusted reader supplies root.
// Never take a trust anchor, clock or verification code from the album.
import {bytes, decode, equal, list, MAX, requireValid as check, uint} from './wire.mjs'
import {digest, installedTrust, statement} from './trust.mjs'
import {streamHash} from './stream-hash.mjs'
import {openAlbum} from './reader.mjs'

function copy(value,limit) {
    return value instanceof Uint8Array && value.length<=limit ? new Uint8Array(value) : null
}
function inputs({root,snapshot,current=snapshot,retained=null}) {
    check(bytes(32,root),'trust_required')
    const original=copy(snapshot,1048576)
    const latest=current===snapshot ? original : copy(current,1048576)
    const previous=retained===null ? null : copy(retained,1048576)
    check(original && latest && (retained===null || previous),'trust_required')
    return {root:new Uint8Array(root),snapshot:original,current:latest,retained:previous}
}
async function validate({root,snapshot,current,retained}) {
    const latest=await installedTrust(root,current,retained)
    if (!equal(current,snapshot)) {
        await installedTrust(root,current,snapshot)
        // Two different historical snapshots can both be predecessors of a
        // third yet conflict with each other. Validate that edge as well.
        if (retained && !equal(retained,current) && !equal(retained,snapshot)) {
            const earlier=decode(snapshot,1048576)[2][1]<=decode(retained,1048576)[2][1]
            await installedTrust(root,earlier?retained:snapshot,earlier?snapshot:retained)
        }
    }
    return {generation:latest.generation,fingerprint:latest.fingerprint}
}

// Check only. Host persists the accepted bytes separately and atomically,
// retaining the older snapshot with each verified purchase for recovery.
export async function recoveryTrust(options) {
    try { return await validate(inputs(options)) }
    catch (error) { throw new Error(reason(error)) }
}

async function verifyHistory(file,trust,records,signal) {
    const {root,snapshot,current}=trust
    const {incident,proof,witness}=records
    try {
        const latest=decode(current,1048576)[2]
        const policy=await statement(decode(incident,4096),'recovery-incident',root)
        check(list(4,policy) && policy[0]===1 && equal(policy[1],await digest(current)))
        const [,,key,cutoff]=policy
        check(bytes(32,key) && !equal(key,root) && !latest[3].some(row=>equal(row[1],key)))
        check(witness===undefined || equal(key,witness))
        check(uint(cutoff) && cutoff>0 && cutoff<=latest[2])
        const receipt=await statement(decode(proof,4096),'recovery-proof',key)
        check(list(6,receipt) && receipt[0]===1 && equal(receipt[1],await digest(root)) &&
            equal(receipt[2],await digest(snapshot)) && bytes(32,receipt[3]) &&
            receipt[4]===file.size && uint(receipt[5]) &&
            receipt[5]>=decode(snapshot,1048576)[2][2] && receipt[5]<cutoff)
        // The observation covers the complete personal file, including the
        // owner envelope. The album's own dates prove nothing about issuance.
        const hash=streamHash(file.size)
        for (let i=0;i<file.size;i+=1048576) {
            check(!signal?.aborted,'range_cancelled')
            const end=Math.min(file.size,i+1048576)
            const piece=new Uint8Array(await file.slice(i,end).arrayBuffer())
            check(bytes(end-i,piece),'range_changed')
            hash.update(piece)
        }
        check(equal(hash.digest(),receipt[3]))
    } catch (error) {
        if (error.name==='NotSupportedError' || rangeErrors.includes(error.message)) throw error
        throw new Error('history_required')
    }
}

const rangeErrors=['range_changed','range_unavailable','range_cancelled','range_expired']
function reason(error) {
    if (error.name==='NotSupportedError') return 'unsupported'
    const known=['trust_required','trust_rollback','trust_conflict','trust_history',
        'history_required','capacity','unsupported',...rangeErrors]
    return known.includes(error.message) ? error.message : 'invalid'
}

export async function openRecovery(file,options={}) {
    try {
        // Exactly the reader's pinned delivery or hash-checked library
        // adapters. Never accept a URL, callback or mutable byte source.
        check(file instanceof Blob || (file?.kind==='vp3m-immutable-ranges' && Object.isFrozen(file)))
        check(uint(file.size) && file.size<=MAX,'capacity')
        const trust=inputs(options)
        const records={incident:copy(options.incident,4096),proof:copy(options.proof,4096),
            witness:options.witness===undefined?undefined:copy(options.witness,32)}
        const device=options.device ? {...options.device} : null
        const args={root:trust.root,snapshot:trust.current,backup:options.backup,
            secret:options.secret,device,signal:options.signal,hash:options.hash}
        const {generation}=await validate(trust)
        const opened=await openAlbum(file,args)
        const mark=(album,recovery)=>({...album,info:{...album.info,generation,recovery}})
        if (opened.verify) return {...mark(opened,'current'),
            verify:async()=>mark(await opened.verify(),'current')}
        if (opened.info.status!=='trust_required') return opened
        const rows=decode(trust.current,1048576)[2][3]
        if (!rows.some(row=>row[2]!=='evidence' && row[4]==='compromised')) return opened
        check(!equal(trust.current,trust.snapshot),'history_required')
        // A previously sealed local grant can only reopen that player and
        // envelope. Never retry a failed device check with portable secrets.
        const existing=device?.grant!==undefined
        if (!existing) await verifyHistory(file,trust,records,args.signal)
        const historical=await openAlbum(file,{...args,snapshot:trust.snapshot,
            evidenceSnapshot:trust.current})
        if (!historical.verify) return historical
        // No historical playback handle or fresh grant until the full walk.
        const complete=await historical.verify()
        if (complete.info.status!=='usable') return {info:{...complete.info,generation}}
        const mode=existing?'device':'witness'
        return {...mark(historical,mode),verify:async()=>mark(complete,mode)}
    } catch (error) { return {info:{status:reason(error)}} }
}

export async function readRecovery(file,options={}) {
    const opened=await openRecovery(file,options)
    return opened.verify ? opened.verify() : opened
}
