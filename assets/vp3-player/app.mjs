import {headerOf,openAlbum} from '../vp3m/reader.mjs'
import {rangeSource} from '../vp3m/range-source.mjs'
import {hex} from '../vp3m/wire.mjs'
import {streamHash} from '../vp3m/stream-hash.mjs'
import {digest} from '../vp3m/trust.mjs'
import {PrivateAudio} from './audio.mjs'
import {installation,fileKey,recall,forget,keep,bookmark,savedAccess} from './private-state.mjs'

const $=id=>document.getElementById(id)
const online=location.protocol==='https:' || location.protocol==='http:'
const footer=document.querySelector('footer')
const clock=time=>Math.floor(time/60)+':'+String(Math.floor(time%60)).padStart(2,'0')
const create=(parent,type,value='')=>{
    const el=document.createElement(type)
    el.textContent=value
    parent.append(el)
    return el
}
const messages={
    locked:'Check that the listener backup and secret belong to this copy.',
    claim_needed:'This is a factory copy. Claim it with the matching insert before playing.',
    trust_conflict:'The verification files conflict. Use the original trusted copy.',
    trust_rollback:'This verification file predates the saved one.',
    trust_required:'Choose the matching root and snapshot from your delivery.',
    backup:'Choose your listener backup and enter the matching secret.',
    unsupported:'This browser cannot open this edition. Try the current offline player.',
    incomplete:'Some data is damaged. Restore this copy from your backup.',
    capacity:'This file exceeds the supported size for this player.',
    range_expired:'This download session ended. Open your saved .vp3 or resume the delivery.',
    range_unavailable:'The delivery is unreachable. Open the saved file or resume your delivery.',
    range_changed:'The remote copy changed. Reopen from the original delivery.',
    storage:'Saved access is unavailable. Use your recovery items.',
    invalid:'Cannot verify the file. Check the edition, root and snapshot.'
}
const message=err=>messages[err.message]||messages.invalid
const say=text=>$('notice').textContent=text
let session=null,delivery=null
const live=s=>!!s && session===s
const ms='mediaSession' in navigator?navigator.mediaSession:null
const events=['play','pause','stop','seekto','seekbackward','seekforward','nexttrack','previoustrack']
function mediaActions(s) {
    if(!ms) return
    const player=s?.engine
    const commands={
        play:()=>play(s),pause:()=>player.pause(),stop:()=>{player.pause();seek(s,0)},
        seekto:v=>seek(s,v.seekTime),seekbackward:v=>seek(s,player.currentTime-(v.seekOffset||10)),
        seekforward:v=>seek(s,player.currentTime+(v.seekOffset||10)),
        nexttrack:()=>advance(s,1),previoustrack:()=>advance(s,-1)
    }
    const token=s?.generation
    for(const key of events) {
        try {
            ms.setActionHandler(key,s?args=>{
                if(live(s)&&s.generation===token) commands[key](args)
            }:null)
        } catch {}
    }
    try {
        ms.metadata=s && window.MediaMetadata?new MediaMetadata({title:'Private listening',artist:'.vp3'}):null
        if(!s) { ms.playbackState='none';ms.setPositionState?.() }
    } catch {}
}

