// Private Phase 5 tests. Node 24, disposable test owner and silent MPEG frames.
// node tests/vp3m-ranges.mjs ../stoneward [--large /private/test-editions]
import assert from 'node:assert/strict'
import {createHash,randomBytes} from 'node:crypto'
import {createServer} from 'node:http'
import {once} from 'node:events'
import {createReadStream,openAsBlob} from 'node:fs'
import {mkdtemp,mkdir,open,readFile,rm} from 'node:fs/promises'
import {tmpdir} from 'node:os'
import {join,resolve} from 'node:path'
import {pathToFileURL} from 'node:url'
import {BLOCK,ENVELOPE,encode,hex} from '../assets/vp3m/wire.mjs'
import {newDeviceKey} from '../assets/vp3m/owner.mjs'
import {reviewIssuer} from '../tools/vp3m/edition-test-issuer.mjs'

const id=()=>randomBytes(16), hash=()=>createHash('sha256')
const base=await mkdtemp(join(tmpdir(),'vp3-range-'))
const local=new URL('../assets/vp3m/',import.meta.url)
const readers=[local]
if(process.argv[2] && !process.argv[2].startsWith('--')) {
    readers.push(pathToFileURL(resolve(process.argv[2],'assets/vp3m')+'/'))
}

async function example(frames) {
    const dir=join(base,String(frames))
    await mkdir(dir)
    const issuer=await reviewIssuer('test')
    const audio=id(),notes=id(),lyrics=id(),content=id(),revision=id(),evidence=id()
    const frame=Buffer.alloc(960)
    frame.set([255,251,228,0])
    const segment=Buffer.alloc(960*1000,frame)
    const sink=await open(join(dir,'silence.mp3'),'wx',0o600)
    const digest=hash(),seeks=[]
    try {
        for(let n=0;n<frames;n+=1000) {
            const piece=segment.subarray(0,Math.min(1000,frames-n)*960)
            digest.update(piece)
            await sink.writeFile(piece)
        }
    } finally { await sink.close() }
    for(let n=0;n<frames;n+=400) seeks.push([n,n*960])
    const bytes=frames*960, sum=digest.digest()
    const assets=[[audio,'mp3',bytes,sum,[48000,2,frames,211,27,seeks]]]
    const sources=new Map([[hex(audio),await openAsBlob(join(dir,'silence.mp3'))]])
    function add(key,type,data) {
        assets.push([key,type,data.length,hash().update(data).digest(),null])
        sources.set(hex(key),new Blob([data]))
    }
    const text='Private review only\n'.repeat(20)
    const cues=[[1,2,'First'],[30,400,'Second']]
    add(notes,'text',Buffer.from(text))
    add(lyrics,'cues',encode(cues))
    const fact=issuer.fact([content,revision,audio,sum,null,null,null,'declared','mix',
        'Test credit','declaration','1.0',123,['Timing unknown']])
    add(evidence,'fact',fact.bytes)
    const release=['Local fixture','Test credit',null,null,'en',0,null,notes,[]]
    const tracks=[1,2,3].map(n=>[id(),content,revision,1,n,'Silence',null,audio,
        n===3 ? [['lyrics','Cues','en',lyrics]] : []])
    const part=[id(),id(),'mix','unknown','unknown',null,null,[],null,['unknown']]
    const origin=[1,content,revision,audio,'unknown',tracks.map(t=>t[0]),[part]]
    const inventory=['album',release,tracks,[],assets,[origin],[[fact.statement,evidence]]]
    const sealed=await issuer.seal(dir,inventory,sources)
    const file=await openAsBlob(join(dir,'media.vp3'))
    const input=name=>readFile(join(dir,name))
    const options={root:await input('root'),snapshot:await input('snapshot.vp3t'),
        backup:await input('backup.vp3b'),secret:(await input('secret')).toString()}
    return {file,options,bytes,frames,text,cues,notes:hex(notes),lyrics:hex(lyrics),
        asset:hex(audio),etag:'"'+sealed.digest+'"'}
}

