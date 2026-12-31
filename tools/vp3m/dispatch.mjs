// Local test issuer. The host owns the order and the transaction lock.
// Never rerun an already committed assignment. Resume the retained media.vp3.
import {createHash,randomBytes} from 'node:crypto'
import {openAsBlob} from 'node:fs'
import {link,lstat,mkdtemp,readFile,rm,unlink,writeFile} from 'node:fs/promises'
import {isAbsolute,join} from 'node:path'
import {readAlbum} from '../../assets/vp3m/reader.mjs'
import {licenseContext} from '../../assets/vp3m/owner.mjs'
import {decode,encode,hex,id,requireValid as check} from '../../assets/vp3m/wire.mjs'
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
        const extensions=[]
        if(job.numbered) {
            const {signIssue}=await import('./updates.mjs')
            const {run,number,total,issued}=job.numbered
            extensions.push(await signIssue({environment:'test',unit,edition,trust,distribution,run,number,total,issued}))
        }
        stock=await packReservedUnit({environment:job.environment,unit,edition,sources,trust,distribution,fileIds,extensions},name)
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

// Each correction stays signed in a private, edition-specific archive.
// Only sealed envelopes for an authenticated owner leave the register.
async function revision(job,directory) {
    const bundle=await openDispatch(job)
    const {distribution,trust,edition,evidence,sources}=bundle
    let record
    try {
        if(job.mode==='count') {
            identifier(job.run)
            const {issued,total,closed}=job
            check([issued,total,closed].every(Number.isSafeInteger) && issued>=0 && issued<=total && total>=1 && total<=100)
            const body=[1,edition[2][2],identifier(job.run),issued,total,closed]
            const data=encode(['VP3/test/run-count/v1',distribution.kid,body])
            const signature=await distribution.sign(data)
            return {statement:Buffer.from(encode([data,signature])).toString('base64'),
                fingerprint:createHash('sha256').update(data).digest('hex')}
        }
        check(evidence && ['list','sign','seal'].includes(job.mode))
        if(job.mode==='list') {
            const rows=[]
            for(const [statement,asset] of edition[2][10]) {
                const source=sources.get(hex(asset))
                check(source && source.size<=1048576)
                const fact=decode(new Uint8Array(await source.arrayBuffer()))
                const verified=await trust.record(fact,'fact',fact[2][2])
                check(hex(verified[1])===hex(statement))
                const track=edition[2][6].find(t=>hex(t[7])===hex(verified[6]))
                const details=edition[2][8].find(a=>hex(a[0])===hex(verified[6]))[4]
                rows.push({statement:hex(statement),role:verified[12],credit:verified[13],
                    track:track[5],rate:details[0],scoped:verified[10]!==null})
            }
            return {rows}
        }
        const reserved=await openReservation(job)
        record=reserved.record
        const fixed=decode(record)
        try { check(hex(fixed[1])===job.unit && hex(fixed[3])===job.edition) }
        finally { fixed[8]?.fill(0) }
        check(Number.isInteger(job.count) && job.count>=0 && job.count<=512)
        const records=[]
        for(let i=0;i<job.count;i++) {
            const bytes=await readFile(join(directory,'history-'+i))
            check(bytes.length>0 && bytes.length<=1048576)
            records.push(bytes)
        }
        const {signCorrection,sealUpdates}=await import('./updates.mjs')
        const common={environment:'test',record,trust,edition,sources,records}
        if (job.mode==='sign') {
            const {statement,action,range,issued,credit}=job
            const signed=await signCorrection({...common,evidence,statement,action,range:range??undefined,issued,credit:credit??undefined})
            await writeFile(join(directory,'signed'),signed,{mode:0o600,flag:'wx'})
            records.push(signed)
        }
        const sealed=await sealUpdates({...common,recipient:recipient(job.recipient)})
        check(sealed.length===records.length)
        for(const [i,bytes] of sealed.entries())
            await writeFile(join(directory,'wrapped-'+i),bytes,{flag:'wx',mode:0o600})
        return {count:sealed.length}
    } finally {
        record?.fill(0)
        bundle.dispose()
    }
}

async function main() {
    const [op,directory]=process.argv.slice(2)
    check(['factory','personal','challenge','replace','assign-current','revision','preflight'].includes(op) && isAbsolute(directory) &&
        (await lstat(directory)).isDirectory())
    const input=join(directory,'input.json')
    const info=await lstat(input)
    check(info.isFile() && info.size<=65536)
    const job=JSON.parse(await readFile(input,'utf8'))
    check(job.environment==='test','test_only')
    if(op==='preflight') {
        const ready=await (await import('./worker-check.mjs')).preflight(job,'dispatch',directory)
        // Read the sealed edition and check its signer, purchase authority,
        // retained bytes and asset layout. Never reserve or issue on a probe.
        const {edition}=await openDispatch(job)
        const profile=edition[2][8].some(asset=>asset[1]==='mp4')?'VP3M 1.1':'VP3M 1.0'
        return {...ready,profile,edition:job.edition,digest:job.dispatchDigest}
    }
    if(op==='challenge') return challenge(job)
    if(op==='revision') return revision(job,directory)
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