function save(s,force=false,takeOver=false) {
    if(!s?.saved || !s.engine?.occurrence) return
    if(!force && performance.now()-s.savedAt<4000) return
    s.savedAt=performance.now()
    bookmark(s.key,hex(s.saved.device.player),[s.index,s.engine.currentTime],s.writer,takeOver).catch(()=>{})
}
function revoke(urls) {
    for(const url of urls) URL.revokeObjectURL(url)
    urls.length=0
}
function clearSession() {
    const old=session
    session=null
    if(old) {
        gesture=null
        save(old,true)
        old.controller.abort()
        old.engine?.close()
        old.intersection?.disconnect()
        revoke(old.photos)
        revoke(old.cover)
        mediaActions(null)
        try { if(navigator.audioSession?.type==='playback') navigator.audioSession.type='auto' } catch {}
    }
    for(const name of ['file','backup','secret','proof']) $(name).value=''
    for(const name of ['title','artist','meta','format','tabs','panel','now','output','verification','proof-state']) $(name).replaceChildren()
    $('art').replaceChildren()
    create($('art'),'span','.vp3')
    $('album').hidden=$('restore').hidden=$('close').hidden=footer.hidden=true
    $('welcome').hidden=false
    $('erase').hidden=true
    savedAccess().then(exists=>{if(exists) $('erase').hidden=false}).catch(()=>{})
    $('welcome').classList.remove('selected')
    $('drop').classList.remove('chosen')
    $('pick-label').textContent='Choose .vp3 file'
    $('file-note').textContent='or drop it here'
    $('remember').checked=false
    $('credentials').hidden=false
    $('trust').hidden=false
    $('manual').hidden=true
    $('save-option').hidden=false
    $('trust').open=false
    $('open').disabled=false
    $('open').textContent='Open album'
    $('delivery').hidden=!delivery
    $('download').hidden=!online
    $('claim').hidden=true
    $('intro').textContent='Choose an owned .vp3 file from your device or a USB drive. Your music stays here.'
    say('')
}
function address(unit,name) {
    return '/vp3-claim.php?'+new URLSearchParams({unit,name})
}
async function trustFiles(unit,signal) {
    async function fetchPublic(name,max) {
        const res=await fetch(address(unit,name),{cache:'no-store',signal,mode:'same-origin',redirect:'error'})
        if(!res.ok || Number(res.headers.get('Content-Length'))>max) throw Error('range_unavailable')
        const raw=new Uint8Array(await res.arrayBuffer())
        if(!raw.length || raw.length>max) throw Error('trust_required')
        return raw
    }
    const [root,snapshot]=await Promise.all([fetchPublic('root',32),fetchPublic('snapshot.vp3t',1048576)])
    return {root,snapshot}
}
async function proofs(files) {
    const root=files.find(f=>f.size===32),snapshot=files.find(f=>f.size>32&&f.size<=1048576)
    if(files.length!==2 || !root || !snapshot) throw Error('trust_required')
    return {root:new Uint8Array(await root.arrayBuffer()),snapshot:new Uint8Array(await snapshot.arrayBuffer())}
}
function manual(s) {
    s.manual=true
    $('manual').hidden=true
    $('credentials').hidden=false
    $('trust').hidden=!!s.trust
    $('trust').open=!s.trust
    $('explain').textContent='Use your listener backup and separate secret. Neither is sent to the store.'
    $('open').textContent='Open album'
}
async function select(file,unit=null) {
    clearSession()
    const s=session={unit,controller:new AbortController(),photos:[],cover:[],generation:0,tab:0,repeat:0,started:performance.now(),lastMedia:0}
    $('close').hidden=false
    $('delivery').hidden=true
    say('Reading the private index…')
    try {
        if(!globalThis.crypto?.subtle) throw Error('unsupported')
        const signal=s.controller.signal
        s.file=unit?await rangeSource(address(unit,'media.vp3'),{signal}):file
        if(!(await headerOf(s.file)).personal) throw Error('claim_needed')
        s.key=await fileKey(s.file)
        try { Object.assign(s,await recall(s.key)) } catch { s.noStorage=true }
        if(unit) s.trust=await trustFiles(unit,signal)
        if(!live(s)) return
        $('restore').hidden=false
        if(s.saved) $('erase').hidden=false
        $('save-option').hidden=!!s.noStorage
        $('drop').classList.add('chosen')
        $('welcome').classList.add('selected')
        $('pick-label').textContent='Change file'
        $('file-note').textContent=(unit?'Protected delivery':'Local copy')+' · '+(s.file.size/1048576).toFixed(1)+' MiB'
        $('intro').textContent=unit?'Play just the parts you need. Save the full file separately for offline use.':'Your file opens locally. No account or internet connection is required.'
        if(s.saved) {
            $('credentials').hidden=$('save-option').hidden=$('trust').hidden=true
            $('manual').hidden=false
            $('explain').textContent='Use saved access on this device to continue listening.'
            $('open').textContent='Continue listening'
        } else manual(s)
        say('')
    } catch(err) {
        if(!live(s)) return
        clearSession()
        $('claim').hidden=!online||err.message!=='claim_needed'
        say(message(err))
    }
}