async function behavior(reader,rangeSource,ex) {
    const {file,options,bytes,frames,asset,text,cues,notes,lyrics,etag}=ex
    const {factory,mediaStart}=await reader.headerOf(file)
    class Counted extends Blob {
        calls=[]
        slice(start,end) { this.calls.push([start,end]); return super.slice(start,end) }
    }
    const local=new Counted([new Uint8Array(await file.arrayBuffer())])
    const device={key:await newDeviceKey(),player:id()}
    const quick=await reader.openAlbum(local,{...options,device})
    assert.equal(quick.info.status,'provisional')
    assert.equal(quick.local,undefined)
    assert.equal(quick.content.facts.length,0)
    assert.deepEqual(local.calls,[[0,48],[48,mediaStart],[factory,file.size]])
    assert.equal((await reader.openAlbum(file.slice(0,factory),options)).info.status,'claim_needed')
    assert.equal((await reader.openAlbum(file,{...options,secret:id().toString('hex')})).info.status,'locked')
    assert.equal((await reader.openAlbum(file,{...options,root:null})).info.status,'trust_required')
    assert.equal(await quick.readTab(notes),text)
    assert.deepEqual(await quick.readTab(lyrics),cues)
    await assert.rejects(()=>quick.readTab(asset))
    const [first,,repeat]=quick.info.order
    assert.notEqual(first,repeat)
    const info=quick.track(first)
    assert.equal(info.samples,frames*1152-211-27)
    assert.equal(info.duration,info.samples/48000)
    assert.equal(info.bytes,bytes)
    assert.equal(info.asset,asset)
    assert.deepEqual(quick.track(repeat),info)
    info.detail[5][0][1]=1
    quick.content.edition[8][0][4][5][0][1]=1
    assert.equal(quick.track(first).detail[5][0][1],0)
    const pos=BLOCK*2-2
    const before=local.calls.length
    const edge=await quick.audioRange(repeat,pos,pos+8)
    assert.equal(local.calls.length,before+2)
    assert.equal(edge.length,8)
    assert.deepEqual(edge,await quick.audioRange(first,pos,pos+8))
    for (const [start,end] of [[-1,1],[0,0],[0,1.5],[0,bytes+1],[0,8*BLOCK+1]]) {
        await assert.rejects(quick.audioRange(first,start,end),/capacity/)
    }
    const nearEnd=await quick.audioFrom(repeat,info.samples-1).next()
    assert.equal(nearEnd.value.samples,1)
    assert.equal(nearEnd.value.data[0],255)
    const [verified,again]=await Promise.all([quick.verify(),quick.verify()])
    assert.equal(verified,again)
    assert.equal(verified.info.status,'usable')
    assert.equal(verified.content.facts.length,1)
    assert.deepEqual(verified.info.cues[lyrics],cues)
    assert(verified.local.grant)
    async function altered(offset) {
        const changed=new Uint8Array(await local.slice(offset,offset+1).arrayBuffer())
        changed[0]^=1
        return new Blob([local.slice(0,offset),changed,local.slice(offset+1)])
    }
    const stop=new AbortController()
    const stale=await reader.openAlbum(local,{...options,signal:stop.signal})
    const beforeCancel=local.calls.length
    const pending=stale.verify()
    stop.abort()
    assert.equal((await pending).info.status,'range_cancelled')
    assert(local.calls.length<=beforeCancel+1)
    await assert.rejects(stale.audioFrom(first).next(),/range_cancelled/)
    const badAudio=await reader.openAlbum(await altered(mediaStart+BLOCK+16),options)
    assert.equal(badAudio.info.status,'provisional')
    const stream=badAudio.audioFrom(first)
    assert.equal((await stream.next()).value.data.length,BLOCK)
    await assert.rejects(stream.next(),/incomplete/)
    await assert.rejects(badAudio.audioRange(repeat,0,10),/incomplete/)
    const damagedReport=await badAudio.verify()
    assert.equal(damagedReport.info.status,'incomplete')
    assert.deepEqual(damagedReport.info.damaged,[asset])
    assert.equal(damagedReport.content.facts.length,0)
    assert.equal(await damagedReport.readTab(notes),text)
    const late=await reader.openAlbum(await altered(mediaStart+2*(BLOCK+16)),options)
    assert.equal((await late.verify()).info.status,'incomplete')
    await assert.rejects(late.audioFrom(first).next(),/incomplete/)
    const badIndex=await reader.openAlbum(await altered(54),options)
    assert.equal(badIndex.info.status,'invalid')
    console.log('PASS private fast open, deferred full check, cue and fact validation, shared asset damage and bounded seeking')

    const unit=verified.info.unit
    const url='/vp3-claim.php?unit='+unit+'&name=media.vp3'
    const previous=globalThis.fetch
    globalThis.location={href:'https://private.example.test/vp3-player.php'}
    let mode='',requests=[]
    globalThis.fetch=async (href,params)=>{
        assert.equal(new URL(href).origin,'https://private.example.test')
        assert.equal(params.redirect,'error')
        assert.equal(params.mode,'same-origin')
        assert.equal(params.referrerPolicy,'no-referrer')
        assert.equal(params.cache,'no-store')
        const [,left,right]=params.headers.Range.match(/^bytes=(\d+)-(\d+)$/)
        const start=Number(left),end=Number(right)+1
        requests.push([start,end])
        if (start) assert.equal(params.headers['If-Range'],etag)
        const headers={'Content-Length':String(end-start),'Content-Range':'bytes '+start+'-'+(end-1)+'/'+file.size,'ETag':etag}
        if (mode==='etag') headers.ETag='"'+'0'.repeat(64)+'"'
        if (mode==='range') headers['Content-Range']='bytes 1-2/'+file.size
        if (mode==='encoding') headers['Content-Encoding']='gzip'
        if (mode==='offline') throw Error('offline')
        const body=file.slice(start,end-(mode==='truncated'?1:0))
        return new Response(body,{headers,status:typeof mode==='number'?mode:206})
    }
    try {
        for(const bad of ['https://elsewhere.test'+url,url+'&secret=x',url+'#fragment',url+'&name=media.vp3','/track.mp3']) {
            await assert.rejects(rangeSource(bad),/range_unavailable/)
        }
        assert.equal(requests.length,0)
        const src=await rangeSource(url)
        const online=await reader.openAlbum(src,options)
        assert.equal(online.info.status,'provisional')
        assert.equal(src.bytesRead,mediaStart+ENVELOPE)
        assert.equal(src.requests,3)
        assert.deepEqual(await online.audioRange(repeat,pos,pos+8),edge)
        assert.equal(src.bytesRead,mediaStart+ENVELOPE+2*(BLOCK+16))
        assert.equal((await online.verify()).info.status,'usable')
        for(const [bad,status] of [[200,'range_changed'],[409,'range_changed'],[412,'range_changed'],
            [416,'range_changed'],[403,'range_expired'],[401,'range_expired'],
            ['etag','range_changed'],['truncated','range_changed'],['offline','range_unavailable'],
            ['range','range_changed'],['encoding','range_changed']]) {
            mode=''
            const source=await rangeSource(url)
            mode=bad
            assert.equal((await reader.openAlbum(source,options)).info.status,status)
            const count=requests.length
            await assert.rejects(source.slice(0,1).arrayBuffer(),new RegExp(status))
            assert.equal(requests.length,count)
        }
        mode=''
        const abort=new AbortController()
        const cancelled=await rangeSource(url,{signal:abort.signal})
        abort.abort()
        assert.equal((await reader.openAlbum(cancelled,options)).info.status,'range_cancelled')
        const active=await reader.openAlbum(await rangeSource(url),options)
        mode=403
        await assert.rejects(active.audioFrom(first).next(),/range_expired/)
        const calls=requests.length
        const restored=await reader.openAlbum(file,options)
        assert.equal((await restored.audioFrom(first).next()).value.data.length,BLOCK)
        assert.equal(requests.length,calls)
        console.log('PASS pinned 206 reads, wrong range, drift, expiry, abort, no fallback and explicit local restore')
    } finally {
        globalThis.fetch=previous
        delete globalThis.location
    }
}

