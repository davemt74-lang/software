// Local test issuer. The host owns the order and the transaction lock.
// Never rerun an already committed assignment. Resume the retained media.vp3.
import {randomBytes} from 'node:crypto'
import {openAsBlob} from 'node:fs'
import {link,lstat,mkdtemp,readFile,rm,unlink,writeFile} from 'node:fs/promises'
import {isAbsolute,join} from 'node:path'
import {readAlbum} from '../../assets/vp3m/reader.mjs'
import {licenseContext} from '../../assets/vp3m/owner.mjs'
import {encode,hex,id,requireValid as check} from '../../assets/vp3m/wire.mjs'
import {packReservedUnit,deliverReservedUnit} from './pack.mjs'
import {openDispatch,openReservation} from './dispatch-vault.mjs'
import {writeReview} from './edition-review.mjs'

const messages={
    test_only:'Only private test distribution is available.',
    invalid_job:'Check the private test job and its references.',
    vault_changed:'The sealed test inventory changed. Restore its original private copy.',
    edition_changed:'The frozen edition and reservation must match.',
    changed_factory:'Restore the original verified factory file.',
    invalid_recipient:'Choose a supported private listener profile.',
    unavailable:'The private file is missing or unavailable.'
}

function identifier(value) {
    check(typeof value==='string' && /^[0-9a-f]{32}$/.test(value))
    const bytes=Buffer.from(value,'hex')
    check(id(bytes))
    return bytes
}
function recipient(value) {
    check(typeof value==='string' && /^[0-9a-f]{64}$/.test(value),'invalid_recipient')
    const bytes=Buffer.from(value,'hex')
    check(bytes.some(Boolean),'invalid_recipient')
    return bytes
}

async function challenge(job) {
    // The clear one-time value stays with the host. Only the encrypted
    // challenge crosses the HTTP boundary. No client secret or backup enters.
    const pk=recipient(job.recipient)
    const context=encode(['VP3/test/guest-claim/v1',identifier(job.unit),pk])
    const pair=await crypto.subtle.generateKey('X25519',false,['deriveBits'])
    const enc=new Uint8Array(await crypto.subtle.exportKey('raw',pair.publicKey))
    const token=randomBytes(32)
    try {
        const [key,iv]=await licenseContext(pair.privateKey,pk,enc,context,true)
        const encrypted=await crypto.subtle.encrypt({name:'AES-GCM',iv,additionalData:context},key,token)
        return {challenge:{unit:job.unit,recipient:job.recipient,ephemeral:hex(enc),
            ciphertext:hex(new Uint8Array(encrypted))},expected:hex(token)}
    } catch { throw Error('invalid_recipient') }
    finally { token.fill(0) }
}

async function factory(job,directory) {
    const unit=identifier(job.unit)
    identifier(job.edition)
    check(job.fileIds===undefined || (Array.isArray(job.fileIds) && job.fileIds.length<=41))
    const fileIds=job.fileIds?.map(identifier)
    const bundle=await openDispatch(job)
    const name=join(directory,'factory.vp3')
    const {root,snapshot,trust,distribution,edition,sources}=bundle
    let stock
    try {
        stock=await packReservedUnit({environment:job.environment,unit,edition,sources,trust,distribution,fileIds},name)
        const {record,...result}=stock
        const opened=await readAlbum(await openAsBlob(name),{root,snapshot})
        check(opened.info.status==='claim_needed')
        const unitDigest=await bundle.reserve(directory,record)
        for(const [file,bytes] of [['root',root],['snapshot.vp3t',snapshot]])
            await writeFile(join(directory,file),bytes,{flag:'wx',mode:0o600})
        await writeReview(directory,job.edition)
        return {edition:job.edition,unit:job.unit,...result,unitDigest}
    } finally {
        stock?.record.fill(0)
        bundle.dispose()
    }
}

async function personal(job,directory,operation) {
    const unit=identifier(job.unit),edition=identifier(job.edition),pk=recipient(job.recipient)
    // Neither a retry nor a first-version job can request a replacement.
    if(operation==='replace') {
        check(Number.isSafeInteger(job.version) && job.version>1 && /^[0-9a-f]{64}$/.test(job.previous))
    } else if(operation==='assign-current') {
        check(Number.isSafeInteger(job.version) && job.version>1 && job.previous===undefined)
    } else check(job.version===1 && job.previous===undefined)
    check(isAbsolute(job.factory) && (await lstat(job.factory)).isFile())
    const {record,purchase,trust}=await openReservation(job)
    try {
        const result=await deliverReservedUnit({environment:job.environment,unit,edition,record,purchase,trust,
            recipient:pk,version:job.version,issued:Math.floor(Date.now()/1000)},
            job.factory,join(directory,'media.vp3'))
        return {edition:job.edition,unit:job.unit,...result}
    } finally { record.fill(0) }
}

async function main() {
    const [op,directory]=process.argv.slice(2)
    check(['factory','personal','challenge','replace','assign-current'].includes(op) && isAbsolute(directory) &&
        (await lstat(directory)).isDirectory())
    const input=join(directory,'input.json')
    const info=await lstat(input)
    check(info.isFile() && info.size<=65536)
    const job=JSON.parse(await readFile(input,'utf8'))
    check(job.environment==='test','test_only')
    if(op==='challenge') return challenge(job)
    const stage=await mkdtemp(join(directory,'.issuing-'))
    const promoted=[]
    try {
        const result=op==='factory'?await factory(job,stage):await personal(job,stage,op)
        for(const file of op==='factory'?['unit.private','root','snapshot.vp3t','review.html','factory.vp3']:['media.vp3']) {
            const destination=join(directory,file)
            await link(join(stage,file),destination)
            promoted.push(destination)
        }
        return result
    } catch(e) {
        for(const path of promoted) await unlink(path)
        throw e
    } finally { await rm(stage,{recursive:true,force:true}) }
}

process.umask(0o077)
try { console.log(JSON.stringify(await main())) }
catch(e) {
    const error=Object.hasOwn(messages,e.message)?e.message:
        ['ENOENT','EACCES','ENOSPC'].includes(e.code)?'unavailable':'invalid_job'
    console.log(JSON.stringify({error,message:messages[error]}))
    process.exitCode=1
}
