// Archive public reader code and public trust material only. The sealed
// edition, matching portable backup and separate secret are local user input.
import {createHash} from 'node:crypto'
import {readFile,writeFile} from 'node:fs/promises'
import {join} from 'node:path'

export async function writeReview(directory,edition) {
    if (!/^[0-9a-f]{32}$/.test(edition)) throw Error('invalid_job')
    const sources={}
    for(const name of ['wire','noble-edwards','trust','owner','media','schema','stream-hash','reader']) {
        const file=name+'.mjs'
        const bytes=await readFile(new URL('../../assets/vp3m/'+file,import.meta.url))
        sources[file]=bytes.toString('base64')
    }
    const root=await readFile(join(directory,'root'),'base64')
    const snapshot=await readFile(join(directory,'snapshot.vp3t'),'base64')
    // HTML normalizes CRLF before checking the inline script hash.
    const script='('+review.toString().replace(/\r\n?/g,'\n')+')('+JSON.stringify({edition,sources,root,snapshot})+')'
    const hash=createHash('sha256').update(script).digest('base64')
    const html=page.replace('SCRIPT_HASH',hash).replace('REVIEW_SCRIPT',()=>script)
    await writeFile(join(directory,'review.html'),html,{mode:0o600,flag:'wx'})
}

function review(input) {
    const el=id=>document.getElementById(id)
    const unpack=v=>Uint8Array.from(atob(v),c=>c.charCodeAt(0))
    const key=v=>Array.from(v,n=>n.toString(16).padStart(2,'0')).join('')
    function add(parent,type,content) {
        const node=document.createElement(type)
        node.textContent=content
        parent.append(node)
        return node
    }
    async function reader() {
        const urls={}
        for(const [name,source] of Object.entries(input.sources)) {
            const code=new TextDecoder().decode(unpack(source)).replace(/from '\.\/([a-z-]+\.mjs)'/g,(_,file)=>"from '"+urls[file]+"'")
            urls[name]=URL.createObjectURL(new Blob([code],{type:'text/javascript'}))
        }
        try { return (await import(urls['reader.mjs'])).readAlbum }
        finally { Object.values(urls).forEach(url=>URL.revokeObjectURL(url)) }
    }

    const player=el('player'),status=el('status'),tracks=el('tracks'),tabs=el('tabs'),panel=el('panel')
    let epoch=0,generation=0,tabVersion=0,audioURL=null,readAlbum
    const photos=[]
    player.onplay=()=>panel.querySelector('video')?.pause()
    function cleanPanel() {
        tabVersion++
        for(const video of panel.querySelectorAll('video')) {
            video.pause()
            video.removeAttribute('src')
            video.load()
        }
        panel.replaceChildren()
        while(photos.length) URL.revokeObjectURL(photos.pop())
    }
    function cleanPlayer() {
        generation++
        player.pause()
        player.removeAttribute('src')
        player.load()
        if(audioURL) URL.revokeObjectURL(audioURL)
        audioURL=null
    }
    function reset() {
        epoch++
        cleanPlayer()
        cleanPanel()
        for(const node of [tracks,tabs,el('title'),el('artist'),el('now'),el('clip')]) node.replaceChildren()
        el('album-view').hidden=true
        el('inputs').open=true
        status.textContent='Choose the matching files and enter your test secret.'
    }
    function press(node) {
        for(const item of node.parentNode.children) item.setAttribute('aria-pressed',String(item===node))
    }

    function display(opened) {
        const {edition,facts}=opened.content
        const release=edition[5],assets=new Map(edition[8].map(a=>[key(a[0]),a]))
        el('title').textContent=release[0]
        el('artist').textContent=release[1]+' · '+edition[4]
        const read=id=>opened.readTab(key(id))
        async function select(track,index,button) {
            cleanPlayer()
            cleanPanel()
            const current=generation
            press(button)
            el('now').textContent=[track[5],track[6]].filter(Boolean).join(' · ')
            const clip=el('clip')
            clip.textContent='Loading audio…'
            tabs.replaceChildren()
            function tab(label,render) {
                const btn=add(tabs,'button',label)
                btn.onclick=async ()=>{
                    cleanPanel()
                    const version=tabVersion
                    press(btn)
                    const area=add(panel,'section','')
                    try { await render(area,version) }
                    catch { if(version===tabVersion) area.textContent='This section could not be verified.' }
                }
            }
            for(const [,label,,asset] of track[8]) tab(label,async area=>{
                const value=await read(asset)
                if(Array.isArray(value)) {
                    const rate=assets.get(key(track[7]))[4][0]
                    for(const [start,end,line] of value) add(area,'p',
                        (start/rate).toFixed(3)+' – '+(end/rate).toFixed(3)+' s · '+line)
                } else add(area,'p',value)
            })
            if(release[7]) tab('Liner notes',async area=>add(area,'p',await read(release[7])))
            if(release[8].length) tab('Details',area=>{
                for(const [name,value] of release[8]) { add(area,'h3',name); add(area,'p',value) }
            })
            for(const [type,label,language,list] of edition[7]) tab(label,async (area,version)=>{
                if(language) area.lang=language
                if(type==='custom') {
                    for(const [name,value] of list) { add(area,'h3',name); add(area,'p',value) }
                    return
                }
                if(type==='video') {
                    const clip=await read(list)
                    if(version!==tabVersion) return
                    const [, , ,alt,cues]=assets.get(key(list))[4]
                    const film=add(area,'video','')
                    film.controls=film.playsInline=true
                    film.setAttribute('aria-label',alt)
                    film.src=URL.createObjectURL(clip)
                    photos.push(film.src)
                    film.onplay=()=>player.pause()
                    film.onerror=()=>{if(version===tabVersion) add(area,'p','Use a device with H.264 and AAC support.')}
                    add(area,'p',alt)
                    const caption=add(area,'p','')
                    film.ontimeupdate=()=>{
                        const time=film.currentTime*1000
                        caption.textContent=cues.find(([a,b])=>a<=time&&time<b)?.[2]||''
                    }
                    for(const [a,b,line] of cues) add(area,'p',(a/1000)+' – '+(b/1000)+' s · '+line)
                    return
                }
                if(type!=='photos') return add(area,'p',await read(list))
                for(const id of list) {
                    const file=await read(id)
                    if(version!==tabVersion) return
                    const [, ,alt,caption]=assets.get(key(id))[4]
                    const figure=add(area,'figure','')
                    const img=add(figure,'img','')
                    img.alt=alt
                    img.loading='lazy'
                    img.src=URL.createObjectURL(file)
                    photos.push(img.src)
                    if(caption) add(figure,'figcaption',caption)
                }
            })
            tab('Recording',area=>{
                add(area,'h3','Signed statements')
                add(area,'p','These test records describe sources and render history. They do not certify a human performance.')
                const origin=edition[9].find(row=>key(row[3])===key(track[7]))
                for(const f of facts) {
                    if(![4,5,6].every((n,i)=>key(f[n])===key(track[[1,2,7][i]]))) continue
                    add(area,'h3',[f[12],f[13]].filter(Boolean).join(' · '))
                    add(area,'p',[f[14],new Date(f[16]*1000).toISOString().slice(0,10),...f[17]].join(' · '))
                    const part=f[8] && origin[6].find(row=>key(row[0])===key(f[8]))
                    if(part && part[9].length) add(area,'p',part[9].join(' · '))
                }
            })
            tabs.firstElementChild.click()
            try {
                // Limit the private audition to complete MP3 frames. All
                // bytes, including those beyond the clip, were verified.
                const [, ,size,,detail]=assets.get(key(track[7]))
                const cap=12*1048576
                const end=size<=cap?size:detail[5].filter(row=>row[1]<=cap).at(-1)[1]
                let count=0
                const pieces=[]
                for await(const {data} of opened.audioFrom(opened.info.order[index],0)) {
                    if(current!==generation) return
                    const part=data.subarray(0,end-count)
                    pieces.push(part)
                    count+=part.length
                    if(count===end) break
                }
                if(current!==generation) return
                audioURL=URL.createObjectURL(new Blob(pieces,{type:'audio/mpeg'}))
                player.src=audioURL
                clip.textContent=end===size?'Private preview':'Opening excerpt only · 12 MiB preview limit'
            } catch { if(current===generation) clip.textContent='Audio is unavailable. Reopen the original copy.' }
        }
        for(const [index,track] of edition[6].entries()) {
            const btn=add(tracks,'button',String(index+1).padStart(2,'0')+'   '+[track[5],track[6]].filter(Boolean).join(' · '))
            btn.onclick=()=>select(track,index,btn)
        }
        el('album-view').hidden=false
        el('inputs').open=false
        tracks.firstElementChild.click()
        const count=tracks.children.length
        status.textContent='Verified · '+count+(count===1?' track':' tracks')+' · '+assets.size+' assets'
    }

    el('pin').textContent=input.edition
    for(const field of ['album','backup','secret']) el(field).oninput=reset
    el('close').onclick=()=>{
        for(const field of ['album','backup','secret']) el(field).value=''
        reset()
    }
    el('open').onclick=async ()=>{
        reset()
        const start=epoch
        const file=el('album').files[0],backup=el('backup').files[0],secret=el('secret').value.trim()
        if(!file || !backup || !secret || backup.size>512) return
        el('secret').value=''
        status.textContent='Checking the complete edition…'
        try {
            if(!crypto.subtle) throw Error()
            readAlbum??=await reader()
            const opened=await readAlbum(file,{root:unpack(input.root),snapshot:unpack(input.snapshot),
                backup:new Uint8Array(await backup.arrayBuffer()),secret})
            if(start!==epoch) return
            if(opened.info.status!=='usable' || key(opened.content.edition[2])!==input.edition ||
                opened.info.evidenceUnavailable.length) {
                status.textContent=opened.info.status==='locked'?'Locked. Check the backup and secret.':
                    'Unable to verify this copy. Check the edition and original files.'
                return
            }
            display(opened)
        } catch {
            if(start!==epoch) return
            reset()
            status.textContent='Open this page from disk in a current desktop browser with Web Crypto support.'
        }
    }
}

