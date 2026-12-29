// Disposable authority and witness. No keys or credentials from the stores.
import {generateKeyPairSync,randomBytes,sign,createHash} from 'node:crypto'
import {mkdtemp,mkdir,readFile,writeFile,rm} from 'node:fs/promises'
import {tmpdir} from 'node:os'
import {join} from 'node:path'
import {encode,hex} from '../assets/vp3m/wire.mjs'
import {installedTrust} from '../assets/vp3m/trust.mjs'
import {createGuest} from '../assets/vp3m-guest.mjs'
import {approveEdition} from '../tools/vp3m/publish.mjs'
import {packFactory} from '../tools/vp3m/pack.mjs'

const id=()=>randomBytes(16), sha=b=>createHash('sha256').update(b).digest()
function signer() {
    const {publicKey,privateKey}=generateKeyPairSync('ed25519')
    const pk=Buffer.from(publicKey.export({format:'jwk'}).x,'base64url')
    return {pk,kid:sha(pk).subarray(0,16),sign:b=>sign(null,b,privateKey)}
}
function signed(key,kind,body) {
    const row=[kind,key.kid,body]
    return encode([...row,key.sign(encode(['VP3/1/record',...row]))])
}

export async function makeTrustFixture(publish=approveEdition) {
    const authority=signer(),publisher=signer(),distribution=signer(),purchase=signer()
    const observer=signer(),evidence=signer(),namespace=id(),issuer=id(),editionId=id()
    const root=authority.pk
    const entries=[[publisher,'publisher',namespace],[purchase,'purchase',null],
        [distribution,'distribution',null],[evidence,'evidence',issuer]]
        .map(([s,role,ns])=>[s.kid,s.pk,role,ns,'active'])
    const bundle=(generation,rows)=>signed(authority,'trust',[1,generation,generation*100,rows])
    const update=(...roles)=>bundle(3,entries.map(row=>
        [...row.slice(0,4),roles.includes(row[2])?'compromised':'retired']))
    const snapshot=bundle(1,entries)
    const retired=bundle(2,entries.map(row=>[...row.slice(0,4),'retired']))
    const current=update('distribution','evidence')
    const trust=await installedTrust(root,snapshot)
    const guest=await createGuest(),unit=id(),audio=id(),content=id(),revision=id(),claim=id(),statement=id()
    const frames=1200,frame=Buffer.alloc(960)
    frame.set([255,251,228,0])
    const silence=Buffer.alloc(960*frames,frame),sum=sha(silence)
    const fact=signed(evidence,'fact',[1,statement,issuer,editionId,content,revision,audio,sum,
        null,null,null,'declared','mix','Fixture','declaration','1.0',120,['Timing unknown']])
    const assets=[[audio,'mp3',silence.length,sum,[48000,2,frames,0,0,[[0,0],[400,384000],[800,768000]]]],
        [claim,'fact',fact.length,sha(fact),null]]
    const sources=new Map([[hex(audio),new Blob([silence])],[hex(claim),new Blob([fact])]])
    const release=['Offline recovery test','Private review',null,null,'en',0,null,null,[]]
    const tracks=[1,2].map(n=>[id(),content,revision,1,n,'Silent test '+n,null,audio,[]])
    const part=[id(),id(),'mix','unknown','unknown',null,null,[],null,['unknown']]
    const origin=[1,content,revision,audio,'unknown',tracks.map(t=>t[0]),[part]]
    const manifest=[1,namespace,editionId,120,'album',release,tracks,[],assets,[origin],[[statement,claim]]]
    const edition=await publish(manifest,publisher,trust)
    const dir=await mkdtemp(join(tmpdir(),'vp3-history-'))
    let media
    try {
        const output=await packFactory({environment:'test',unit,edition,sources,trust,distribution},join(dir,'factory'))
        try {
            await output.savePersonal(join(dir,'media'),{recipient:Buffer.from(guest.recipient,'hex'),
                version:1,issued:125,purchase})
            media=await readFile(join(dir,'media'))
        } finally { output.dispose() }
    } finally { await rm(dir,{recursive:true,force:true}) }
    const policy=(latest=current,key=observer.pk,at=230)=>
        signed(authority,'recovery-incident',[1,sha(latest),key,at])
    const receipt=(at=130,key=observer,original=snapshot,file=media)=>
        signed(key,'recovery-proof',[1,sha(root),sha(original),sha(file),file.length,at])
    return {root,snapshot,retired,current,media,unit:hex(unit),backup:guest.backup,secret:guest.secret,
        incident:policy(),proof:receipt(),witness:observer.pk,
        test:{bundle,entries,policy,receipt,update,purchase,authority}}
}

if (import.meta.main) {
    const dir=process.argv[2]
    const f=await makeTrustFixture()
    await mkdir(dir,{mode:0o700})
    for (const [name,value] of Object.entries({root:f.root,'snapshot.vp3t':f.snapshot,
        'retired.vp3t':f.retired,'current.vp3t':f.current,incident:f.incident,proof:f.proof,
        'media.vp3':f.media,'backup.vp3b':f.backup,secret:f.secret}))
        await writeFile(join(dir,name),value,{mode:0o600,flag:'wx'})
}
