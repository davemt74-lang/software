// Each private review uses an isolated trust root and a single disposable
// owner. No live keys, store reservations, grant endpoints or shared PINs.
import {generateKeyPairSync,randomBytes,sign,createHash} from 'node:crypto'
import {writeFile,unlink} from 'node:fs/promises'
import {openAsBlob} from 'node:fs'
import {join as path} from 'node:path'
import {ascii,encode,equal,hex,join,BACKUP,requireValid as check} from '../../assets/vp3m/wire.mjs'
import {installedTrust} from '../../assets/vp3m/trust.mjs'
import {readAlbum} from '../../assets/vp3m/reader.mjs'
import {approveEdition} from './publish.mjs'
import {packFactory} from './pack.mjs'
import {saveDispatch} from './dispatch-vault.mjs'

const id=()=>randomBytes(16)
const hash=()=>createHash('sha256')
function signer() {
    const {publicKey,privateKey}=generateKeyPairSync('ed25519')
    const pk=Buffer.from(publicKey.export({format:'jwk'}).x,'base64url')
    return {pk,kid:hash().update(pk).digest().subarray(0,16),sign:b=>sign(null,b,privateKey),
        testKey:()=>privateKey.export({type:'pkcs8',format:'der'})}
}
function signed(key,kind,body) {
    const row=[kind,key.kid,body]
    return encode([...row,key.sign(encode(['VP3/1/record',...row]))])
}
async function ownerProfile() {
    const pair=generateKeyPairSync('x25519').privateKey.export({format:'jwk'})
    const recipient=Buffer.from(pair.x,'base64url'),secret=randomBytes(32)
    const owner=encode([1,id(),1,Buffer.from(pair.d,'base64url'),recipient])
    const nonce=randomBytes(12),prefix=join(BACKUP,nonce)
    try {
        const key=await crypto.subtle.importKey('raw',secret,'AES-GCM',false,['encrypt'])
        const encrypted=await crypto.subtle.encrypt({name:'AES-GCM',iv:nonce,
            additionalData:join(ascii('VP3/1/backup'),prefix)},key,owner)
        return {recipient,secret:secret.toString('base64url'),backup:join(prefix,new Uint8Array(encrypted))}
    } finally { owner.fill(0); secret.fill(0) }
}

export async function reviewIssuer(environment,enableDispatch=false) {
    check(environment==='test','test_only')
    const now=Math.floor(Date.now()/1000)
    const identity=signer(),publisher=signer(),distribution=signer(),purchase=signer(),evidence=signer()
    const root=identity.pk, namespace=id(), issuer=id(), editionId=id(),unit=id()
    const entries=[[publisher,'publisher',namespace],[purchase,'purchase',null],
        [distribution,'distribution',null],[evidence,'evidence',issuer]]
        .map(([s,role,ns])=>[s.kid,s.pk,role,ns,'active'])
    const snapshot=signed(identity,'trust',[1,1,now,entries])
    const trust=await installedTrust(root,snapshot)
    return {
        fact(fields) {
            const statement=id()
            const body=[1,statement,issuer,editionId,...fields]
            return {statement,bytes:signed(evidence,'fact',body)}
        },
        async seal(directory,inventory,sources) {
            const manifest=[1,namespace,editionId,now,...inventory]
            const edition=await approveEdition(manifest,publisher,trust)
            const factory=path(directory,'factory.vp3'),media=path(directory,'media.vp3')
            const {recipient,backup,secret}=await ownerProfile()
            const output=await packFactory({environment,unit,edition,sources,trust,distribution},factory)
            let digest
            try {
                digest=await output.savePersonal(media,{recipient,version:1,issued:now,purchase})
            } finally {
                output.dispose()
                await unlink(factory)
            }
            // Reopen from disk through the unmodified store reader. A suppressed
            // fact or a reordered occurrence invalidates the entire candidate.
            const file=await openAsBlob(media)
            const verified=await readAlbum(file,{root,snapshot,backup,secret,hash})
            const {info,content}=verified
            check(info.status==='usable' && info.unit===hex(unit) &&
                equal(encode(content.edition),encode(manifest)) &&
                info.order.every((key,i)=>key===hex(manifest[6][i][0])) &&
                manifest[8].every(([key,,,sum])=>info.digests[hex(key)]===hex(sum)) &&
                content.facts.length===manifest[10].length && !info.evidenceUnavailable.length,'review_failed')
            const full=hash()
            for await (const piece of file.stream()) full.update(piece)
            check(full.digest('hex')===digest,'review_failed')
            for(const [name,data] of Object.entries({root,secret,'snapshot.vp3t':snapshot,'backup.vp3b':backup}))
                await writeFile(path(directory,name),data,{mode:0o600,flag:'wx'})
            const result={edition:hex(editionId),digest,bytes:file.size}
            // Retain the exact approved inventory and delivery bytes in a
            // private test vault only when the publisher requests dispatch.
            // Never retain the publisher key. Dispatch-enabled tests keep an
            // edition-specific evidence signer for that edition's corrections.
            if(enableDispatch===true) result.dispatchDigest=await saveDispatch(directory,
                {environment,root,snapshot,distribution,purchase,edition,sources,evidence})
            return result
        }
    }
}
