// Run with Node 24 and FFmpeg. Only locally generated silent fixtures and
// disposable identities are used. No network or existing customer material.
import assert from 'node:assert/strict'
import {spawnSync} from 'node:child_process'
import {randomBytes,createHash} from 'node:crypto'
import {mkdtemp,writeFile,readFile,readdir,rm} from 'node:fs/promises'
import {openAsBlob} from 'node:fs'
import {tmpdir} from 'node:os'
import {resolve,join} from 'node:path'
import {fileURLToPath,pathToFileURL} from 'node:url'
import {crc32,deflateSync} from 'node:zlib'
import {readAlbum} from '../assets/vp3m/reader.mjs'
import {ascii,big,hex,join as cat} from '../assets/vp3m/wire.mjs'
import {testVideo} from './vp3-extra-fixture.mjs'
import {originFor} from '../tools/vp3m/edition-origins.mjs'

const peer=await import(pathToFileURL(resolve(process.argv[2],'assets/vp3m/reader.mjs')))
const worker=fileURLToPath(new URL('../tools/vp3m/build-edition.mjs',import.meta.url))
const root=await mkdtemp(join(tmpdir(),'vp3-builder-'))
const id=()=>randomBytes(16).toString('hex')
const sum=bytes=>createHash('sha256').update(bytes).digest('hex')
async function run(op,input,failure) {
    const directory=await mkdtemp(join(root,op+'-'))
    const path=file=>join(directory,file)
    const read=name=>readFile(path(name))
    await writeFile(path('input.json'),JSON.stringify(input),{mode:0o600})
    const out=spawnSync(process.execPath,[worker,op,directory],{encoding:'utf8',timeout:60000})
    assert.equal(out.status,failure?1:0,out.stdout+out.stderr)
    const result=JSON.parse(out.stdout)
    assert.equal(result.error,failure)
    assert(!out.stdout.includes(directory))
    const entries=await readdir(directory)
    if(failure) assert.deepEqual(entries,['input.json'])
    else if(op==='build') assert.deepEqual(entries.sort(),
        ['backup.vp3b','input.json','media.vp3','review.html','root','secret','snapshot.vp3t'])
    return {result,read,path}
}
function wave() {
    const data=Buffer.alloc(44+96000)
    data.write('RIFF')
    data.writeUInt32LE(data.length-8,4)
    data.write('WAVEfmt ',8)
    data.writeUInt32LE(16,16)
    data.writeUInt16LE(1,20)
    data.writeUInt16LE(1,22)
    data.writeUInt32LE(48000,24)
    data.writeUInt32LE(96000,28)
    data.writeUInt16LE(2,32)
    data.writeUInt16LE(16,34)
    data.write('data',36)
    data.writeUInt32LE(96000,40)
    return data
}
function picture() {
    function chunk(type,data) {
        const b=cat(ascii(type),data)
        return cat(big(data.length,4),b,big(crc32(b),4))
    }
    return cat(Uint8Array.of(137,80,78,71,13,10,26,10),
        chunk('IHDR',cat(big(1,4),big(1,4),Uint8Array.of(8,2,0,0,0))),
        chunk('IDAT',deflateSync(Uint8Array.of(0,200,242,130))),chunk('IEND',new Uint8Array()))
}
async function original(data) {
    const path=join(root,id())
    await writeFile(path,data,{mode:0o600})
    return {path,digest:sum(data),revision:id()}
}
async function audio(data) {
    const file=await original(data)
    const {read,result}=await run('prepare',file)
    const preview=await read('preview.mp3')
    assert.equal(sum(preview),result.digest)
    assert.equal(preview.length,result.bytes)
    return {...file,approved:result.digest,quality:result.quality,detail:result.detail}
}

