// Test fixture adapter only. Production trust must never come from a media folder.
import {createHash} from 'node:crypto'
import {openAsBlob} from 'node:fs'
import {readFile} from 'node:fs/promises'
import {createInterface} from 'node:readline'
import {join} from 'node:path'
import {readAlbum} from '../assets/vp3m/reader.mjs'
async function compare(dir) {
    const input=name=>readFile(join(dir,name))
    const file=await openAsBlob(join(dir,'media.vp3'))
    const album=await readAlbum(file,{
        root:await input('root'),snapshot:await input('snapshot.vp3t'),backup:await input('backup.vp3b'),
        secret:(await input('secret')).toString('ascii'),
        // Installed Node reader uses the native incremental provider. The
        // browser regression and comparison below also exercise the web adapter.
        hash:()=>createHash('sha256')
    })
    console.log(JSON.stringify(album.info))
}
if(process.argv[2]==='--stream'){
    for await (const dir of createInterface({input:process.stdin,crlfDelay:Infinity})) await compare(dir)
} else await compare(process.argv[2])