// Whole verification is separate from the bounded play/seek pipeline.
// Small streams fit a capped native digest. Only the current rendition and
// the encrypted factory are walked at once. Larger streams remain incremental.
function fullHash(size) {
    if(size>12*1048576) return streamHash(size)
    let data=new Uint8Array(size),offset=0
    return {
        update(piece) {
            if(!data || !(piece instanceof Uint8Array) || offset+piece.length>size) throw Error('invalid')
            data.set(piece,offset)
            offset+=piece.length
        },
        async digest() {
            if(!data || offset!==size) throw Error('invalid')
            const out=data
            data=null
            try { return await digest(out) } finally { out.fill(0) }
        }
    }
}
async function unlock(s) {
    if(!s || s.opening || s.engine) return
    s.opening=true
    $('open').disabled=true
    say('Checking your copy…')
    const backup=$('backup').files[0],secret=$('secret').value.trim(),files=[...$('proof').files]
    $('secret').value=''
    try {
        const saved=s.saved
        const opts={retained:saved?.snapshot,signal:s.controller.signal,hash:fullHash}
        if(s.manual) {
            if(!backup || backup.size>512 || !secret) throw Error('backup')
            opts.backup=new Uint8Array(await backup.arrayBuffer())
            opts.secret=secret
            s.remember=$('remember').checked && !s.noStorage
            if(s.remember) opts.device=await installation()
            Object.assign(opts,s.trust || await proofs(files))
        } else Object.assign(opts,{device:saved.device},s.trust||{root:saved.root,snapshot:saved.snapshot})
        const result=await openAlbum(s.file,opts)
        if(!live(s)) return
        if(!result.verify) throw Error(result.info.status)
        if(s.unit && s.unit!==result.info.unit) throw Error('range_changed')
        s.album=result
        s.edition=result.content.edition
        s.release=s.edition[5]
        s.tracks=s.edition[6]
        s.assets=new Map(s.edition[8].map(row=>[hex(row[0]),row]))
        s.store={device:opts.device,root:opts.root,snapshot:opts.snapshot}
        s.writer=hex(crypto.getRandomValues(new Uint8Array(16)))
        s.engine=new PrivateAudio()
        s.engine.volume=Number($('volume').value)
        const position=!s.manual?saved.position:null
        if(s.manual) s.saved=null
        $('backup').value=$('proof').value=''
        $('welcome').hidden=$('download').hidden=true
        $('album').hidden=$('close').hidden=footer.hidden=false
        $('format').textContent=(s.release[3]?.slice(0,4)||'')+' · '+s.edition[4]
        $('title').textContent=s.release[0]
        $('artist').textContent=s.release[1]
        const seconds=s.album.info.order.reduce((t,k)=>t+s.album.track(k).duration,0)
        $('meta').textContent=s.tracks.length+(s.tracks.length===1?' track':' tracks')+' · '+clock(seconds)+' · '+(s.unit?'Online':'On device')
        $('verification').textContent='Ownership checked · Audio checked as it plays'
        $('verify').hidden=$('verify').disabled=false
        $('verify').textContent='Verify all'
        say('')
        listen(s)
        repeat(s)
        cover(s)
        const i=position?.[0]
        load(s,s.tracks[i]?i:0,false,s.tracks[i]?position[1]:0)
        scrollTo(0,0)
        s.ready=performance.now()
        if(s.remember || (!s.unit && s.file.size<=16*1048576)) verify(s)
    } catch(err) {
        if(!live(s)) return
        if(s.engine) clearSession()
        say(message(err))
    } finally {
        if(live(s)) { $('open').disabled=false; s.opening=false }
    }
}