function renderCases(file,source,receipt) {
    function origin(options) {
        return originFor({...options,audio:randomBytes(16),occurrences:[randomBytes(16)],addFact:()=>{}})
    }
    assert.equal(origin({file,source,receipt})[4],'complete')
    assert.equal(origin({file,source})[4],'partial')
    for(const mutate of [
        o=>o.receipt.consent=false, o=>o.receipt.active=false,
        o=>o.receipt.original=sum('wrong take'), o=>o.receipt.approved=sum('wrong master'),
        o=>o.receipt.revision=id(), o=>o.receipt.time=0, o=>o.receipt.parts.pop(),
        o=>o.receipt.rendered.pop(), o=>o.receipt.rendered[16].role='other',
        o=>o.receipt.rendered[16].revision=id(), o=>o.receipt.parts[5].actions=[],
        o=>{o.file.knownParts=[];o.source.parts=structuredClone(o.receipt.parts)},
        o=>o.receipt.rendered[4].parents=[], o=>o.source.parts.pop(),
        o=>o.source.parts[16].role='renamed', o=>o.source.parts[7].revision=id(),
        o=>o.source.parts[7].origin='unknown', o=>o.source.parts[1]=o.source.parts[0],
        // The entire inventory is present, but the middle section is absent.
        o=>{ for(const rows of [o.file.knownParts,o.receipt.parts,o.receipt.rendered]) {
            for(const p of rows) p.ranges=[[0,16000,0,16000,'a'],[32000,48000,32000,48000,'c']]
        } }
    ]) {
        const changed=structuredClone({file,source,receipt})
        mutate(changed)
        assert.throws(()=>origin(changed),/invalid_receipt|invalid_source|parts_changed/)
    }
    console.log('PASS full render, 17 parts and returns, 19 receipt and routing rejection cases')
}

async function inspect(build,job,statementCount) {
    const {result,path,read}=build
    const media=await openAsBlob(path('media.vp3'))
    const secret=(await read('secret')).toString()
    const options={root:await read('root'),snapshot:await read('snapshot.vp3t'),backup:await read('backup.vp3b'),secret}
    const review=await read('review.html')
    assert(!review.includes(secret) && !review.includes(options.backup.toString('base64')) &&
        !review.includes(job.draft.title) && !review.includes(root))
    const bytes=await read('media.vp3')
    assert(!bytes.includes(root) && !bytes.includes(job.draft.title))
    assert.equal(result.bytes,media.size)
    assert.equal(result.digest,sum(bytes))
    for(const reader of [readAlbum,peer.readAlbum]) {
        assert.equal((await reader(media,{...options,secret:'0'.repeat(43)})).info.status,'locked')
        const opened=await reader(media,options)
        const {info,content}=opened
        assert.equal(info.status,'usable')
        assert.deepEqual(info.order,job.draft.tracks.map(t=>t.id))
        assert.equal(hex(content.edition[2]),result.edition)
        assert.equal(content.children.length,job.draft.kind==='single'?0:job.draft.tracks.length)
        assert.equal(content.facts.length,statementCount)
        assert.equal(content.edition[9].length,new Set(job.draft.tracks.map(t=>t.source)).size)
        assert.equal(await opened.readTab(hex(content.edition[5][7])),job.draft.notes)
        assert.equal(await opened.readTab(hex(content.edition[6][0][8][0][3])),job.draft.tracks[0].lyrics)
        const photo=await opened.readTab(hex(content.edition[5][6]))
        assert.equal(sum(new Uint8Array(await photo.arrayBuffer())),sum(picture()))
        assert.deepEqual(content.edition[5][8],job.draft.fields)
        for(const [index,t] of job.draft.tracks.entries()) {
            const audio=hex(content.edition[6][index][7])
            assert.equal(info.digests[audio],job.files[t.source].approved)
        }
        const matches=content.facts.filter(f=>f[11]==='matched')
        if(job.evidence) {
            assert.equal(matches.length,1)
            assert.deepEqual(matches[0][10],[[0,48000]])
            assert.equal(content.edition[9][0][6].length,17)
            assert.equal(content.edition[9][0][6][16][2],'Hidden return')
        } else assert.equal(matches.length,0)
    }
    return options
}

