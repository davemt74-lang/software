// Build an A–B–A edition with two distinct cue sheets and disposable keys.
// Pass only the synthetic 48 kHz 256 kbps constant-frame QA signal.
import {generateKeyPairSync,randomBytes,sign,createHash} from 'node:crypto'
import {mkdir,readFile,writeFile,stat} from 'node:fs/promises'
import {join as path,resolve} from 'node:path'
import {crc32,deflateSync} from 'node:zlib'
import {ascii,encode,hex,join,big} from '../assets/vp3m/wire.mjs'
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
    return [...row,key.sign(encode(['VP3/1/record',...row]))]
}
function artwork(n) {
    const chunk=(tag,data)=>{
        const b=join(ascii(tag),data)
        return join(big(data.length,4),b,big(crc32(b),4))
    }
    const bitmap=Buffer.alloc((n*3+1)*n)
    for(let i=0;i<n;i++) for(let j=0;j<n;j++) {
        const x=j/n,y=i/n,r=Math.hypot(x-.54,y-.45)
        const stripe=Math.sin((r+.06*Math.cos(8*x+5*y))*175)>.30
        const px=r<.29?[255,197-92*y,69]:stripe?[51+115*x,59+55*y,124+95*x]:[14,22,48]
        bitmap.set(px,i*(n*3+1)+j*3+1)
    }
    return join(Uint8Array.of(137,80,78,71,13,10,26,10),
        chunk('IHDR',join(big(n,4),big(n,4),Uint8Array.of(8,2,0,0,0))),
        chunk('IDAT',deflateSync(bitmap)),chunk('IEND',new Uint8Array()))
}
const base=resolve(process.argv[2]),signal=await readFile(process.argv[3])
if(signal.length%768 || signal.length<1000000 || signal[2]!==212) throw Error('Use the 48 kHz QA marker signal.')
const identity=signer(),publisher=signer(),namespace=id(),distribution=signer(),purchase=signer(),evidence=signer(),issuer=id()
const entries=[[publisher,'publisher',namespace],[purchase,'purchase',null],
    [distribution,'distribution',null],[evidence,'evidence',issuer]].map(([s,role,ns])=>[s.kid,s.pk,role,ns,'active'])
const snapshot=encode(signed(identity,'trust',[1,1,100,entries])),trust=await installedTrust(identity.pk,snapshot)
const owner=await createGuest()
const enhanced=process.argv.includes('--edition')
// A longer synthetic H.264/AAC clip lets the private output tests interrupt
// a playing film. Leave the original silent one-second edition unchanged.
const outputClip=process.argv.includes('--output-qa')?await readFile(path(base,'output.mp4')):null
const videoSpec=outputClip?(await import('../assets/vp3m/media.mjs')).inspectVideo(outputClip,true):null
const tools=enhanced?await import('../tools/vp3m/updates.mjs'):null
const recovery=process.argv.includes('--recovery')
const next=recovery?await createGuest({listener:owner.listener,version:2}):null
const retired=encode(signed(identity,'trust',[1,2,155,entries.map(row=>[...row.slice(0,4),'retired'])]))
const targets=recovery?['VP3','Stoneward','Later']:process.argv.includes('--phone')?[0,64,118,255,256]:
    process.argv.includes('--large')?[0,118,255]:[0]
