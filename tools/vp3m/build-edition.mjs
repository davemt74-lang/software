// Private CLI only. The host creates one fresh job directory, snapshots
// inputs under its own permission check, and promotes only successful jobs.
import {createHash,randomBytes} from 'node:crypto'
import {createWriteStream,openAsBlob} from 'node:fs'
import {lstat,readFile,unlink} from 'node:fs/promises'
import {isAbsolute,join} from 'node:path'
import {pipeline} from 'node:stream/promises'
import {isDeepStrictEqual as same} from 'node:util'
import {spawnSync} from 'node:child_process'
import {artistDestination} from '../../assets/vp3m/schema.mjs'
import {inspectVideo} from '../../assets/vp3m/media.mjs'
import {encode,hex,MAX,ENVELOPE,requireValid as check} from '../../assets/vp3m/wire.mjs'
import {prepareAudio} from './prepare-audio.mjs'
import {reviewIssuer} from './edition-test-issuer.mjs'
import {originFor} from './edition-origins.mjs'
import {writeReview} from './edition-review.mjs'

const messages=new Map(Object.entries({
    test_only:'Only private test editions are available.',
    invalid_job:'Start a fresh private review and try again.',
    source_changed:'A master, photo or video changed. Reimport it before reviewing.',
    approval_required:'Review and approve the current audio and videos.',
    unsupported_audio:'Use a 44.1 or 48 kHz mono or stereo MP3 or 16/24-bit PCM WAV.',
    corrected_master_required:'This MP3 needs a corrected master with safe seek points.',
    codec_failed:'Audio could not be decoded. Check the master and the private audio worker.',
    invalid_source:'Check the source roles, references and origins.',
    parts_changed:'The source inventory changed. Check all stems and returns, then reimport.',
    invalid_receipt:'Recording evidence does not cover this exact render. Review the source history.',
    invalid_video:'Use a fast-start H.264 MP4 up to 24 MiB, 1080p and five minutes with optional AAC audio. Check the local decoder.',
    invalid_cues:'Check timestamps, duration and text. Separate non-overlapping cue blocks with a blank line.',
    invalid_translation:'Use a distinct language tag and provide translation text or timed lyrics.',
    invalid_link:'Use a public HTTPS website without credentials, query or fragment.',
    invalid_photo:'Choose a baseline JPEG or PNG with no embedded metadata.',
    capacity:'The edition exceeds the supported size or inventory. Split it into smaller editions.',
    invalid_draft:'Check the title, artist, track list, custom fields and any deferred items.',
    review_failed:'The sealed edition could not be verified. Start a new review.'
}))
const sha=()=>createHash('sha256')
const validId=x=>typeof x==='string' && /^[0-9a-f]{32}$/.test(x) && !/^0+$/.test(x)
const persist=(blob,path)=>pipeline(blob.stream(),createWriteStream(path,{flags:'wx',mode:0o600}))

async function original(file,limit) {
    check(file && typeof file.path==='string' && isAbsolute(file.path) && /^[0-9a-f]{64}$/.test(file.digest),'invalid_job')
    const info=await lstat(file.path)
    check(info.isFile() && info.size>0 && info.size<=limit,'source_changed')
    const source=await openAsBlob(file.path)
    const hash=sha()
    for await(const chunk of source.stream()) hash.update(chunk)
    check(hash.digest('hex')===file.digest,'source_changed')
    return source
}