try {
    const mp3=Buffer.alloc(960*220)
    for(let i=0;i<mp3.length;i+=960) mp3.set([255,251,228,0],i)
    const [a,b,cover]=[id(),id(),id()]
    const files={[a]:await audio(wave()),[b]:await audio(mp3),[cover]:await original(picture())}
    assert.equal(files[b].approved,files[b].digest)
    assert.notEqual(files[a].approved,files[a].digest)
    const parts=[]
    for(let i=0;i<17;i++) parts.push({id:id(),revision:id(),role:i===16?'Hidden return':'Part '+i,
        origin:i===16?'mix':'capture',actions:['Trim'],parents:i?[parts[0].id]:[],rate:48000,samples:48000,
        ranges:[[0,48000,0,48000,'Main']]})
    files[a].knownParts=structuredClone(parts).map(p=>({...p,origin:'unknown'}))
    const source={origin:'mix',credit:'Test mix',parts:parts.map(({id,revision,role,origin})=>({id,revision,role,origin}))}
    const receipt={active:true,consent:true,time:Math.floor(Date.now()/1000),revision:files[a].revision,
        original:files[a].digest,approved:files[a].approved,parts:structuredClone(parts),rendered:structuredClone(parts)}
    renderCases(files[a],source,receipt)
    const draft={title:'Silent QA test album',artist:'Studio',kind:'album',notes:'Only temporary materials',
        fields:[['Session','Private']],photos:[{source:cover,alt:'Green pixel',caption:'Fixture'}],
        tracks:[a,b,a].map((source,i)=>({id:id(),source,title:'Position '+i,lyrics:'<script>text only</script> '+i,notes:'QA'})),
        sources:{[a]:source,[b]:{origin:'unknown',parts:[],credit:''}}}
    const job={environment:'test',draft,files,evidence:{[a]:receipt}}
    const videoId=id(),video=await original(testVideo())
    const {result}=await run('prepare',{...video,video:true})
    const withVideo=structuredClone(job)
    withVideo.files[videoId]={...video,approved:result.digest,detail:result.detail}
    withVideo.draft.videos=[{source:videoId,title:'Signal',alt:'Teal',language:'en',captions:'00:00.000 --> 00:00.900\nSignal'}]
    for(const [failure,mutate] of [
        ['invalid_link',j=>j.draft.link='https://private.local'],
        ['invalid_translation',j=>Object.assign(j.draft.tracks[0],{language:'en',translations:[{language:'EN',text:'Duplicate'}]})],
        ['invalid_cues',j=>j.draft.tracks[0].lyricCues='00:01.000 --> 00:09.000\nToo late'],
        ['invalid_cues',j=>j.draft.videos[0].captions+='\n\n00:00.500 --> 00:00.800\nOverlap'],
        ['invalid_cues',j=>j.draft.videos[0].language=''],
        ['invalid_cues',j=>j.draft.videos[0].captions='WEBVTT\n\nSTYLE\n::cue {}'],
        ['approval_required',j=>j.files[videoId].approved=sum('replaced clip')],
        ['approval_required',j=>j.files[videoId].detail[2]++]
    ]) {
        const input=structuredClone(withVideo)
        mutate(input)
        await run('build',input,failure)
    }
    console.log('PASS invalid translations, links, cues, changed video approval and no partial builds')
    const build=await run('build',job)
    const options=await inspect(build,job,20)
    const second=structuredClone(job)
    delete second.evidence
    second.draft.tracks=[second.draft.tracks[1]]
    second.draft.kind='single'
    const single=await run('build',second)
    await inspect(single,second,1)
    assert.notEqual(single.result.edition,build.result.edition)
    const mismatched=await readAlbum(await openAsBlob(single.path('media.vp3')),options)
    assert.notEqual(mismatched.info.status,'usable')
    console.log('PASS both store readers, backup isolation, single and A–B–A, exact assets and scoped facts')
    for(const [failure,mutate] of [
        ['test_only',j=>j.environment='live'],
        ['invalid_draft',j=>j.draft.kind='single'],
        ['invalid_draft',j=>j.draft.deferred=['video']],
        ['invalid_draft',j=>j.draft.tracks[2].id=j.draft.tracks[0].id],
        ['source_changed',j=>j.files[a].digest=sum('wrong source')],
        ['approval_required',j=>j.files[a].approved=sum('wrong audio')],
        ['approval_required',j=>j.files[a].detail[3]++],
        ['approval_required',j=>j.files[a].quality='changed'],
        ['parts_changed',j=>j.draft.sources[a].parts.pop()],
        ['invalid_receipt',j=>j.evidence[a].rendered.pop()]
    ]) {
        const input=structuredClone(job)
        mutate(input)
        await run('build',input,failure)
    }
    assert.equal(sum(await readFile(files[a].path)),files[a].digest)
    console.log('PASS live mode denied, approved bytes and detail, no partial builds or changed sources')
} finally { await rm(root,{recursive:true,force:true}) }
