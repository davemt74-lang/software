// Album content is data. The reader controls every element and interaction.
import {artistDestination} from '../vp3m/schema.mjs'
import {hex} from '../vp3m/wire.mjs'

function add(node,tag,value='',css='') {
    const el=document.createElement(tag)
    el.textContent=value
    if(css) el.className=css
    node.append(el)
    return el
}
export function theme(edition) {
    const rows=edition[7].find(row=>row[0]==='custom' && row[1]==='Album notes')?.[3]
    const choice=rows?.find(row=>row[0]==='Theme')?.[1]
    document.body.dataset.albumTheme=choice==='Amber'?'amber':choice==='Ink'?'ink':'studio'
}

const available=(valid,s)=>valid() && s.full?.info.status==='usable' && !document.hidden &&
    !document.body.classList.contains('masked')
export function albumNotes(s,panel,fields,valid) {
    for(const [name,text] of fields) {
        if(name==='Theme') continue
        add(panel,'h3',name)
        if(name==='Artist link') {
            const target=artistDestination(text)
            if(!target) {add(panel,'p','External address unavailable.');continue}
            add(panel,'p',target.href,'address')
            if(!s.full || s.full.info.status!=='usable') {
                add(panel,'p','Verify the album before opening an external site.')
                continue
            }
            const allow=add(panel,'button','Review external link','outline')
            allow.onclick=()=>{
                if(!available(valid,s)) return
                allow.remove()
                add(panel,'p','This leaves the offline reader and contacts '+target.hostname+'. No album file or listening history is attached.')
                const link=add(panel,'a','Open '+target.hostname)
                link.href=target.href
                link.target='_blank'
                link.rel='noopener noreferrer nofollow'
                link.referrerPolicy='no-referrer'
                link.onclick=e=>{if(!e.isTrusted||!available(valid,s)) e.preventDefault()}
            }
            continue
        }
        add(panel,'p',text)
        if(name!=='Ask about'||s.full?.info.status!=='usable') continue
        // The customer chooses the recipient outside the player. Copy only
        // this exact approved line, with no implicit metadata or audio.
        const section=add(panel,'details')
        add(section,'summary','Use this question with an assistant')
        add(section,'p','Only the text above will be copied to your clipboard. Your device may sync clipboard contents. Choose where to paste it.')
        const copy=add(section,'button','Copy only this question','outline')
        const note=add(section,'p')
        note.setAttribute('role','status')
        copy.onclick=async e=>{
            if(!e.isTrusted||!available(valid,s)) return
            try {
                await navigator.clipboard.writeText(text)
                if(valid()) note.textContent='Question copied.'
            } catch {if(valid()) note.textContent='Select the question above to copy it yourself.'}
        }
    }
}

export function stopFilm(s) {
    const film=s?.film
    if(!film) return
    s.setFilmBlocked=null
    s.film=null
    film.muted=true
    film.pause()
    film.removeAttribute('src')
    film.load()
}
export async function showFilm(s,panel,asset,valid,lang,devices) {
    const name=hex(asset)
    const [width,height,duration,description,cues]=s.assets.get(name)[4]
    const state=add(panel,'p','Verifying this film…')
    state.setAttribute('role','status')
    try {
        const file=await s.album.readTab(name)
        if(!valid()) return
        const film=s.film=add(panel,'video','','edition-film')
        const current=()=>valid() && s.film===film
        film.controls=false
        film.playsInline=true
        film.preload='metadata'
        film.disableRemotePlayback=true
        film.disablePictureInPicture=true
        film.setAttribute('controlsList','nodownload noremoteplayback')
        film.setAttribute('aria-label',description||'Album video')
        const captions=add(panel,'div','','film-caption')
        captions.lang=lang||''
        const toggle=add(panel,'button','Hide captions','outline')
        toggle.hidden=!cues.length
        toggle.onclick=()=>{
            captions.hidden=!captions.hidden
            toggle.textContent=captions.hidden?'Show captions':'Hide captions'
        }
        if(cues.length) {
            const text=add(panel,'details')
            add(text,'summary','Caption transcript')
            for(const [start,,line] of cues) {
                const b=add(text,'button',String(Math.floor(start/60000))+':'+String(Math.floor(start/1000)%60).padStart(2,'0')+'   '+line,'cue')
                b.lang=lang||''
                b.onclick=()=>{if(current()&&!devices.blocked&&film.readyState) film.currentTime=start/1000}
            }
        }
        const refresh=()=>{
            if(!current()) return
            const at=Math.floor(film.currentTime*1000)
            captions.textContent=cues.find(([a,b])=>a<=at&&at<b)?.[2]||''
        }
        film.ontimeupdate=film.onseeked=refresh
        const url=URL.createObjectURL(file)
        s.photos.push(url)
        let suspended=null,position=0,muted=false
        // A paused element with a live source can be restarted by native
        // controls. Remove the source until the owner confirms locally.
        s.setFilmBlocked=blocked=>{
            if(!current() || suspended===blocked) return
            suspended=blocked
            if(blocked) {
                if(film.readyState) position=film.currentTime
                muted=film.muted
                film.muted=true
                film.controls=false
                film.pause()
                film.removeAttribute('src')
                film.load()
                state.textContent='Check the audio output before playing this film.'
                return
            }
            film.pause()
            film.muted=muted
            film.controls=true
            state.textContent='Loading this film…'
            film.src=url
        }
        film.onplay=film.onplaying=()=>{
            if(!current()||devices.blocked||document.hidden||document.body.classList.contains('masked')) {
                film.pause()
                return
            }
            if(!film.paused) s.engine.pause()
        }
        film.onerror=()=>{
            if(current()&&!devices.blocked) state.textContent='This browser cannot play the included film. Keep your original file and try a compatible reader.'
        }
        film.onloadedmetadata=()=>{
            if(!current()||devices.blocked) return
            if(film.videoWidth!==width||film.videoHeight!==height||!Number.isFinite(film.duration)||
                Math.abs(1000*film.duration-duration)>120) {
                stopFilm(s)
                state.textContent='Video details differ from the approved edition.'
                return
            }
            if(position>0) film.currentTime=Math.min(position,film.duration)
            position=0
            state.textContent=description||'Included video'
            refresh()
        }
        // Recheck after readTab, even when loading started before the change.
        s.setFilmBlocked(devices.blocked)
    } catch {if(valid()) state.textContent='The included film could not be verified.'}
}