// The upload stays sealed in the artist workspace. Remove container metadata
// before artist approval. Require a full local decode with only a pipe input.
async function clip(file) {
    try {
        const raw=new Uint8Array(await (await original(file,24*1048576)).arrayBuffer())
        const detail=inspectVideo(raw,true)
        const result=spawnSync('ffmpeg',['-nostdin','-v','error','-xerror','-protocol_whitelist','pipe',
            '-threads','1','-max_pixels','2073600','-f','mov','-enable_drefs','0','-use_absolute_path','0',
            '-i','pipe:0','-map','0:v:0','-map','0:a:0?','-f','null','pipe:1'],
            {input:raw,timeout:60000,maxBuffer:65536,windowsHide:true,
                env:{PATH:process.env.PATH,SystemRoot:process.env.SystemRoot}})
        check(!result.error && result.status===0,'invalid_video')
        return {detail,digest:sha().update(raw).digest('hex'),bytes:raw.length,blob:new Blob([raw]),
            sourceType:'mp4',quality:'MP4 · H.264 · '+detail[0]+' × '+detail[1]}
    } catch(error) {
        if(error.message==='source_changed') throw error
        throw Error('invalid_video')
    }
}

// One unstyled WebVTT cue block per paragraph. Store sample positions for
// audio and integer milliseconds for video, without parsing markup as HTML.
function timed(input,limit,rate=1000) {
    const value=input?.trim().replace(/\r\n?/g,'\n').replace(/^WEBVTT\n\n+/,'')
    if (!value) return []
    function time(token) {
        const match=/^(?:(\d{2}):)?([0-5]\d):([0-5]\d)\.(\d{3})$/.exec(token)
        check(match,'invalid_cues')
        const [,hours='0',minutes,seconds,millis]=match
        return Math.round((((+hours*60 + +minutes)*60 + +seconds)*1000 + +millis)*rate/1000)
    }
    const blocks=value.split(/\n[ \t]*\n+/)
    check(blocks.length<=(rate===1000?512:4096),'invalid_cues')
    let previous=0
    return blocks.map(body=>{
        const [line,...lines]=body.split('\n'),parts=line.trim().split(/\s+-->\s+/)
        check(parts.length===2,'invalid_cues')
        const start=time(parts[0]),end=time(parts[1]),caption=lines.join('\n').trim()
        check(start>=previous && end>start && end<=limit && caption &&
            Buffer.byteLength(caption)<=(rate===1000?512:4096),'invalid_cues')
        previous=end
        return [start,end,caption]
    })
}

function lyricsTabs(track,detail,text,bytes) {
    const {lyrics,notes,language,lyricCues,translations=[]}=track
    const [rate,,frames,start,end]=detail
    const tabs=[],limit=frames*1152-start-end
    const add=(label,language,plain,subtitles)=>{
        const cues=timed(subtitles,limit,rate)
        if(plain) tabs.push(['lyrics',label,language||null,text(plain)])
        if(cues.length) tabs.push(['lyrics',plain?'Timed '+label:label,language||null,bytes('cues',encode(cues))])
    }
    add('Lyrics',language,lyrics,lyricCues)
    check(translations.length<=8,'capacity')
    const seen=new Set(language?[language.toLowerCase()]:[])
    for(const item of translations) {
        const tag=item.language?.trim()
        check(tag && !seen.has(tag.toLowerCase()) && (item.text?.trim() || item.cues?.trim()),'invalid_translation')
        seen.add(tag.toLowerCase())
        add('Lyrics · '+tag,tag,item.text,item.cues)
    }
    if(notes) tabs.push(['notes','Track notes',null,text(notes)])
    return tabs
}


// Stop at the approval boundary. A preview never returns a valid approval.
async function prepare(directory,file) {
    if(file.video===true) {
        const {blob,...result}=await clip(file)
        await persist(blob,join(directory,'preview.mp4'))
        return result
    }
    const originalFile=await original(file,2**31)
    const pause=Symbol('pending_artist')
    let result
    try {
        await prepareAudio(originalFile,{approve:async ({preview,...details})=>{
            await persist(preview,join(directory,'preview.mp3'))
            result={...details,bytes:preview.size}
            throw pause
        }})
    } catch (err) {
        if(err===pause) return result
        throw err
    }
    throw Error('approval_required')
}