async function verify(s) {
    if(!live(s)||s.checking||s.full) return
    s.checking=true
    $('verify').disabled=true
    $('verification').textContent='Checking all tracks and pages…'
    const start=performance.now()
    const result=await s.album.verify()
    if(!live(s)) return
    s.verificationTime=performance.now()-start
    if(!result.content) {
        clearSession()
        say(message(Error(result.info.status)))
        return
    }
    s.full=result
    s.checking=false
    $('verify').hidden=true
    const ok=result.info.status==='usable'
    const missing=result.info.evidenceUnavailable.length
    $('verification').textContent=ok?(missing?'Audio verified · Some evidence unavailable':'All tracks and pages verified'):'Incomplete copy · Damaged items are unavailable'
    if(!ok && damaged(s,s.index)) {
        s.engine.clear()
        $('output').textContent='Track damaged'
    }
    if(ok && s.remember && result.local) {
        const record={...s.store,writer:s.writer,device:{...s.store.device,...result.local},position:[s.index,s.engine.currentTime]}
        try {
            await keep(s.key,record,s.epoch)
            if(!live(s)) return
            s.saved=record
            $('verification').textContent+=' · Saved access'
        } catch { if(live(s)) $('verification').textContent+=' · Access could not be saved' }
    }
    if(live(s)) render(s)
}

async function cover(s) {
    if(!s.release[6]) return
    try {
        const image=await s.album.readTab(hex(s.release[6]))
        if(!live(s)) return
        const url=URL.createObjectURL(image)
        s.cover.push(url)
        const img=create($('art'),'img')
        img.alt=s.assets.get(hex(s.release[6]))[4][2]||''
        img.src=url
    } catch { /* The neutral sleeve stays visible. */ }
}

function title(t) { return [t[5],t[6]].filter(Boolean).join(' · ') }
const damaged=(s,i)=>s.full?.info.damaged.includes(hex(s.tracks[i][7]))
function load(s,i,autoplay,seconds=0) {
    if(!live(s)||!s.tracks[i]) return
    if(damaged(s,i)) {
        s.engine.clear()
        $('output').textContent='Track damaged'
        return
    }
    s.index=i
    s.lastMedia=-Infinity
    s.scrub=false
    s.generation++
    s.cues=s.currentCue=null
    s.engine.load(s.album,s.album.info.order[i],seconds)
    $('now').textContent=title(s.tracks[i])
    $('total').textContent=clock(s.engine.duration)
    $('seek').max=s.engine.duration
    $('seek').disabled=$('play').disabled=false
    mediaActions(s)
    render(s)
    tick(s)
    if(autoplay) play(s)
}
function play(s) {
    if(!live(s)||!s.engine?.occurrence) return
    try { if(navigator.audioSession) navigator.audioSession.type='playback' } catch {}
    save(s,true,true)
    s.engine.play()
}
function advance(s,dir,ended=false) {
    if(!live(s)||!s.engine) return
    let i=s.index
    for(let checked=0;checked<s.tracks.length;checked++) {
        if(!ended || s.repeat!==2) i+=dir
        if(!s.tracks[i]) {
            if(ended && !s.repeat) {save(s,true);return}
            i=dir>0?0:s.tracks.length-1
        }
        if(damaged(s,i)) continue
        load(s,i,true)
        save(s,true)
        return
    }
    s.engine.clear()
    $('output').textContent='No playable tracks'
}
function seek(s,seconds) {
    if(live(s)&&s.engine.occurrence&&Number.isFinite(seconds)) {
        s.lastMedia=-Infinity
        s.engine.seek(seconds)
        tick(s)
        save(s,true,true)
    }
}
function repeat(s) {
    const btn=$('repeat')
    const label=['Repeat off','Repeat album','Repeat track'][s.repeat]
    btn.setAttribute('aria-label',label)
    btn.setAttribute('aria-pressed',String(s.repeat>0))
    btn.title=label
    btn.querySelector('span').textContent=s.repeat===2?'1':''
}

