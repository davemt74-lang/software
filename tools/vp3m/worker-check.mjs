// Loaded only by the actual CLI entry points. Exercise the isolated job
// volume and the installed codec without touching any owner or issuer state.
import {link,readFile,rename,writeFile} from 'node:fs/promises'
import {join} from 'node:path'
import {spawnSync} from 'node:child_process'

export async function preflight(job,role,dir) {
    if(job?.environment!=='test'||job.role!==role||!/^[a-f0-9]{32}$/.test(job.challenge)
        || Number(process.versions.node.split('.')[0])<24) throw Error('invalid_job')
    if(role==='builder') {
        const run=(args,input)=>{
            const r=spawnSync('ffmpeg',['-nostdin','-v','error','-xerror','-protocol_whitelist','pipe',...args],
                {input,timeout:2500,maxBuffer:131072,killSignal:'SIGKILL'})
            if(r.status!==0||!r.stdout?.length) throw Error('codec_failed')
            return r.stdout
        }
        const packet=run(['-f','s16le','-ar','44100','-ac','1','-i','pipe:0','-c:a','libmp3lame',
            '-reservoir','0','-f','mp3','pipe:1'],Buffer.alloc(16384))
        if(run(['-f','mp3','-i','pipe:0','-f','s16le','pipe:1'],packet).length<16384) throw Error('codec_failed')
    }
    const first=join(dir,'output.tmp'),last=join(dir,'checked')
    await writeFile(first,job.challenge,{flag:'wx',mode:0o600})
    await link(first,join(dir,'linked'))
    await rename(first,last)
    if(await readFile(last,'ascii')!==job.challenge) throw Error('invalid_job')
    return {protocol:1,role,challenge:job.challenge}
}
