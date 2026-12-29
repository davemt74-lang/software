// Private test profile. A browser sends only its public recipient key and
// a one-time challenge response. Portable materials never leave this module
// except to the caller for offline safekeeping and the local reader.
import {ascii,BACKUP,bytes,decode,encode,equal,hex,id,join,list,requireValid as check} from './vp3m/wire.mjs'
import {decryptionKey,licenseContext,openGCM} from './vp3m/owner.mjs'

const random=n=>crypto.getRandomValues(new Uint8Array(n))
const b64=buf=>btoa(String.fromCharCode(...buf)).replaceAll('+','-').replaceAll('/','_').replace(/=+$/,'')
function binary(s) {
    check(typeof s==='string' && /^[\w-]{43}$/.test(s))
    const out=Uint8Array.from(atob(s.replaceAll('-','+').replaceAll('_','/')+'='),c=>c.charCodeAt(0))
    check(b64(out)===s)
    return out
}
function parse(value,n) {
    check(typeof value==='string' && value.length===n*2 && /^[a-f0-9]+$/.test(value))
    return Uint8Array.from(value.match(/../g),v=>parseInt(v,16))
}

export async function createGuest(replacement) {
    const listener=replacement?parse(replacement.listener,16):random(16)
    const version=replacement?replacement.version:1
    check(id(listener) && Number.isSafeInteger(version) && version>=(replacement?2:1))
    const pair=await crypto.subtle.generateKey('X25519',true,['deriveBits'])
    const jwk=await crypto.subtle.exportKey('jwk',pair.privateKey)
    const privateBytes=binary(jwk.d),recipient=binary(jwk.x),secret=random(32)
    const owner=encode([1,listener,version,privateBytes,recipient])
    const nonce=random(12),prefix=join(BACKUP,nonce)
    try {
        const key=await crypto.subtle.importKey('raw',secret,'AES-GCM',false,['encrypt'])
        const sealed=await crypto.subtle.encrypt({name:'AES-GCM',iv:nonce,
            additionalData:join(ascii('VP3/1/backup'),prefix)},key,owner)
        return {listener:hex(listener),version,recipient:hex(recipient),secret:b64(secret),
            backup:join(prefix,new Uint8Array(sealed))}
    } finally {
        owner.fill(0)
        privateBytes.fill(0)
        secret.fill(0)
    }
}

async function openProfile(backup,secret,rewrap=false) {
    if (backup instanceof Blob && backup.size<=512) backup=await backup.arrayBuffer()
    if (backup instanceof ArrayBuffer) backup=new Uint8Array(backup)
    check(backup instanceof Uint8Array && backup.length>36 && backup.length<=512 &&
        equal(backup.subarray(0,8),BACKUP))
    const stored=new Uint8Array(backup)
    const material=binary(secret)
    let key,clear,row
    try {
        key=await decryptionKey(material)
        clear=await openGCM(key,stored.subarray(8,20),join(ascii('VP3/1/backup'),stored.subarray(0,20)),
            stored.subarray(20))
        row=decode(clear,512)
        check(list(5,row) && row[0]===1 && id(row[1]) && Number.isSafeInteger(row[2]) && row[2]>0 &&
            bytes(32,row[3]) && bytes(32,row[4]))
        const sk=await crypto.subtle.importKey('jwk',{kty:'OKP',crv:'X25519',d:b64(row[3]),x:b64(row[4])},
            'X25519',false,['deriveBits'])
        const base=await crypto.subtle.importKey('raw',Uint8Array.of(9,...new Uint8Array(31)),'X25519',false,[])
        const pk=new Uint8Array(await crypto.subtle.deriveBits({name:'X25519',public:base},sk,256))
        check(equal(pk,row[4]))
        if (rewrap) {
            // The listener, public key, version and all personal albums stay
            // byte-identical. Only the protection on this backup changes.
            const replacement=random(32),nonce=random(12),prefix=join(BACKUP,nonce)
            try {
                const key=await crypto.subtle.importKey('raw',replacement,'AES-GCM',false,['encrypt'])
                const sealed=await crypto.subtle.encrypt({name:'AES-GCM',iv:nonce,
                    additionalData:join(ascii('VP3/1/backup'),prefix)},key,clear)
                const updated=await recoverGuest(join(prefix,new Uint8Array(sealed)),b64(replacement))
                check(updated.listener===hex(row[1]) && updated.recipient===hex(pk) && updated.version===row[2])
                return updated
            } finally {replacement.fill(0)}
        }
        return {sk,pk,profile:{listener:hex(row[1]),version:row[2],recipient:hex(pk),backup:stored,secret}}
    } finally {
        material.fill(0)
        clear?.fill(0)
        if (bytes(32,row?.[3])) row[3].fill(0)
    }
}

export const rewrapGuest=(backup,secret)=>openProfile(backup,secret,true)

export async function recoverGuest(backup,secret) {
    return (await openProfile(backup,secret)).profile
}

// Reuse the reader's HPKE receiver with a separate application context.
// The public unit and recipient are authenticated by both context and AAD.
export async function answerGuest(guest,challenge) {
    const {sk,pk,profile}=await openProfile(guest.backup,guest.secret)
    check(guest.recipient===profile.recipient && guest.listener===profile.listener &&
        challenge.recipient===profile.recipient)
    const unit=parse(challenge.unit,16)
    check(id(unit))
    const context=encode(['VP3/test/guest-claim/v1',unit,pk])
    const [key,iv]=await licenseContext(sk,pk,parse(challenge.ephemeral,32),context)
    const clear=await openGCM(key,iv,context,parse(challenge.ciphertext,48))
    try { return hex(clear) } finally { clear.fill(0) }
}