function tick(s) {
    if(!live(s)||!s.engine) return
    const p=s.engine
    const position=p.currentTime
    if(!s.scrub) {
        $('seek').value=position
        $('elapsed').textContent=clock(position)
        $('seek').setAttribute('aria-valuetext',clock(position)+' of '+clock(p.duration))
    }
    if(s.cues) {
        const sample=Math.floor(position*s.rate)
        let lo=0,hi=s.cues.length
        while(lo<hi) {
            const mid=(lo+hi)>>>1
            if(s.cues[mid][1]<=sample) lo=mid+1
            else hi=mid
        }
        const next=s.cues[lo]?.[0]<=sample?s.cues[lo][2]:null
        if(next!==s.currentCue) {
            s.currentCue?.removeAttribute('aria-current')
            next?.setAttribute('aria-current','true')
            s.currentCue=next
            if(next&&s.follow&&!p.paused) next.scrollIntoView({block:'center'})
        }
    }
    if(ms && p.duration && Math.abs(position-s.lastMedia)>.5) {
        try {ms.setPositionState?.({duration:p.duration,position,playbackRate:1})} catch {}
        s.lastMedia=position
    }
    save(s)
}
function listen(s) {
    const p=s.engine
    p.addEventListener('timeupdate',()=>tick(s))
    p.addEventListener('statechange',()=>{
        if(!live(s)) return
        $('play').setAttribute('aria-label',p.paused?'Play':'Pause')
        $('play').querySelector('path').setAttribute('d',p.paused?'M6 3v18l15-9z':'M5 4h5v16H5zm9 0h5v16h-5z')
        $('output').textContent=({idle:'',paused:'Paused',playing:'Playing',buffering:'Buffering…',
            interrupted:'Interrupted · Tap play',ended:'Finished',error:'Unable to play'})[p.status]
        if(p.status==='idle') $('seek').disabled=$('play').disabled=true
        if(p.status==='paused'||p.status==='interrupted') save(s,true)
        if(p.status==='playing'&&!s.firstScheduled) s.firstScheduled=performance.now()
        s.lastMedia=-Infinity
        if(ms) try {
            ms.playbackState=p.status==='playing'?'playing':'paused'
            if(!p.duration) ms.setPositionState?.()
        } catch {}
        tick(s)
    })
    p.addEventListener('ended',()=>advance(s,1,true))
    p.addEventListener('error',e=>{
        if(!live(s)) return
        const error=e.detail==='play_blocked'?'Tap play to resume':
            e.detail==='incomplete'?'Damaged audio · Restore file':
            s.unit?'Reopen delivery or local copy':'Cannot play this copy'
        $('output').textContent=error
        if(e.detail==='incomplete') $('verification').textContent=messages.incomplete
    })
}

