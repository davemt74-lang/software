// Archive the tested reader with two freshly generated disposable control files.
// No user paths, live trust, signing keys or imported media in the archive.
import {readFile,writeFile} from 'node:fs/promises'
import {join} from 'node:path'
import {createHash} from 'node:crypto'
import {fileURLToPath} from 'node:url'

export async function archive(dir,peer,destination) {
    const here=fileURLToPath(new URL('../assets/vp3m/',import.meta.url))
    const sources={}
    for (const file of ['wire','noble-edwards','trust','owner','media','schema','stream-hash','reader']) {
        const name=file+'.mjs'
        const source=await readFile(join(here,name))
        if (!source.equals(await readFile(join(peer,'assets/vp3m',name)))) throw Error('Readers differ')
        sources[name]=source.toString('base64')
    }
    const albums=[]
    for (const [title,name] of [['VP3','vp3-2'],['Stoneward','stoneward-3']]) {
        const input=field=>readFile(join(dir,name,field))
        const media=await input('media.vp3')
        albums.push({title,bytes:media.length,sha:createHash('sha256').update(media).digest('hex'),
            data:media.toString('base64'),root:(await input('root')).toString('base64'),
            snapshot:(await input('snapshot.vp3t')).toString('base64'),
            backup:(await input('backup.vp3b')).toString('base64'),secret:(await input('secret')).toString('ascii')})
    }
    const template=await readFile(new URL('./vp3m-archive.html',import.meta.url),'utf8')
    await writeFile(destination,template.replace('/* TEST_INPUT */null',JSON.stringify({sources,albums})),
        {flag:'wx',mode:0o600})
}