// Exercise the existing large synthetic fixtures from vp3-player-fixture.mjs.
// These timings isolate the reader. Decoding and physical sound are separate.
async function measure({reader,rangeSource,site},file,options,url) {
    for(const transport of ['file','loopback']) {
        const started=[],seeks=[]
        let prefix,range
        class Metered extends Blob {
            size=file.size
            bytesRead=0
            slice(start,end) { this.bytesRead+=end-start; return file.slice(start,end) }
        }
        for(let trial=0;trial<30;trial++) {
            const start=performance.now()
            const counted=transport==='file'?new Metered():await rangeSource(url)
            const opened=await reader.openAlbum(counted,options)
            assert.equal(opened.info.status,'provisional')
            prefix=counted.bytesRead
            const occurrence=opened.info.order[1]
            const track=opened.track(occurrence)
            assert.equal((await opened.audioFrom(occurrence).next()).value.data[0],255)
            started.push(performance.now()-start)
            const before=counted.bytesRead,seekStart=performance.now()
            await opened.audioFrom(occurrence,Math.floor((.5+trial/100)*track.samples)).next()
            seeks.push(performance.now()-seekStart)
            range=counted.bytesRead-before
            assert(prefix<512*1024 && range<=BLOCK+16)
        }
        const p95=times=>times.sort((a,b)=>a-b)[28].toFixed(2)
        console.log('PASS Node',site,transport,file.size,'bytes, 30 starts, authenticated open',
            prefix,'bytes, seek',range,'bytes, p95 first verified block',p95(started),'ms, p95 sought block',p95(seeks),'ms')
    }
}