function pairs(parent,list) {
    for(const [label,value] of list) {
        create(parent,'h3',label)
        create(parent,'p',value)
    }
}
function render(s) {
    if(!live(s)) return
    const track=s.tracks[s.index]
    const content=s.full?.content||s.album.content
    const options=[['music','Music']]
    const names=new Set()
    function sections(rows,scope) {
        for(const [kind,label,lang,value] of rows) {
            const key=kind+'|'+(lang||'')+'|'+label
            if(scope==='album' && (kind==='lyrics'||kind==='notes') && names.has(kind+'|'+(lang||''))) continue
            names.add(kind+'|'+(lang||''))
            options.push([scope+'|'+key+'|'+options.length,label+(lang?' · '+lang:''),kind,value])
        }
    }
    sections(track[8],'song')
    if(s.release[7]) options.push(['liner','Liner notes','notes',s.release[7]])
    sections(s.edition[7],'album')
    if(s.edition[9].length || s.edition[10].length) options.push(['recording','Recording'])
    options.push(['details','Details'])
    const tabs=$('tabs')
    tabs.replaceChildren()
    function display([key,label,type,value]) {
        const version=++s.tab
        s.page=key
        const valid=()=>live(s)&&s.tab===version
        for(const btn of tabs.children) btn.setAttribute('aria-pressed',String(btn.dataset.key===key))
        const panel=$('panel')
        panel.replaceChildren()
        s.cues=s.currentCue=null
        s.intersection?.disconnect()
        revoke(s.photos)
        if(key==='music') {
            create(panel,'h2','Track list')
            for(const [i,row] of s.tracks.entries()) {
                const btn=create(panel,'button')
                btn.className='track'
                btn.setAttribute('aria-current',String(s.index===i))
                btn.disabled=!!damaged(s,i)
                create(btn,'span',String(i+1).padStart(2,'0'))
                create(btn,'span',title(row))
                create(btn,'span',btn.disabled?'Damaged':clock(s.album.track(s.album.info.order[i]).duration))
                btn.onclick=()=>{if(valid()) {if(s.index===i&&s.engine.occurrence) play(s); else load(s,i,true)}}
            }
            return
        }
        create(panel,'h2',label)
        if(key==='recording') {
            const origin=s.edition[9].find(o=>hex(o[3])===hex(track[7]))
            create(panel,'p','Recording history describes the supplied evidence. It does not prove a human performance.')
            if(origin) create(panel,'p','Declared origin · '+origin[4])
            if(!s.full) return void create(panel,'p','Choose Verify all to check signed statements.')
            let count=0
            for(const fact of content.facts) {
                if(![4,5,6].every((n,i)=>hex(fact[n])===hex(track[[1,2,7][i]]))) continue
                count++
                create(panel,'h3',[fact[12],fact[13]].filter(Boolean).join(' · '))
                create(panel,'p',[fact[11],fact[14],...fact[17]].join(' · '))
                const part=fact[8]&&origin?.[6].find(p=>hex(p[0])===hex(fact[8]))
                if(part?.[9]?.length) create(panel,'p',part[9].join(' · '))
            }
            if(!count) create(panel,'p','No verified statements for this recording.')
            if(s.full.info.evidenceUnavailable.length) create(panel,'p','Some edition evidence is unavailable.')
            return
        }
        if(key==='details') {
            const info=s.album.track(s.album.info.order[s.index])
            pairs(panel,[['Listening copy','MP3 · '+info.rate/1000+' kHz · '+(info.channels===1?'Mono':'Stereo')],
                ['Source',s.unit?'Protected delivery · Save the personal file before going offline.':'Local file · No stream or renewal required.'],
                ['Recovery',s.saved?'Saved access on this browser. Keep your original backup and separate secret.':'Keep your original backup and secret in separate places.'],
                ...s.release[8]])
            if(s.unit) create(panel,'p',Math.ceil(s.file.bytesRead/1024)+' KiB received from this delivery.')
            return
        }
        if(type==='custom') return pairs(panel,value)
        if(type==='photos') {
            s.intersection=new IntersectionObserver(entries=>{
                for(const event of entries) if(event.isIntersecting&&valid()) {
                    const fig=event.target
                    s.intersection.unobserve(fig)
                    const name=fig.dataset.asset
                    s.album.readTab(name).then(file=>{
                        if(!valid()) return
                        const url=URL.createObjectURL(file)
                        s.photos.push(url)
                        const img=create(fig,'img')
                        const [, ,alt,caption]=s.assets.get(name)[4]
                        img.alt=alt||''
                        img.src=url
                        if(caption) create(fig,'figcaption',caption)
                    }).catch(()=>{if(valid()) fig.textContent='Photo unavailable.'})
                }
            },{rootMargin:'120px'})
            for(const id of value) {
                const fig=create(panel,'figure')
                fig.dataset.asset=hex(id)
                s.intersection.observe(fig)
            }
            return
        }
        s.album.readTab(hex(value)).then(data=>{
            if(!valid()) return
            if(typeof data==='string') return void create(panel,'p',data)
            const toggle=create(panel,'button',s.follow?'Stop following':'Follow lyrics')
            toggle.className='outline'
            toggle.setAttribute('aria-pressed',String(!!s.follow))
            toggle.onclick=()=>{s.follow=!s.follow;toggle.setAttribute('aria-pressed',String(s.follow));toggle.textContent=s.follow?'Stop following':'Follow lyrics'}
            s.rate=s.album.track(s.album.info.order[s.index]).rate
            s.cues=data.map(([start,end,line])=>{
                const btn=create(panel,'button',line)
                btn.className='cue'
                btn.onclick=()=>{if(valid()) seek(s,start/s.rate)}
                return [start,end,btn]
            })
            tick(s)
        }).catch(()=>{if(valid()) create(panel,'p','This section could not be verified.')})
    }
    for(const entry of options) {
        const button=create(tabs,'button',entry[1])
        button.dataset.key=entry[0]
        button.onclick=()=>{if(live(s)&&track===s.tracks[s.index]) display(entry)}
    }
    display(options.find(t=>t[0]===s.page)||options[0])
}

