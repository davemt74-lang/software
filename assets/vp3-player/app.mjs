import {devicePanel} from './devices.mjs'
import {recordPanel,editionPanel,loadHistory,applyCorrections,practiceHistory} from './edition.mjs'
import {theme,albumNotes,showFilm,stopFilm} from './extras.mjs'
import {openRecovery,recoveryPanel,restoreOptions,records,backupRecords,confirmRecords} from './recovery.mjs'
import {headerOf} from '../vp3m/reader.mjs'
import {rangeSource} from '../vp3m/range-source.mjs'
import {hex,equal} from '../vp3m/wire.mjs'
import {streamHash} from '../vp3m/stream-hash.mjs'
import {digest} from '../vp3m/trust.mjs'
import {PrivateAudio} from './audio.mjs'
import {fileHashes} from './fast-hash.mjs'
import * as library from './library.mjs'
import {installation,forget,savedAccess} from './private-state.mjs'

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
    reset_interrupted:'Reset interrupted. Finish the local reset before opening a library.',
    latest_required:'Select the newer signed snapshot from the archive and any required incident statement and independent proof.',
    history_required:'Keep the file. This signer needs independent proof for this exact copy from before the incident. Use the original player or request reissue.',
    trust_history:'The signed update omits earlier trust history. Retain your verified reader.',
    incomplete_history:'Keep these files. Earlier changes are missing or this history conflicts. Check the album separately.',
    history_changed:'The saved history changed. Reopen the library and check your latest export.',
    invalid_update:'Check the protected corrections and matching owner backup.',
    one_copy:'Choose one personal album when testing protected updates.',
    phrase:'Use a local passphrase of at least 12 characters. Enter it twice and keep it separate from your recovery secret.',
    holder:'This library belongs to another listener. Use your own local passphrase.',
    duplicate:'This copy is already saved. Open My music to listen. Your first copy is unchanged.',
    cancelled:'Import cancelled. Reselect the original to start again.',
    space:'Not enough storage to save safely. Free space, use once or keep the full edition on a desktop.',
    offline:'The local Music library needs a secure browser. Use the saved player with your personal file.',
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
const message=err=>messages[err.message]||(['NotReadableError','NotFoundError'].includes(err.name)?
    'The source was disconnected. Reconnect it and reselect the file to restart.':messages.invalid)
const say=text=>$('notice').textContent=text
let session=null,delivery=null,browse=null,resetting=false
let channel=null,persist=false
try {if(online) channel=new BroadcastChannel('vp3-music-local-v1')} catch {}
try {persist=online && !!globalThis.indexedDB} catch {}
const sizeLabel=size=>(size/1048576).toFixed(1)+' MiB'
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
    const token=s?.generation, route=devices.revision
    for(const key of events) {
        try {
            ms.setActionHandler(key,s?args=>{
                if(live(s)&&s.generation===token&&!devices.blocked&&devices.revision===route) commands[key](args)
            }:null)
        } catch {}
    }
    try {
        ms.metadata=s && window.MediaMetadata?new MediaMetadata({title:'Private listening',artist:'.vp3'}):null
        if(!s) { ms.playbackState='none';ms.setPositionState?.() }
    } catch {}
}

function save(s,force=false,takeOver=false) {
    if(!s?.copy || !s.engine?.occurrence) return
    if(!force && performance.now()-s.savedAt<4000) return
    s.savedAt=performance.now()
    const position=[s.index,s.engine.currentTime]
    s.saving=(s.saving||Promise.resolve()).then(()=>library.remember(s.vault,s.copy,s.writer,position,takeOver)).catch(()=>{})
}
function revoke(urls) {
    for(const url of urls) URL.revokeObjectURL(url)
    urls.length=0
}
const recovery=recoveryPanel(proofs,fullHash,message)
const devices=devicePanel({owner:()=>session,play,advance,seek,select:load,onConfirm:mediaActions,
    canSelect:(s,i)=>!!s.tracks[i]&&!damaged(s,i)})