async function rendition(file) {
    const source=await original(file,2**31)
    return prepareAudio(source,{approve:async ({digest,detail,quality})=>{
        check(file.approved===digest && file.quality===quality && same(file.detail,detail),'approval_required')
        return file.approved
    }})
}

// Read only the dimensions here. packFactory validates the entire image,
// including the compressed stream, before writing the sealed edition.
async function picture(file) {
    const blob=await original(file,8388608)
    const bytes=Buffer.from(await blob.arrayBuffer())
    if (bytes.length>=24 && bytes.toString('hex',0,8)==='89504e470d0a1a0a')
        return [blob,'png',bytes.readUInt32BE(16),bytes.readUInt32BE(20)]
    if (bytes.length>=12 && bytes.readUInt16BE(0)===0xffd8) {
        for(let p=2;p+9<=bytes.length && bytes[p]===255;) {
            if(bytes[p+1]===0xc0) return [blob,'jpeg',bytes.readUInt16BE(p+7),bytes.readUInt16BE(p+5)]
            const size=bytes.readUInt16BE(p+2)
            if(size<2) break
            p+=size+2
        }
    }
    throw Error('invalid_photo')
}

async function build(directory,{environment,draft,files,evidence={},enableDispatch=false}) {
    check(typeof enableDispatch==='boolean','invalid_job')
    const issuer=await reviewIssuer(environment,enableDispatch)
    check(draft && !draft.deferred?.length && typeof draft.title==='string' && draft.title.trim() &&
        typeof draft.artist==='string' && draft.artist.trim() && ['single','ep','album'].includes(draft.kind) &&
        Array.isArray(draft.tracks) && draft.tracks.length>=1 && draft.tracks.length<=(draft.kind==='single'?1:40) &&
        Array.isArray(draft.photos) && draft.photos.length<=128 && Array.isArray(draft.fields),'invalid_draft')
    check(!draft.link || artistDestination(draft.link),'invalid_link')
    check(!draft.theme || ['Studio','Amber','Ink'].includes(draft.theme),'invalid_draft')
    check((draft.booklet??[]).length<=20 && (draft.videos??[]).length<=4,'capacity')
    const assets=[],blobs=new Map(),findings=[],origins=[],groups=new Map(),facts=[],scratch=[]
    let size=0
    const add=(type,blob,digest,detail=null)=>{
        const key=randomBytes(16)
        size+=blob.size
        check(size<=272*1048576 && assets.length<1024,'capacity')
        assets.push([key,type,blob.size,digest,detail])
        blobs.set(hex(key),blob)
        return key
    }
    const bytes=(type,value)=>add(type,new Blob([value]),sha().update(value).digest())
    function text(value) {
        check(typeof value==='string' && Buffer.byteLength(value)<=1048576,'invalid_draft')
        return bytes('text',Buffer.from(value))
    }
    function addFact(fields) {
        check(findings.length<512,'capacity')
        const record=issuer.fact(fields)
        findings.push([record.statement,bytes('fact',record.bytes)])
    }
    const seen=new Set()
    for(const {id,source,title} of draft.tracks) {
        check(validId(id) && validId(source) && !seen.has(id) && typeof title==='string' && title.trim(),'invalid_draft')
        seen.add(id)
        if(!groups.has(source)) groups.set(source,{occurrences:[]})
        groups.get(source).occurrences.push(Buffer.from(id,'hex'))
    }
    check(Object.keys(evidence).every(k=>groups.has(k)),'invalid_receipt')
    try {
        for(const [sourceId,group] of groups) {
            const file=files[sourceId],source=draft.sources[sourceId]
            const result=await rendition(file)
            check(size+result.source.size<MAX-ENVELOPE,'capacity')
            // Keep many converted WAV renditions from collecting in memory.
            let audioBlob=result.source
            if(result.sourceType==='wav') {
                const temp=join(directory,sourceId+'.mp3')
                await persist(audioBlob,temp)
                scratch.push(temp)
                audioBlob=await openAsBlob(temp)
            }
            const audio=add('mp3',audioBlob,result.digest,result.detail)
            group.detail=result.detail
            const receipt=evidence[sourceId]
            group.origin=originFor({file,source,receipt,occurrences:group.occurrences,audio,addFact})
            origins.push(group.origin)
            const notice=receipt?'Test render matched':'Artist declaration'
            const count=source.parts.length
            facts.push([notice,source.origin,count===1?'1 part':count+' parts'].join(' · '))
        }
        const photos=[]
        for(const {source,alt,caption} of draft.photos) {
            check(validId(source),'invalid_photo')
            const file=files[source]
            const [blob,type,w,h]=await picture(file)
            const detail=[w,h,alt||('Artwork '+(photos.length+1)),caption||null]
            photos.push(add(type,blob,Buffer.from(file.digest,'hex'),detail))
        }
        const release=[draft.title,draft.artist,null,null,null,0,photos[0]??null,
            draft.notes?text(draft.notes):null,draft.fields]
        const tracks=draft.tracks.map((track,i)=>{
            const {id,source,title,variant}=track
            const group=groups.get(source)
            const [,content,revision,audio]=group.origin
            return [Buffer.from(id,'hex'),content,revision,1,i+1,title,variant||null,audio,
                lyricsTabs(track,group.detail,text,bytes)]
        })
        const tabs=photos.length?[['photos','Photos',null,photos]]:[]
        if(draft.credits) tabs.push(['credits','Credits',null,text(draft.credits)])
        for(const [i,page] of (draft.booklet||[]).entries()) {
            check(page.body?.trim(),'invalid_draft')
            const label='Page '+(i+1)+(page.title?' · '+page.title:'')
            tabs.push(['notes',label,page.language||null,text(page.body)])
        }
        const fields=[['Theme',draft.theme],['Dedication',draft.dedication],
            ['Player note',draft.playerNote],['Ask about',draft.ask],['Artist link',draft.link]]
            .filter(([,value])=>value)
        if(fields.length) tabs.push(['custom','Album notes',null,fields])
        for(const item of (draft.videos||[])) {
            check(validId(item.source) && item.title?.trim() && item.alt?.trim(),'invalid_draft')
            const file=files[item.source]
            const result=await clip(file)
            check(result.digest===file.approved && same(result.detail,file.detail),'approval_required')
            const cues=timed(item.captions,result.detail[2])
            check(!cues.length || item.language,'invalid_cues')
            const id=add('mp4',result.blob,Buffer.from(result.digest,'hex'),[...result.detail,item.alt,cues])
            tabs.push(['video',item.title,item.language||null,id])
        }
        const inventory=[draft.kind,release,tracks,tabs,assets,origins,findings]
        const summary=await issuer.seal(directory,inventory,blobs)
        await writeReview(directory,summary.edition)
        return {...summary,facts}
    } finally {
        await Promise.all(scratch.map(path=>unlink(path)))
    }
}

async function main() {
    const [op,directory]=process.argv.slice(2)
    check(['prepare','build','preflight'].includes(op) && typeof directory==='string' && isAbsolute(directory) &&
        (await lstat(directory)).isDirectory(),'invalid_job')
    const input=join(directory,'input.json')
    const info=await lstat(input)
    check(info.isFile() && info.size<=32*1048576,'invalid_job')
    const job=JSON.parse(await readFile(input,'utf8'))
    if(op==='preflight') return (await import('./worker-check.mjs')).preflight(job,'builder',directory)
    return op==='prepare'?prepare(directory,job):build(directory,job)
}

process.umask(0o077)
try {
    console.log(JSON.stringify(await main()))
} catch(err) {
    const error=messages.has(err?.message)?err.message:
        err?.message==='incomplete'?'invalid_photo':err?.message==='invalid_root'?'invalid_draft':'invalid_job'
    console.log(JSON.stringify({error,message:messages.get(error)}))
    process.exitCode=1
}