$('file').onchange=e=>{if(e.target.files.length) select(e.target.files[0])}
$('drop').ondragover=e=>{e.preventDefault();$('drop').classList.add('active')}
$('drop').ondragleave=()=>$('drop').classList.remove('active')
$('drop').ondrop=e=>{
    e.preventDefault()
    $('drop').classList.remove('active')
    if(e.dataTransfer.files.length) select(e.dataTransfer.files[0])
}
$('delivery').onclick=()=>select(null,delivery)
$('open').onclick=()=>unlock(session)
$('manual').onclick=()=>manual(session)
$('proof').onchange=()=>{ $('proof-state').textContent=$('proof').files.length===2?'Two files selected':'Select both files together' }
$('secret').onkeydown=e=>{if(e.key==='Enter') unlock(session)}
$('close').onclick=()=>{clearSession();scrollTo(0,0)}
$('erase').onclick=async ()=>{
    if(!confirm('Remove all saved player access and positions from this browser? Keep your own backups.')) return
    clearSession()
    try {await forget();$('erase').hidden=true;say('Saved access and positions removed. Your files are unchanged.')}
    catch {say('Local storage unavailable. Check your browser settings.')}
}
$('verify').onclick=()=>verify(session)
$('play').onclick=()=>{if(session.engine.paused) play(session);else session.engine.pause()}
$('prev').onclick=()=>advance(session,-1)
$('next').onclick=()=>advance(session,1)
$('repeat').onclick=()=>{session.repeat=(session.repeat+1)%3;repeat(session)}
$('volume').oninput=e=>{if(session?.engine) session.engine.volume=Number(e.target.value)}
// A scrub belongs to the occurrence on which the gesture started. A
// pending change event from another source must never seek the new song.
let gesture=null
function beginSeek() {
    gesture=session?.engine?{session,generation:session.generation}:null
}
function currentSeek() {
    return live(gesture?.session) && gesture.generation===session.generation
}
$('seek').onpointerdown=beginSeek
$('seek').onkeydown=beginSeek
$('seek').oninput=e=>{
    if(!gesture) beginSeek()
    if(!currentSeek()) return
    session.scrub=true
    $('elapsed').textContent=clock(+e.target.value)
}
$('seek').onchange=e=>{
    if(currentSeek()) { session.scrub=false;seek(session,+e.target.value) }
    else if(session?.engine) tick(session)
    gesture=null
}
$('seek').onpointercancel=()=>{
    gesture=null
    if(session?.engine) {session.scrub=false;tick(session)}
}
document.addEventListener('visibilitychange',()=>{if(document.hidden) save(session,true)})
addEventListener('pagehide',()=>{delivery=null;clearSession()})
if(online && location.hash==='#delivery') {
    history.replaceState(null,'',location.pathname)
    try {
        const id=sessionStorage.getItem('vp3:delivery')
        sessionStorage.removeItem('vp3:delivery')
        if(/^[a-f0-9]{32}$/.test(id)) delivery=id
    } catch {}
}
clearSession()
if(!online) $('offline-note').textContent='Offline player · Keep your previous working player until you have successfully opened the album here.'