for(const target of targets) {
    const dir=path(base,String(target))
    await mkdir(dir,{recursive:true,mode:0o700})
    const unit=id(),editionId=id(),a=id(),b=id(),title=id(),notes=id(),cue1=id(),cue2=id(),cover=id()
    const sources=new Map(),assets=[]
    function add(k,type,data,detail=null) {
        if(type==='mp4'&&outputClip) {
            data=outputClip
            detail=[...videoSpec,'Synthetic film with audio',[[0,800,'Test signal']]]
        }
        assets.push([k,type,data.length,sha(data),detail])
        sources.set(hex(k),new Blob([data]))
    }
    const mp3=(frames,stride)=>[48000,2,frames,0,0,
        Array.from({length:Math.ceil(frames/64)},(_,i)=>[i*64,i*64*stride])]
    add(a,'mp3',signal,mp3(signal.length/768,768))
    const frames=!recovery&&target?Math.floor((target*1048576-signal.length-235000)/960):84
    const blank=Buffer.alloc(frames*960)
    for(let i=0;i<frames;i++) blank.set([255,251,228,0],i*960)
    add(b,'mp3',blank,mp3(frames,960))
    add(notes,'text',ascii('Signal notes\nEach step in the signal marks a new interval. The final track repeats the first recording with a different cue sheet.'))
    add(title,'text',ascii('Recording and design · VP3 listening lab'))
    const times=[0,30,45,60,86,300,310]
    for(const [key,label] of [[cue1,'First'],[cue2,'Return']])
        add(key,'cues',encode(times.map((t,i)=>[t*48000,(times[i+1]||311)*48000,label+' · '+t+' seconds'])))
    add(cover,'png',artwork(384),[384,384,'Amber circle above concentric violet contours','Signal field'])
    const release=[recovery?target+' · Signal Field':'Signal Field','VP3 Listening Lab',null,'2026-12-29','en',0,cover,notes,[['Source','Test oscillator']]]
    const ta=[id(),id()],tb=[id(),id()]
    const tracks=[[id(),...ta,1,1,'Rising Signal',null,a,[['lyrics','Lyrics','en',cue1]]],
        [id(),...tb,1,2,'Stillness',null,b,[['notes','Song notes','en',notes]]],
        [id(),...ta,1,3,'Rising Signal','Reprise',a,[['lyrics','Lyrics','en',cue2]]]]
    const origin=(key,pair)=>[1,...pair,key,'unknown',tracks.filter(x=>x[7]===key).map(t=>t[0]),
        [[id(),id(),'mix','unknown','unknown',null,null,[],null,['unknown']]]]
    const statement=id(),claim=id()
    add(claim,'fact',encode(signed(evidence,'fact',[1,statement,issuer,editionId,...ta,a,assets[0][3],
        null,null,null,'declared','mix','Test signal','declaration','1.0',120,['No human vocals']])))
    const tabs=[['photos','Photos',null,[cover]],['credits','Credits',null,title]]
    if(enhanced) (await import('./vp3-extra-fixture.mjs')).addExtras(add,tracks,tabs)
    const manifest=[1,namespace,editionId,120,'ep',release,tracks,
        tabs,assets,[origin(a,ta),origin(b,tb)],[[statement,claim]]]
    const edition=await approveEdition(manifest,publisher,trust)
    const media=path(dir,'media.vp3')
    const extensions=enhanced?[await tools.signIssue({environment:'test',unit,edition,trust,distribution,
        run:hex(id()),number:target==='Stoneward'?38:37,total:100,issued:125})]:[]
    const out=await packFactory({environment:'test',unit,edition,sources,trust,distribution,extensions},path(dir,'factory.vp3'))
    const guest=target==='Later'?next:owner
    if(recovery) await writeFile(path(dir,'current.vp3t'),retired)
    await out.savePersonal(media,{recipient:Buffer.from(guest.recipient,'hex'),version:guest.version,issued:125,purchase})
    out.dispose()
    if(enhanced) {
        const bytes=await readFile(media)
        const ctx={environment:'test',unit,edition,trust,sources,evidence,header:bytes.subarray(0,48),
            binding:sha(bytes.subarray(0,112+bytes.readUInt32BE(12))),recipient:Buffer.from(guest.recipient,'hex')}
        const first=await tools.signCorrection({...ctx,statement:hex(statement),action:'corrected',
            credit:'Corrected test credit',reason:'Confirmed credit',issued:130})
        const second=await tools.signCorrection({...ctx,records:[first],statement:hex(statement),
            action:'withdrawn',reason:'Display consent withdrawn',issued:145})
        const encrypted=await tools.sealUpdates({...ctx,records:[first,second]})
        await writeFile(path(dir,'first.vp3u'),encrypted[0])
        await writeFile(path(dir,'second.vp3u'),encrypted[1])
    }
    for(const [name,data] of Object.entries({root:identity.pk,'snapshot.vp3t':snapshot,'backup.vp3b':guest.backup,
        secret:guest.secret,unit:hex(unit)})) await writeFile(path(dir,name),data,{mode:0o600})
    console.log('Generated',target,(await stat(media)).size,'bytes')
}