function mask(hide) {
    if(hide) devices.disconnect()
    if(hide) session?.film?.pause()
    document.body.classList.toggle('masked',hide)
    $('conceal').setAttribute('aria-pressed',String(hide))
    $('conceal').textContent=hide?'Show details':'Hide details'
    $('concealed').hidden=!hide
}
$('conceal').onclick=()=>mask(!document.body.classList.contains('masked'))
function clearSession() {
    devices.reset()
    recovery.reset()
    $('open-changes').value=''
    $('status-files').open=false
    $('status-files').hidden=false
    delete document.body.dataset.albumTheme
    mask(false)
    $('conceal').hidden=true
    $('practice').hidden=false
    finishPicker()
    if(browse) {
        browse.controller.abort()
        revoke(browse.links)
        browse=null
    }
    $('library').hidden=true
    $('privacy').open=false
    $('library-list').replaceChildren()
    $('library-status').textContent=''
    $('library-actions').hidden=$('privacy').hidden=!persist
    $('launch-music').hidden=!online||!!$('offline-setup')
    $('drop').hidden=false
    $('headline').textContent='Open your album'
    $('copy-progress').hidden=$('enroll').hidden=true
    const old=session
    session=null
    if(old) {
        gesture=null
        save(old,true)
        old.controller.abort()
        stopFilm(old)
        old.engine?.close()
        old.intersection?.disconnect()
        revoke(old.photos)
        revoke(old.cover)
        mediaActions(null)
        try { if(navigator.audioSession?.type==='playback') navigator.audioSession.type='auto' } catch {}
    }
    for(const name of ['file','backup','secret','proof','phrase','confirm-phrase','unlock-phrase']) $(name).value=''
    for(const name of ['title','artist','meta','format','tabs','panel','now','output','verification','proof-state']) $(name).replaceChildren()
    $('art').replaceChildren()
    create($('art'),'span','.vp3')
    $('album').hidden=$('restore').hidden=$('close').hidden=footer.hidden=true
    $('welcome').hidden=false
    $('erase').hidden=true
    $('reset-state').textContent=''
    if(online) savedAccess().then(exists=>{if(exists&&!session&&!browse&&!resetting) $('erase').hidden=false}).catch(()=>{})
    $('welcome').classList.remove('selected')
    $('drop').classList.remove('chosen')
    $('pick-label').textContent='Choose .vp3 file'
    $('file-note').textContent='or drop it here'
    $('remember').checked=false
    $('credentials').hidden=false
    $('trust').hidden=false
    $('manual').hidden=true
    $('save-option').hidden=!persist
    $('trust').open=false
    $('open').disabled=false
    $('open').textContent='Open album'
    $('delivery').hidden=!delivery
    $('download').hidden=!online||document.documentElement.dataset.offlineLaunch==='true'
    $('claim').hidden=true
    if(resetting) quarantine(true)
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
    $('updates').hidden=!!s.trust
    $('practice').hidden=true
    $('trust').hidden=!!s.trust||recovery.pinned
    $('trust').open=!s.trust
    $('explain').textContent='Use your listener backup and separate secret. Neither is sent to the store.'
    $('open').textContent='Use once'
}
async function select(file,unit=null) {
    if(resetting) return
    clearSession()
    const s=session={unit,controller:new AbortController(),photos:[],cover:[],generation:0,tab:0,repeat:0,started:performance.now(),lastMedia:0}
    $('close').hidden=false
    $('delivery').hidden=true
    say('Reading the private index…')
    try {
        if(!globalThis.crypto?.subtle) throw Error('unsupported')
        const signal=s.controller.signal
        s.file=unit?await rangeSource(address(unit,'media.vp3'),{signal}):file
        s.factory=!(await headerOf(s.file)).personal
        if(unit) s.trust=await trustFiles(unit,signal)
        if(!live(s)) return
        $('restore').hidden=false
        $('library-actions').hidden=$('privacy').hidden=true
        $('drop').classList.add('chosen')
        $('welcome').classList.add('selected')
        $('pick-label').textContent='Change file'
        $('file-note').textContent=(unit?'Protected delivery':'Local copy')+' · '+sizeLabel(s.file.size)
        $('intro').textContent=unit?'Use once to stream, or keep an encrypted copy on this device.':'Your file opens locally. No account or internet connection is required.'
        manual(s)
        if(!persist) $('intro').textContent='Use once · Keep the original file and backup. Use a private browser with local storage to keep an album.'
        if(s.factory) {
            $('intro').textContent='Activation needed'
            $('status-files').hidden=$('updates').hidden=$('credentials').hidden=$('trust').hidden=true
            $('claim').hidden=!online
            $('explain').textContent='Keep the encrypted factory file pending a claim, or activate online with its original insert. The issuer and album contents must still be verified at activation.'
            $('remember').checked=persist
        }
        mode()
        say(s.factory?messages.claim_needed:'')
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
function mode() {
    const keep=persist&&$('remember').checked
    $('enroll').hidden=!keep
    $('mode-hint').textContent=keep?'Saving verifies your local copy. Keep the original until your backup works.':
        'Use once leaves no copy or history in Music. Keep the drive connected.'
    $('open').hidden=!!session?.factory&&!keep
    $('open').textContent=keep?(session?.factory?'Keep for activation':'Save and open'):'Use once'
}
$('remember').onchange=mode

// Authenticate a personal file before allocating disk space. Verify the saved
// bytes independently and publish them only after the entire read succeeds.
async function retain(s,opts,opened) {
    const signal=s.controller.signal
    const progress=$('copy-progress')
    progress.hidden=false
    progress.value=0
    const pending=await library.stage(s.file,s.vault,opened?.info.unit||null,signal,n=>{
        if(live(s)) {progress.value=n;say('Saving encrypted copy · '+n+'%')}
    })
    try {
        if(!live(s)) throw Error('cancelled')
        const local=library.source(pending,signal)
        say('Checking saved data…')
        if(s.factory) {
            // An unactivated USB has no personal grant. Preserve a byte-exact
            // pending copy without advertising publisher or playback approval.
            await library.compareBackup(pending,s.file,signal)
            for(let i=0;i<pending.size;i+=1048576)
                await local.slice(i,Math.min(i+1048576,pending.size)).arrayBuffer()
            await library.promote(s.vault,pending,{title:'USB album',artist:'Activation needed'},signal)
        } else {
            const staged=await openRecovery(local,opts)
            if(!staged.verify) throw Error(staged.info.status)
            const result=await staged.verify()
            if(result.info.status!=='usable'||!result.local) throw Error('incomplete')
            const [title,artist]=result.content.edition[5]
            await library.promote(s.vault,pending,{title,artist,device:opts.device,root:opts.root,
                snapshot:opts.snapshot,trust:opts,result},signal)
            s.copy=(await library.listCopies(s.vault)).find(c=>c.id===pending.id)
            s.file=local
            s.unit=null
            return staged
        }
    } finally {
        await library.discard(pending.id).catch(()=>{})
    }
}

async function unlock(s) {
    if(!s || s.opening || s.engine) return
    s.opening=true
    $('open').disabled=true
    say('Checking your copy…')
    const changes=[...$('open-changes').files]
    const backup=$('backup').files[0],secret=$('secret').value.trim(),files=[...$('proof').files]
    $('secret').value=''
    try {
        const signal=s.controller.signal
        const hash=await fileHashes(s.file.size,fullHash,n=>{
            if(live(s) && s.opening && !$('copy-progress').hidden) {
                $('copy-progress').value=n
                say('Checking saved data · '+n+'%')
            }
        })
        if(!live(s)) return
        const opts={signal,hash}
        const keeping=!s.copy&&persist&&$('remember').checked
        if(keeping) {
            const phrase=$('phrase').value
            if(!phrase||phrase!==$('confirm-phrase').value||phrase===secret) throw Error('phrase')
            $('phrase').value=$('confirm-phrase').value=''
            s.vault=await library.enter(phrase)
            if(!live(s)) return
            await library.preflight(s.file.size)
            if(!s.factory) opts.device=await installation()
        }
        if(s.factory) {
            if(!keeping) throw Error('claim_needed')
            await retain(s,opts,null)
            if(live(s)) {
                clearSession()
                say('Encrypted factory copy saved · Activation needed. Use My music to find it.')
                $('claim').hidden=!online
            }
            return
        }
        if(s.copy) {
            Object.assign(opts,{device:s.copy.device},await records(s.copy))
            if(!equal(s.copy.archive?.current,opts.current)) s.copy.backed=false
        }
        else {
            if(!backup || backup.size>512 || !secret) throw Error('backup')
            opts.backup=new Uint8Array(await backup.arrayBuffer())
            opts.secret=secret
            Object.assign(opts,s.trust?await records(s.trust):await restoreOptions(files,proofs))
        }
        let result=await openRecovery(s.file,opts)
        if(!live(s)) return
        if(!result.verify) throw Error(result.info.status)
        if(s.unit && s.unit!==result.info.unit) throw Error('range_changed')
        if(keeping) result=await retain(s,opts,result)
        if(!live(s)) return
        s.album=result
        s.edition=result.content.edition
        s.release=s.edition[5]
        theme(s.edition)
        s.tracks=s.edition[6]
        s.assets=new Map(s.edition[8].map(row=>[hex(row[0]),row]))
        s.writer=hex(crypto.getRandomValues(new Uint8Array(16)))
        s.engine=new PrivateAudio()
        s.engine.addEventListener('outputchange',()=>{if(live(s)) devices.interrupt()})
        $('reader-capability').textContent=result.info.profile.format+' · MP3 · Local output. Owned playback works without a control session.'
        s.engine.volume=Number($('volume').value)
        const position=s.copy?.position
        $('open-changes').value=$('backup').value=$('proof').value=''
        $('welcome').hidden=$('download').hidden=true
        recovery.reset()
        $('conceal').hidden=false
        $('album').hidden=$('close').hidden=footer.hidden=false
        $('format').textContent=(s.release[3]?.slice(0,4)||'')+' · '+s.edition[4]
        $('title').textContent=s.release[0]
        $('artist').textContent=s.release[1]
        const seconds=s.album.info.order.reduce((t,k)=>t+s.album.track(k).duration,0)
        $('meta').textContent=(result.info.profile?'MP3 · ':'')+s.tracks.length+(s.tracks.length===1?' track':' tracks')+' · '+clock(seconds)+' · '+(s.unit?'Online':'On device')
        $('verification').textContent=result.info.recovery==='witness'?'Independent proof verified · Original copy':
            result.info.recovery==='device'?'Existing device access · Retain your backup':'Ownership checked · Audio checked as it plays'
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
        if(changes.length) verify(s,changes,backup,secret)
        else if(s.copy || (!s.unit && s.file.size<=16*1048576)) verify(s)
    } catch(err) {
        if(!live(s)) return
        if(s.engine || s.copy) clearSession()
        else s.vault=null
        $('copy-progress').hidden=true
        say(message(err))
    } finally {
        if(live(s)) { $('open').disabled=false; s.opening=false }
    }
}

async function verify(s,changes=[],backup=null,secret='') {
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
    await loadHistory(s)
    if(!live(s)) return
    if(changes.length && s.history) await applyCorrections(s,changes,backup,secret)
    if(!live(s)) return
    s.checking=false
    $('verify').hidden=true
    const ok=result.info.status==='usable'
    const missing=result.info.evidenceUnavailable.length
    $('verification').textContent=ok?(missing?'Audio verified · Some evidence unavailable':'All tracks and pages verified'):'Incomplete copy · Damaged items are unavailable'
    if(result.info.issueInvalid) $('verification').textContent+=' · Issue unverified'
    if(s.updateNote) $('verification').textContent+=' · '+s.updateNote
    if(!ok && damaged(s,s.index)) {
        s.engine.clear()
        $('output').textContent='Track damaged'
    }
    if(ok && s.copy) {
        const offline=document.documentElement.dataset
        $('verification').textContent+=' · Saved access · Unlocked here'
        if(offline.offlineReady==='true' && offline.offlineLaunch==='true')
            $('verification').textContent+=' · Available offline'
        else $('verification').textContent+=' · Reopen Music offline to test'
        $('verification').textContent+=s.copy.backed?' · Backup verified':' · Backup unchecked'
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
    if(!live(s)||!s.tracks[i]||(devices.blocked && s.engine.occurrence)) return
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
    if(devices.blocked) return
    if(!live(s)||!s.engine?.occurrence) return
    s.film?.pause()
    try { if(navigator.audioSession) navigator.audioSession.type='playback' } catch {}
    save(s,true,true)
    s.engine.play()
}
function advance(s,dir,ended=false,autoplay=true) {
    if(devices.blocked||!live(s)||!s.engine) return
    let i=s.index
    for(let checked=0;checked<s.tracks.length;checked++) {
        if(!ended || s.repeat!==2) i+=dir
        if(!s.tracks[i]) {
            if(ended && !s.repeat) {save(s,true);return}
            i=dir>0?0:s.tracks.length-1
        }
        if(damaged(s,i)) continue
        load(s,i,autoplay)
        save(s,true)
        return
    }
    s.engine.clear()
    $('output').textContent='No playable tracks'
}
function seek(s,seconds) {
    if(!devices.blocked&&live(s)&&s.engine.occurrence&&Number.isFinite(seconds)) {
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
        if(p.status==='interrupted') devices.interrupt()
        if(document.hidden && ['paused','ended','error'].includes(p.status))
            queueMicrotask(()=>{if(document.hidden && live(s) && p.paused) clearSession()})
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
    const options=[['music','Music']]
    function sections(rows,scope) {
        for(const [kind,label,lang,value] of rows) {
            const key=kind+'|'+(lang||'')+'|'+label
            options.push([scope+'|'+key+'|'+options.length,label+(lang&&!label.endsWith(' · '+lang)?' · '+lang:''),kind,value,lang])
        }
    }
    sections(track[8],'song')
    if(s.release[7]) options.push(['liner','Liner notes','notes',s.release[7]])
    sections(s.edition[7],'album')
    if(s.edition[9].length || s.edition[10].length) options.push(['recording','Recording'])
    options.push(['edition','Edition'],['details','Details'])
    const tabs=$('tabs')
    tabs.replaceChildren()
    function display([key,label,type,value,lang]) {
        const version=++s.tab
        s.page=key
        const valid=()=>live(s)&&s.tab===version
        for(const btn of tabs.children) btn.setAttribute('aria-pressed',String(btn.dataset.key===key))
        const panel=$('panel')
        stopFilm(s)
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
        if(key==='recording') return recordPanel(s,panel,track)
        if(key==='edition') return editionPanel(s,panel,valid,()=>{
            if(!live(s)) return
            if(s.copy && s.history?.revision) channel?.postMessage({history:s.copy.id})
            if(s.copy && !s.copy.backed)
                $('verification').textContent=$('verification').textContent.replace('Backup verified','Backup unchecked')
            render(s)
        })
        if(type==='video') return void showFilm(s,panel,value,valid,lang,devices)
        if(type==='custom'&&label==='Album notes') return albumNotes(s,panel,value,valid)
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

// The library is always locked on entry, on navigation and after closing an
// album. No automatic lookup by pairing ID, account, cookie or selected file.
function showLibrary() {
    if(resetting) return
    clearSession()
    browse={controller:new AbortController(),links:[]}
    $('practice').hidden=true
    $('library').hidden=$('gate').hidden=false
    $('library-list').hidden=$('drop').hidden=$('library-actions').hidden=true
    $('privacy').hidden=$('delivery').hidden=$('erase').hidden=true
    $('headline').textContent='My music'
    $('intro').textContent='Open the library saved in this browser.'
    $('unlock-library').disabled=false
    $('unlock-phrase').focus()
}
function selection(copy,vault) {
    clearSession()
    const controller=new AbortController()
    const s=session={copy,vault,controller,file:library.source(copy,controller.signal),
        photos:[],cover:[],generation:0,tab:0,repeat:0,started:performance.now(),lastMedia:0}
    $('close').hidden=false
    $('library-actions').hidden=$('drop').hidden=$('delivery').hidden=true
    unlock(s)
}
function action(node,label,fn) {
    const button=create(node,'button',label)
    button.onclick=fn
    return button
}
function fileInput(node,title,multiple=false) {
    const input=create(create(node,'label',title),'input','')
    input.type='file'
    input.multiple=multiple
    return input
}
function saveLink(b,node,data,name,label) {
    const link=create(node,'a',label)
    link.download=name
    link.href=URL.createObjectURL(data instanceof Blob?data:new Blob([data]))
    b.links.push(link.href)
}
function toolsFor(b,card,copy) {
    const {signal}=b.controller
    let busy=false
    function operation(running) {
        busy=running
        prepare.disabled=busy||!!links.childElementCount
        if(copy.unit) check.disabled=busy
    }
    function uncheck() {
        copy.backed=false
        card.querySelector('.backup-state').textContent='Backup unchecked'
        if(status.textContent.startsWith('Backup verified')) status.textContent=''
    }
    function clearLinks() {
        for(const a of links.querySelectorAll('a')) URL.revokeObjectURL(a.href)
        links.replaceChildren()
        prepare.disabled=busy
    }
    const buttons=create(card,'div','')
    buttons.className='actions'
    const status=create(card,'small','')
    status.setAttribute('role','status')
    const links=create(card,'div','')
    links.className='actions'
    if(copy.unit) {
        const play=action(buttons,'Open album',()=>selection(copy,b.vault))
        play.className='main'
    } else if(online) {
        const link=create(buttons,'a','Claim with insert')
        link.href='/vp3-claim.php'
        link.rel='noreferrer'
    }
    const prepare=action(buttons,copy.unit?'Back up purchase':'Export factory file',async()=>{
        operation(true)
        try {
            const blob=await library.exportCopy(copy,signal,n=>status.textContent='Preparing · '+n+'%')
            if(browse!==b) return
            if(!copy.unit) {
                saveLink(b,links,blob,'Album.vp3','Save .vp3')
                status.textContent='Activation needed. Keep the matching insert.'
                return
            }
            // Damage to an optional record must never strand the original.
            // Offer intact files with an explicit warning if a sidecar fails.
            const [saved,trust]=await Promise.allSettled([library.readHistory(b.vault,copy),records(copy)])
            if(browse!==b) return
            const history=saved.value?.revision===copy.revision?saved.value:null
            const current=trust.value?.current
            const latest=current && !equal(current,copy.snapshot)
            const matched=equal(current,copy.archive?.current)
            if(!matched||!history) uncheck()
            saveLink(b,links,blob,'Album.vp3','Save .vp3')
            saveLink(b,links,copy.root,'publisher-root.bin','Save root')
            saveLink(b,links,copy.snapshot,'snapshot.vp3t','Save snapshot')
            if(latest) saveLink(b,links,current,'current.vp3t','Save newer snapshot')
            if(matched && copy.archive.proof) {
                saveLink(b,links,copy.archive.incident,'incident.vp3t','Save incident statement')
                saveLink(b,links,copy.archive.proof,'proof.vp3p','Save independent proof')
            }
            for(const [i,file] of (history?.files||[]).entries())
                saveLink(b,links,file,'Update-'+(i+1)+'.vp3u','Save update '+(i+1))
            if(!history||!current) throw Error('incomplete_history')
            status.textContent='Save every file. Keep the listener backup and its secret separately.'+
                (latest&&!matched?' Check this backup with the newer snapshot and any required independent proof before relying on it.':'')
        } catch(err) {
            if(copy.unit) uncheck()
            status.textContent=(links.childElementCount?'Incomplete backup · ':'')+message(err)
        } finally {operation(false)}
    })
    if(!copy.unit) return
    b.invalidate.push((name,id)=>{
        if((name && name!=='vp3:public-trust:'+hex(copy.root)) || (id && id!==copy.id)) return
        uncheck()
        clearLinks()
    })
    const panel=create(card,'details','')
    create(panel,'summary','Check backup')
    create(panel,'p','Check the exported files without saved access. Verify your publisher root independently. A successful check saves any required signed proof in this private library. Keep the secret separate.')
    const album=fileInput(panel,'Personal .vp3')
    const proof=fileInput(panel,'Publisher root and original snapshot',true)
    const backup=fileInput(panel,'Listener backup')
    const updates=copy.revision?fileInput(panel,'All matching .vp3u files',true):null
    const secret=create(create(panel,'label','Recovery secret'),'input','')
    secret.type='password'
    secret.autocomplete='off'
    secret.maxLength=80
    const latest=fileInput(panel,'Newer signed snapshot, if issued')
    const incident=fileInput(panel,'Incident statement, if required')
    const witness=fileInput(panel,'Independent proof for this copy, if required')
    const check=action(panel,'Verify backup',async()=>{
        const file=album.files[0],key=backup.files[0],pass=secret.value.trim()
        secret.value=''
        operation(true)
        status.textContent='Verifying the independent backup…'
        uncheck()
        const original=[...proof.files],changes=updates?[...updates.files]:[]
        const update=latest.files[0],policy=incident.files[0],receipt=witness.files[0]
        try {
            const attempt=await library.beginBackup(copy,signal)
            channel?.postMessage({recheck:copy.id})
            if(!file||!key||key.size>512||!pass) throw Error('backup')
            const pinned=await proofs(original)
            if(!equal(pinned.root,copy.root)||!equal(pinned.snapshot,copy.snapshot)) throw Error('trust_conflict')
            const trust=await backupRecords(copy,update,policy,receipt)
            await library.compareBackup(copy,file,signal)
            const reader=await openRecovery(file,{...trust,backup:new Uint8Array(await key.arrayBuffer()),
                secret:pass,hash:await fileHashes(file.size,fullHash),signal})
            if(!reader.verify) throw Error(reader.info.status)
            const result=await reader.verify()
            if(result.info.status!=='usable'||result.info.unit!==copy.unit) throw Error('invalid')
            if(updates) {
                const history=await library.readHistory(b.vault,copy)
                const checked=await practiceHistory(result,changes,new Uint8Array(await key.arrayBuffer()),pass)
                if(checked.records.length!==history.records.length ||
                    !checked.records.every(x=>history.records.some(y=>equal(x,y)))) throw Error('invalid_update')
                updates.value=''
            }
            if(browse!==b) return
            // Finish under the same trust lock used for public updates.
            await confirmRecords(copy,trust,async()=>{
                await library.verifiedBackup(b.vault,copy,signal,attempt,trust,result)
                if(browse!==b) return
                clearLinks()
                status.textContent='Backup verified · Back up purchase includes the checked records. Keep a second copy elsewhere.'
                card.querySelector('.backup-state').textContent='Backup verified'
            })
            for(const field of [album,backup,proof,latest,incident,witness]) field.value=''
            panel.open=false
        } catch(err){status.textContent=message(err)}
        finally {operation(false)}
    })
}
async function displayLibrary(b) {
    b.invalidate=[]
    const copies=await library.listCopies(b.vault)
    // A retained copy may have a newer signed snapshot than another under
    // the same root. Resolve each root before showing any positive labels.
    const newest=new Map()
    for(const copy of copies) {
        if(b!==browse) return
        if(!copy.archive) continue
        const name=hex(copy.root)
        if(newest.get(name)===null) continue
        try {newest.set(name,(await records(copy)).current)}
        catch {newest.set(name,null)}
    }
    for(const copy of copies)
        if(copy.backed && !equal(copy.archive.current,newest.get(hex(copy.root)))) copy.backed=false
    if(b!==browse) return
    const panel=$('library-list')
    panel.replaceChildren()
    revoke(b.links)
    $('library-status').textContent=''
    if(!copies.length) {
        $('library-status').textContent='No saved copies opened. Check your passphrase or restore your personal file.'
        $('gate').hidden=false
        return
    }
    $('gate').hidden=true
    panel.hidden=false
    $('intro').textContent='This browser only · Close and lock before you share the device.'
    for(const copy of copies) {
        const card=create(panel,'article','')
        create(card,'h2',copy.unreadable?'Unable to read this entry':copy.title)
        if(!copy.unreadable) {
            create(card,'p',copy.artist+' · '+sizeLabel(copy.size))
            create(card,'small',copy.unit?'Copy '+copy.unit.slice(-8)+' · Verified at import':
                'Pending · Unverified factory copy')
            if(copy.unit) create(card,'small','Credential v'+copy.device.version+(copy.revision?' · Protected updates saved':''))
            if(copy.unit) create(card,'small',copy.backed?'Backup verified':'Backup unchecked').className='backup-state'
            toolsFor(b,card,copy)
        }
        action(card,'Remove download',async()=>{
            if(!confirm('Remove this local download and its saved position? Keep your personal file and recovery items elsewhere first.')) return
            try {
                await library.removeCopy(copy)
                channel?.postMessage({remove:copy.id})
                if(b===browse) showLibrary()
            } catch {if(b===browse) $('library-status').textContent=messages.storage}
        }).className='danger'
    }
}
$('library-open').onclick=showLibrary
$('lock-library').onclick=()=>{clearSession();channel?.postMessage({lock:true})}
$('unlock-library').onclick=async()=>{
    const b=browse
    if(!b) return
    $('unlock-library').disabled=true
    const phrase=$('unlock-phrase').value
    $('unlock-phrase').value=''
    $('library-status').textContent='Opening this library…'
    try {
        b.vault=await library.enter(phrase)
        if(b===browse) await displayLibrary(b)
    } catch(err) {if(b===browse) $('library-status').textContent=message(err)}
    finally {if(b===browse) $('unlock-library').disabled=false}
}
$('unlock-phrase').onkeydown=e=>{if(e.key==='Enter'&&!$('unlock-library').disabled) $('unlock-library').click()}
$('discard-imports').onclick=async()=>{
    if(!confirm('Discard unfinished imports across Music tabs? Any import in progress will need to restart. Saved purchases stay intact.')) return
    try {await library.clearStaging();say('Unfinished imports discarded. Reselect your source to start again.')}
    catch {say(messages.storage)}
}
function endDelivery() {
    delivery=null
    try {sessionStorage.removeItem('vp3:delivery')} catch {}
}
function quarantine(hold) {
    resetting=hold
    $('reset-alert').hidden=!hold
    $('library-open').disabled=$('file').disabled=$('delivery').disabled=hold
    if(hold) {
        $('privacy').hidden=false
        $('privacy').open=true
        $('erase').hidden=true
    }
}
async function reviewReset() {
    if(!persist) return
    try {
        const state=await library.eraseState()
        if(state==='interrupted') {
            endDelivery()
            clearSession()
            quarantine(true)
        } else if(state==='cleared') {
            quarantine(false)
            $('reset-state').textContent='Previous reset cleared this site’s Music databases. External files and other profiles were not checked.'
        }
    } catch {
        // Use once still works when browser storage is unavailable.
        $('reset-state').textContent='Unable to verify Music storage. Do not hand over this device.'
    }
}
$('reset-music').onclick=async e=>{
    if(!e.isTrusted || $('reset-music').disabled ||
        prompt('This deletes ALL local Music albums, access and private history in this browser. Make sure all listeners have backups. Type RESET to continue.')!=='RESET') return
    endDelivery()
    clearSession()
    quarantine(true)
    $('reset-music').disabled=true
    $('reset-state').textContent='Reset requested. Checking both Music databases…'
    channel?.postMessage({reset:true})
    try {
        await library.reset()
        quarantine(false)
        $('erase').hidden=true
        channel?.postMessage({reset:true,check:true})
        $('reset-state').textContent='Cleared and checked both Music databases for this site. This is not proof of physical erasure.'
        say('Music storage reset. Files saved elsewhere are unchanged.')
    } catch {
        $('reset-state').textContent='Reset interrupted. Do not transfer this device. Retry after checking browser storage.'
        say('Reset incomplete. Check browser storage before sharing this device.')
    } finally {$('reset-music').disabled=false}
}
// Revoke prepared downloads and stale positive labels, without interrupting
// the listener's existing grant or revealing album data to other tabs.
function invalidateBackups(name,id) {
    for(const invalidate of browse?.invalidate||[]) invalidate(name,id)
    const copy=session?.copy
    if(!copy || (name && name!=='vp3:public-trust:'+hex(copy.root)) || (id && id!==copy.id)) return
    copy.backed=false
    $('verification').textContent=$('verification').textContent.replace('Backup verified','Backup unchecked')
}
addEventListener('storage',e=>{
    if(!e.key || e.key.startsWith('vp3:public-trust:')) invalidateBackups(e.key)
})
addEventListener('vp3-trust-change',e=>invalidateBackups(e.detail))
if(channel) channel.onmessage=({data})=>{
    if(data?.recheck) invalidateBackups(null,data.recheck)
    if(data?.reset) {endDelivery();quarantine(true)}
    if(data?.reset || data?.lock || (data?.history && (browse||data.history===session?.copy?.id)) || (data?.remove && (browse || data.remove===session?.copy?.id))) clearSession()
    if(data?.check) reviewReset()
}
// iOS Files can background Safari while the trusted system picker owns the
// screen. Preserve the form for that round trip only, with a bounded grace.
let picker=null,timeout=0,returnTimer=0
function finishPicker() {
    clearTimeout(timeout)
    clearTimeout(returnTimer)
    picker=null
}
document.addEventListener('click',e=>{
    if(!e.isTrusted || !e.target.matches?.('input[type=file]')) return
    finishPicker()
    picker={field:e.target,until:Date.now()+120000}
    timeout=setTimeout(()=>{finishPicker();if(document.hidden) clearSession()},120000)
},true)
for(const event of ['change','cancel']) document.addEventListener(event,e=>{
    if(picker?.field===e.target) finishPicker()
},true)
document.addEventListener('visibilitychange',()=>{
    if(picker) {
        if(Date.now()>picker.until) {clearSession();return}
        if(!document.hidden) returnTimer=setTimeout(finishPicker,1000)
        return
    }
    if(document.hidden && session?.engine && !session.engine.paused) mask(true)
    if(document.hidden && $('practice').open) recovery.reset()
    if(document.hidden && (browse || (session && (!session.engine || session.engine.paused)))) clearSession()
})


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
    if(!confirm('Remove earlier player credentials and positions? This leaves My music untouched. Keep your backups.')) return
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
$('file').disabled=false
reviewReset()
$('practice').removeAttribute('inert')
if(!online) $('offline-note').textContent=recovery.pinned?'Offline player · Signed test history included. Keep your earlier reader.':'Offline player · Keep your previous working player until you have successfully opened the album here.'