async function benchmark(dir,implementations) {
    const input=name=>readFile(join(dir,name))
    const media=join(dir,'media.vp3'),file=await openAsBlob(media)
    const options={root:await input('root'),snapshot:await input('snapshot.vp3t'),
        backup:await input('backup.vp3b'),secret:(await input('secret')).toString()}
    const digest=hash()
    for await(const piece of createReadStream(media)) digest.update(piece)
    const tag='"'+digest.digest('hex')+'"'
    const path='/vp3-claim.php?unit='+(await input('unit')).toString()+'&name=media.vp3'
    const server=createServer((req,res)=>{
        const range=req.headers.range?.match(/^bytes=(\d+)-(\d+)$/)
        const start=Number(range?.[1]),end=Number(range?.[2])
        if(req.method!=='GET' || req.url!==path || !range || start>end || end>=file.size ||
            (start!==0 && req.headers['if-range']!==tag)) {
            res.writeHead(416).end()
            return
        }
        res.writeHead(206,{
            'Content-Range':'bytes '+start+'-'+end+'/'+file.size,'Content-Length':end-start+1,ETag:tag
        })
        createReadStream(media,{start,end}).pipe(res)
    })
    server.listen(0,'127.0.0.1')
    await once(server,'listening')
    globalThis.location={href:'http://127.0.0.1:'+server.address().port+'/vp3-player.php'}
    try {
        for(const impl of implementations) {
            const {directory}=await impl.reader.headerOf(file)
            const offset=48+directory
            const byte=new Uint8Array(await file.slice(offset,offset+1).arrayBuffer())
            byte[0]^=1
            const damaged=new Blob([file.slice(0,offset),byte,file.slice(offset+1)])
            assert.equal((await impl.reader.openAlbum(damaged,options)).info.status,'invalid')
            console.log('PASS',impl.site,'rejected changed seal on',directory,'byte index')
            await measure(impl,file,options,path)
        }
    } finally {
        server.close()
        delete globalThis.location
    }
}

try {
    const small=await example(3200)
    const implementations=[]
    for(const url of readers) {
        const reader=await import(new URL('reader.mjs',url))
        const {rangeSource}=await import(new URL('range-source.mjs',url))
        const site=url.pathname.split('/').at(-4)
        console.log('Testing',site)
        await behavior(reader,rangeSource,small)
        implementations.push({reader,rangeSource,site})
    }
    const arg=process.argv.indexOf('--large')
    if(arg!==-1) {
        for(const size of ['118','255']) await benchmark(join(process.argv[arg+1],size),implementations)
    }
} finally { await rm(base,{recursive:true,force:true}) }