const page=`<!doctype html>
<html lang="en">
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta http-equiv="Content-Security-Policy" content="default-src 'none'; script-src 'sha256-SCRIPT_HASH' blob:; style-src 'unsafe-inline'; img-src blob:; media-src blob:; connect-src 'none'; base-uri 'none'; form-action 'none'">
<title>Offline review · VP3 Builder</title>
<style>
:root{color-scheme:dark;--accent:#caf682;--dim:#acb3be;--rule:#363b41}
*{box-sizing:border-box}
body{margin:0;background:#111315;color:#f4f6f8;font:16px/1.5 system-ui,sans-serif;overflow-wrap:anywhere}
main{margin:3vh auto;width:min(960px,92%)}
header,footer,.row{display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:12px}
header,footer{padding:18px 0}
header{border-bottom:1px solid var(--rule)}
header b{letter-spacing:-.04em;font-size:20px}
header small,#status{color:var(--accent)}
small,footer,p,label{color:var(--dim)}
code{font-size:12px}
h1{font-size:clamp(32px,6vw,54px);line-height:1.05;letter-spacing:-.045em;margin:24px 0 8px}
h2,h3{font-size:19px;margin:0}
summary,button{cursor:pointer;font-weight:600}
summary{font-size:17px}
button,input{border-radius:10px;padding:12px 14px;font:inherit;color:inherit;border:1px solid var(--rule);background:#24282c}
input{display:block;width:100%;margin-top:6px}
input[type=file]{font-size:14px}
button[aria-pressed=true],#open{background:var(--accent);color:#192308;font-weight:650}
button:hover,button:focus-visible{border-color:var(--accent)}
details,article{background:#1b1e21;padding:20px;border:1px solid var(--rule);border-radius:16px;margin:20px 0}
p{margin:6px 0 14px}
label{font-size:14px}
.fields,.layout{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:16px;margin-top:16px;align-items:end}
.layout{grid-template-columns:minmax(0,2fr) minmax(0,3fr);align-items:start}
#tracks button{width:100%;text-align:left;margin:4px 0;white-space:pre-wrap}
#tabs{display:flex;gap:7px;flex-wrap:wrap;margin:18px 0}
#tabs button{font-size:14px;padding:8px 12px}
audio,img,video{display:block;width:100%;margin:14px 0 4px}
#panel p,figcaption{white-space:pre-wrap;color:#d8dce2}
figure{margin:14px 0}
footer{font-size:14px;border-top:1px solid var(--rule);margin-top:25px}
@media(max-width:640px){.fields,.layout{grid-template-columns:minmax(0,1fr)}main{margin-top:0}article,details{padding:14px}}
</style>
<main>
<header><b>VP3 Builder</b><small>OFFLINE REVIEW &nbsp; / &nbsp; TEST COPY</small></header>
<details id="inputs" open>
<summary>Open your test edition</summary>
<p>Select the exported album and backup. Paste the secret from your separate text file. Everything stays on this device.</p>
<div class="fields">
<label>Album (.vp3)<input id="album" type="file" accept=".vp3"></label>
<label>Backup (.vp3b)<input id="backup" type="file" accept=".vp3b"></label>
<label>Test secret<input id="secret" type="password" autocomplete="off" spellcheck="false"></label>
<button id="open">Open edition</button>
</div>
</details>
<div role="status" id="status">Ready to verify the album.</div>
<div id="album-view" hidden>
<h1 id="title"></h1><p id="artist"></p>
<div class="layout">
<nav id="tracks" aria-label="Tracks"></nav>
<article>
<h2 id="now"></h2>
<audio id="player" controls controlslist="nodownload" preload="metadata"></audio>
<small id="clip"></small>
<nav id="tabs" aria-label="Sections"></nav>
<div id="panel"></div>
</article>
</div>
</div>
<footer><span>Private edition &nbsp;<code id="pin"></code></span><button id="close">Close and clear</button></footer>
</main>
<script>REVIEW_SCRIPT</script>
</html>`
