// Disposable signed A–B–A album, two generations, silence only.
import {generateKeyPairSync,randomBytes,sign,createHash} from 'node:crypto'
import {mkdtemp,mkdir,readFile,writeFile,rm} from 'node:fs/promises'
import {tmpdir} from 'node:os'
import {join} from 'node:path'
import {decode,encode,hex} from '../assets/vp3m/wire.mjs'
import {installedTrust} from '../assets/vp3m/trust.mjs'
import {createGuest} from '../assets/vp3m-guest.mjs'
import {approveEdition} from '../tools/vp3m/publish.mjs'
import {packReservedUnit,deliverReservedUnit} from '../tools/vp3m/pack.mjs'
import {signIssue,signCorrection,sealUpdates} from '../tools/vp3m/updates.mjs'

const id=()=>randomBytes(16), sha=b=>createHash('sha256').update(b).digest()
function signer() {
    const {publicKey,privateKey}=generateKeyPairSync('ed25519')
    const pk=Buffer.from(publicKey.export({format:'jwk'}).x,'base64url')
    return {pk,kid:sha(pk).subarray(0,16),sign:b=>sign(null,b,privateKey)}
}
export function signed(key,kind,body) {
    const row=[kind,key.kid,body]
    return [...row,key.sign(encode(['VP3/1/record',...row]))]
}

export async function makeUpdates({publish=approveEdition,badCard=false}={}) {
    const authority=signer(),publisher=signer(),distribution=signer(),purchase=signer()
    const evidence=signer(),namespace=id(),issuer=id(),editionId=id(),unit=id()
    const root=authority.pk
    const entries=[[publisher,'publisher',namespace],[purchase,'purchase',null],
        [distribution,'distribution',null],[evidence,'evidence',issuer]]
        .map(([s,role,ns])=>[s.kid,s.pk,role,ns,'active'])
    const snapshot=encode(signed(authority,'trust',[1,1,100,entries]))
    const trust=await installedTrust(root,snapshot)
    const guest=await createGuest(),newGuest=await createGuest({listener:guest.listener,version:2})
    const assets=[],sources=new Map(),findings=[]
    function add(name,type,raw,detail=null) {
        assets.push([name,type,raw.length,sha(raw),detail])
        sources.set(hex(name),new Blob([raw]))
    }
    function recording(frames) {
        const audio=id(),frame=Buffer.alloc(960)
        frame.set([255,251,228,0])
        const silence=Buffer.alloc(960*frames,frame)
        const seek=Array.from({length:Math.ceil(frames/400)},(_,i)=>[400*i,384000*i])
        add(audio,'mp3',silence,[48000,2,frames,0,0,seek])
        return {audio,content:id(),revision:id(),sum:sha(silence),duration:frames*1152}
    }
    const a=recording(2542),b=recording(60)
    const tracks=[a,b,a].map(({content,revision,audio},i)=>[id(),content,revision,1,i+1,'Silent signal',null,audio,[]])
    const origin=(track,state,parts)=>[1,track.content,track.revision,track.audio,state,
        tracks.filter(t=>t[7]===track.audio).map(t=>t[0]),parts]
    const part=(track,role,source)=>[id(),id(),role,source,'documented',48000,track.duration,[],
        [[0,track.duration,0,track.duration,'direct']],['level']]
    const voice=part(a,'voice','capture'),synth=part(a,'keys','synth')
    const origins=[origin(a,'partial',[voice,synth,[id(),id(),'backing','unknown','unknown',null,null,[],null,[]]]),
        origin(b,'complete',[part(b,'synth','synth')])]
    function fact(track,role,credit,part,scope,result,method='declaration') {
        const key=id(),statement=id()
        const body=[1,statement,issuer,editionId,track.content,track.revision,track.audio,track.sum,
            ...(part?part.slice(0,2):[null,null]),scope,result,role,credit,method,'1.0',120,['Synthetic test only']]
        add(key,'fact',encode(signed(evidence,'fact',body)))
        findings.push([statement,key])
        return hex(statement)
    }
    const first=fact(a,'voice','A first',voice,[[0,60*48000]],'captured','Capture log')
    const other=fact(a,'keys','A other',synth,null,'declared')
    const unrelated=fact(b,'mix','B only',null,[[0,b.duration]],'matched','Private test render comparison')
    const release=['Signed update exercise','Private review',null,null,'en',0,null,null,[]]
    const manifest=[1,namespace,editionId,120,'album',release,tracks,[],assets,origins,findings]
    const edition=await publish(manifest,publisher,trust)
    const base={environment:'test',unit,edition,sources,trust,distribution}
    const cardArgs={...base,run:hex(id()),number:37,total:100,issued:125}
    const card=await signIssue(cardArgs)
    if(badCard) card[1][card[1].length-1]^=1
    const dir=await mkdtemp(join(tmpdir(),'vp3-updates-'))
    try {
        const factory=join(dir,'factory')
        const {record}=await packReservedUnit({...base,extensions:[card]},factory)
        const context={...base,record,evidence}
        const [,,,,,binding,header]=decode(record)
        const deliver=async(profile,n)=>{
            const recipient=Buffer.from(profile.recipient,'hex')
            const path=join(dir,String(n))
            await deliverReservedUnit({...context,edition:editionId,purchase,recipient,version:n,issued:125+n},factory,path)
            const media=await readFile(path)
            return {media,recipient,options:{backup:profile.backup,secret:profile.secret,root,snapshot}}
        }
        const old=await deliver(guest,1),fresh=await deliver(newGuest,2)
        const narrow=await signCorrection({...context,statement:first,issued:130,action:'corrected',
            credit:'Shorter',range:[[0,20*48000]]})
        const [wrapped]=await sealUpdates({...context,recipient:old.recipient,records:[narrow]})
        // All material is disposable. Only signed public records leave the fixture.
        function recoveryRecords(){
            const observer=signer()
            const history=(n,roles)=>encode(signed(authority,'trust',[1,n,100*n,entries.map(row=>
                [...row.slice(0,4),roles.includes(row[2])?'compromised':'retired'])]))
            const current=history(3,['distribution'])
            const hidden=history(4,['distribution','evidence'])
            const incident=snapshot=>encode(signed(authority,'recovery-incident',[1,sha(snapshot),observer.pk,230]))
            const proof=encode(signed(observer,'recovery-proof',[1,sha(root),sha(snapshot),sha(old.media),old.media.length,130]))
            return {'retired.vp3t':history(2,[]),'current.vp3t':current,incident:incident(current),proof,
                'hidden.vp3t':hidden,'hidden-incident':incident(hidden)}
        }
        return {old,fresh,cardArgs,context,first,other,unrelated,narrow,wrapped,binding,header,tracks,recoveryRecords}
    } finally { await rm(dir,{recursive:true,force:true}) }
}

if(import.meta.main) {
    const dir=process.argv[2],f=await makeUpdates()
    await mkdir(dir,{mode:0o700})
    const {media,options:{root,snapshot,backup,secret}}=f.old
    for(const [name,data] of Object.entries({root,'snapshot.vp3t':snapshot,'media.vp3':media,
        'first.vp3u':f.wrapped,'backup.vp3b':backup,secret})) {
        await writeFile(join(dir,name),data,{mode:0o600,flag:'wx'})
    }
}
