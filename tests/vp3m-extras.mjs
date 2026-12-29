// Public decoders on both platforms, isolated synthetic color and digital silence.
import {spawnSync} from 'node:child_process'
import assert from 'node:assert/strict'
import {resolve} from 'node:path'
import {pathToFileURL} from 'node:url'
import {mkdtemp,readFile,rm} from 'node:fs/promises'
import {tmpdir} from 'node:os'
import {testVideo} from './vp3-extra-fixture.mjs'
import * as local from '../assets/vp3m/media.mjs'

const remote=await import(pathToFileURL(resolve(process.argv[2],'assets/vp3m/media.mjs')))
const tmp=await mkdtemp(resolve(tmpdir(),'vp3-check-film-'))
let cases=0
try {
    const path=resolve(tmp,'pattern.mp4')
    const ffmpeg=spawnSync('ffmpeg',['-v','error','-nostdin','-f','lavfi','-i','color=c=teal:s=32x32:r=2:d=1',
        '-f','lavfi','-i','anullsrc=r=48000:cl=stereo:d=1','-c:v','libx264','-c:a','aac','-profile:v','baseline',
        '-pix_fmt','yuv420p','-map_metadata','-1','-metadata','comment=PRIVATE_TEST_ONLY','-movflags','+faststart',path])
    assert.equal(ffmpeg.status,0,String(ffmpeg.stderr))
    const input=await readFile(path)
    assert(input.includes('PRIVATE_TEST_ONLY'))
    for(const reader of [local,remote]) {
        const details=[32,32,1000,'Solid color',[[0,900,'Teal']]]
        const read=(data,detail=details)=>reader.validateMedia([null,'mp4',data.length,null,detail],data)
        const refuse=async bytes=>{
            await assert.rejects(read(bytes),/incomplete/)
            cases++
        }
        await read(testVideo())
        await refuse(input)
        const output=Buffer.from(input)
        assert.deepEqual(reader.inspectVideo(output,true),[32,32,1000])
        assert(!output.includes('PRIVATE_TEST_ONLY'))
        await read(output)
        const decoded=spawnSync('ffmpeg',['-nostdin','-v','error','-xerror','-protocol_whitelist','pipe',
            '-f','mov','-i','pipe:0','-map','0:v:0','-map','0:a:0','-f','null','pipe:1'],{input:output})
        assert.equal(decoded.status,0,String(decoded.stderr))
        for(const bad of [output.subarray(1),output.subarray(0,-1),Buffer.concat([output,Buffer.of(0)])]) await refuse(bad)
        await assert.rejects(read(output,[32,31,1000,'Wrong size',[]]),/incomplete/)
        for(const [name,offset,value] of [
            ['ftyp',4,'qt  '],['ftyp',-1,0],['moov',0,'moof'],['url ',7,0],['url ',0,'urn '],
            ['dref',11,2],['avcC',5,101],['avcC',7,55],['stsd',11,2],['mdat',0,'uuid'],
            ['stco',12,255],['stsc',15,0],['stsz',16,255],['mp4a',0,'ac-3'],['esds',8,9],
            ['mvhd',4,1],['tkhd',11,1],['free',4,42]
        ]) {
            const bytes=Buffer.from(output),at=bytes.indexOf(name)
            assert(at>0,name)
            if(typeof value==='string') bytes.write(value,at+offset)
            else bytes[at+offset]=value
            assert(!output.equals(bytes),name)
            await refuse(bytes)
        }
    }
    console.log('PASS silent H.264 and H.264/AAC, FFmpeg decode, metadata stripping and',cases,'malformed container rejections')
} finally {
    await rm(tmp,{force:true,recursive:true})
}
