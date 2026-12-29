// Single-shot RFC 9180 base-mode receiver. WebCrypto does the X25519,
// HMAC-SHA256 and AES-GCM operations. No service credentials or clock.
import {ascii, BACKUP, big, bytes, decode, encode, equal, id, join, LICENSE,
    list, number, requireValid as check, uint} from './wire.mjs'
import {digest} from './trust.mjs'
const subtle=crypto.subtle
const raw=async promise=>new Uint8Array(await promise)
const b64=buf=>btoa(String.fromCharCode(...buf)).replaceAll('+','-').replaceAll('/','_').replace(/=+$/,'')
export const decryptionKey=key=>subtle.importKey('raw',key,'AES-GCM',false,['decrypt'])
export const openGCM=(key,iv,additionalData,data)=>raw(subtle.decrypt({name:'AES-GCM',iv,additionalData},key,data))
const kem=ascii('KEM\0 '), suite=ascii('HPKE\0 \0\x01\0\x02'), label=ascii('HPKE-v1')
const empty=new Uint8Array()
async function mac(secret,...parts) {
    const key=await subtle.importKey('raw',secret.length?secret:new Uint8Array(32),
        {name:'HMAC',hash:'SHA-256'},false,['sign'])
    return raw(subtle.sign('HMAC',key,join(...parts)))
}
const extract=(suite,salt,tag,ikm)=>mac(salt,label,suite,ascii(tag),ikm)
// Every requested HKDF output in this suite fits a single SHA-256 block.
const expand=async(suite,prk,tag,context,size)=>
    (await mac(prk,big(size,2),label,suite,ascii(tag),context,Uint8Array.of(1))).subarray(0,size)

export async function licenseContext(sk,pk,enc,info,sender=false) {
    const peer=await subtle.importKey('raw',sender?pk:enc,'X25519',false,[])
    const dh=await raw(subtle.deriveBits({name:'X25519',public:peer},sk,256))
    check(dh.some(Boolean))
    const prk=await extract(kem,empty,'eae_prk',dh)
    const shared=await expand(kem,prk,'shared_secret',join(enc,pk),32)
    const context=join(Uint8Array.of(0),await extract(suite,empty,'psk_id_hash',empty),
        await extract(suite,empty,'info_hash',info))
    const secret=await extract(suite,shared,'secret',empty)
    const key=await expand(suite,secret,'key',context,32)
    const nonce=await expand(suite,secret,'base_nonce',context,12)
    const aes=await subtle.importKey('raw',key,'AES-GCM',false,[sender?'encrypt':'decrypt'])
    for (const material of [dh,prk,shared,secret,key]) material.fill(0)
    return [aes,nonce]
}

export async function recover(backup,secret) {
    check(backup instanceof Uint8Array && backup.length>36 && backup.length<=512 &&
        equal(backup.subarray(0,8),BACKUP) && typeof secret==='string' &&
        /^[A-Za-z0-9_-]{43}$/.test(secret))
    const buf=Uint8Array.from(atob(secret.replaceAll('-','+').replaceAll('_','/')+'='),c=>c.charCodeAt(0))
    check(b64(buf)===secret)
    const aes=await decryptionKey(buf)
    buf.fill(0)
    const clear=await openGCM(aes,backup.subarray(8,20),join(ascii('VP3/1/backup'),backup.subarray(0,20)),backup.subarray(20))
    let record
    try {
        record=decode(clear,512)
        check(list(5,record) && record[0]===1 && id(record[1]) && uint(record[2]) && record[2]>0 &&
            bytes(32,record[3]) && bytes(32,record[4]))
        // Import both components. Some providers reject a bare private
        // PKCS#8 record. Check the public component independently below.
        const key=await subtle.importKey('jwk',{kty:'OKP',crv:'X25519',
            d:b64(record[3]),x:b64(record[4])},'X25519',false,['deriveBits'])
        const base=await subtle.importKey('raw',Uint8Array.of(9,...new Uint8Array(31)),'X25519',false,[])
        check(equal(await raw(subtle.deriveBits({name:'X25519',public:base},key,256)),record[4]))
        return {key,listener:record[1],version:record[2],pk:record[4]}
    } finally {
        clear.fill(0)
        if (bytes(32,record?.[3])) record[3].fill(0)
    }
}
// Local grants are private reader state. They cannot be appended to a file,
// replace a portable owner backup or authorize a second installation.
export async function newDeviceKey() {
    return subtle.generateKey({name:'AES-GCM',length:256},false,['encrypt','decrypt'])
}
function deviceAAD(device,listener,version,binding,envelopeHash) {
    check(device.key instanceof CryptoKey && !device.key.extractable &&
        device.key.algorithm.name==='AES-GCM' && device.key.algorithm.length===256)
    check(id(device.player) && id(listener) && uint(version) && version>0)
    return encode(['VP3/1/device',device.player,listener,version,binding,envelopeHash])
}
export async function unlock(envelope,backup,secret,header,binding,trust,device=null) {
    check(equal(envelope.subarray(0,8),LICENSE))
    let owner,plain,local
    try {
        if (device?.grant!==undefined) {
            const {grant,listener,version,key}=device
            check(bytes(65540,grant))
            const aad=deviceAAD(device,listener,version,binding,await digest(envelope))
            const opened=await openGCM(key,grant.subarray(0,12),aad,grant.subarray(12))
            owner={pk:opened.slice(0,32),version,listener}
            plain=opened.subarray(32)
        } else {
            owner=await recover(backup,secret)
            const [key,iv]=await licenseContext(owner.key,owner.pk,envelope.subarray(8,40),join(ascii('VP3/1/license'),binding))
            plain=await openGCM(key,iv,join(LICENSE,header),envelope.subarray(40))
        }
    } catch (e) { throw new Error(e.name==='NotSupportedError'?'unsupported':'locked') }
    let body
    try {
        const n=number(plain,0,4)
        check(n>0 && n<=65476 && plain.length===65480 && !plain.subarray(n+4).some(Boolean))
        body=await trust.record(decode(plain.subarray(4,4+n),65476),'license')
        check(list(14,body) && body[0]===1 && [1,2,3,4,8].every(i=>id(body[i])) &&
            [5,6,7,10,13].every(i=>bytes(32,body[i])) && uint(body[12]) && body[11]===3 &&
            body[9]===owner.version && equal(body[6],binding))
        check(equal(body[10],await digest(encode(['VP3/1/holder',body[2],body[8],body[9],owner.pk]))))
        if (device && device.grant===undefined) {
            const {listener,version,pk}=owner
            check(device.listener===undefined || equal(listener,device.listener),'locked')
            check(device.version===undefined || version===device.version,'locked')
            const additionalData=deviceAAD(device,listener,version,binding,await digest(envelope))
            const iv=crypto.getRandomValues(new Uint8Array(12)),material=join(pk,plain)
            try {
                const sealed=await raw(subtle.encrypt({name:'AES-GCM',iv,additionalData},device.key,material))
                local={grant:join(iv,sealed),listener,version}
            } finally { material.fill(0) }
        }
        return {local,recipient:owner.pk.slice(),version:owner.version,unit:body[2],root:body[3],edition:body[4],editionHash:body[5],factoryHash:body[7],
            key:await decryptionKey(body[13])}
    } finally {
        plain.fill(0)
        if (bytes(32,body?.[13])) body[13].fill(0)
    }
}
