// Dated evidence is independent of playback. Never replace the signed album
// or fall back to its older credits when retained history is unreadable.
import {hex,equal} from '../vp3m/wire.mjs'
import {reviewUpdates} from '../vp3m/corrections.mjs'
import {readHistory,writeHistory} from './library.mjs'

const MiB=1048576
function add(parent,tag,text='',style='') {
    const node=document.createElement(tag)
    node.textContent=text
    if(style) node.className=style
    parent.append(node)
    return node
}
function date(unix) {
    const d=new Date(1000*unix)
    return Number.isFinite(d.getTime())?d.toISOString().slice(0,10):'Date unavailable'
}
function field(panel,label,id,type,multiple=false) {
    const node=add(add(panel,'label',label),'input')
    node.type=type
    node.id=id
    node.multiple=multiple
    node.autocomplete='off'
    if(type==='password') {node.maxLength=80;node.spellcheck=false}
    return node
}
const alive=s=>!s.controller.signal.aborted
export async function loadHistory(s) {
    if(!s.full?.recordingContext) return
    try {
        const state=s.copy?await readHistory(s.vault,s.copy):{files:[],records:[],revision:null}
        const review=await reviewUpdates(s.full,{records:state.records})
        if(!alive(s)) return
        s.history=state
        s.review=review
        if(s.copy && s.copy.revision!==state.revision) {
            s.copy.revision=state.revision
            s.copy.backed=false
        }
    } catch {
        if(s.copy) s.copy.backed=false
        s.history=null
        s.review=null
        s.updateNote='The recorded history could not be verified. Credits are hidden. Keep all earlier copies for repair.'
    }
}

function limits(files) {
    if(files.length>64 || files.some(f=>!f.size||f.size>MiB)||
        files.reduce((n,f)=>n+f.size,0)>16*MiB) throw Error('capacity')
}
export async function practiceHistory(result,files,backup,secret) {
    limits(files)
    const checked=await reviewUpdates(result,{files,backup,secret})
    if(files.length&&!checked.records.length) throw Error('invalid')
    if(checked.disputed || checked.pending) throw Error('incomplete_history')
    return checked
}
async function importFiles(s,selected,backup,secret) {
    limits(selected)
    if(!s.history || !backup || !secret || !selected.length || backup.size>512) throw Error('backup')
    const signal=s.controller.signal
    const pending=[]
    for(const f of selected) {
        if(signal.aborted) return
        pending.push(new Uint8Array(await f.arrayBuffer()))
    }
    const key=new Uint8Array(await backup.arrayBuffer())
    const next=await reviewUpdates(s.full,{records:s.history.records,files:pending,backup:key,secret})
    if(signal.aborted) return
    if(!next?.records?.length) throw Error('invalid')
    const files=s.history.files.slice()
    if(next.records.length===s.history.records.length &&
        next.records.every(x=>s.history.records.some(y=>equal(x,y)))) {
        s.updateNote='These changes are already in your history.'
        return
    }
    for(const bytes of pending) if(!files.some(item=>equal(item,bytes))) files.push(bytes)
    if(files.length>64||files.reduce((n,f)=>n+f.length,0)>16*MiB) throw Error('capacity')
    const state={files,records:next.records,revision:s.history.revision}
    if(s.copy) state.revision=await writeHistory(s.vault,s.copy,state,signal)
    if(signal.aborted) return
    s.history=state
    s.review=next
    s.updateNote=s.copy?'Signed history saved. Export a new backup with the updates.':
        'Signed history verified for this session. Keep the protected updates with your original album.'
}

export async function applyCorrections(s,files,backup,secret) {
    if(s.updating) return
    s.updating=true
    try {await importFiles(s,files,backup,secret)}
    catch(e) {
        const hints={
            history_changed:'Another tab changed this history. Reopen this copy before importing again.',
            space:'Free space and try again. The previous history is unchanged.',
            capacity:'Choose up to 64 updates, 1 MiB each and 16 MiB total per copy.',
            backup:'Select the protected updates and matching owner backup and enter the separate secret.'
        }
        s.updateNote=hints[e.message]||'Could not verify these updates for this copy. Check the backup and the files. Your music and saved history are unchanged.'
        if(e.message==='history_changed') {s.review=null;s.history=null}
    } finally {s.updating=false}
}
function summary(review,panel) {
    if(!review) return
    if(review.disputed) add(panel,'p','Conflicting history · Affected statements are hidden pending review.','notice')
    if(review.pending) add(panel,'p','Missing earlier changes · Keep these updates and import the missing files.','notice')
}
export function recordPanel(s,panel,track) {
    const origin=s.edition[9].find(o=>[1,2,3].every((x,i)=>equal(o[x],track[[1,2,7][i]])))
    add(panel,'p','Recording history describes the supplied evidence. It does not prove a human performance.')
    if(origin) add(panel,'p','Declared origin · '+origin[4])
    if(!s.full) return void add(panel,'p','Choose Verify all to check signed statements.')
    if(!s.review) return void add(panel,'p',s.updateNote||'No verified statements are available for this recording.')
    const rows=s.review.occurrences[hex(track[0])]||[]
    summary(s.review,panel)
    if(!rows.length) add(panel,'p','No verified statements for this recording.')
    for(const fact of rows) {
        const card=add(panel,'article','','statement')
        add(card,'h3',[fact[12],fact[13]].filter(Boolean).join(' · '))
        const declaration=fact[14]==='declaration'||fact[14].startsWith('Artist declaration')
        const label=declaration?'Artist declaration':fact[14]
        add(card,'p',[fact[11],label,...fact[17]].join(' · '))
        const rate=s.assets.get(hex(fact[6]))[4][0]
        if(fact[10]) {
            const seconds=x=>String(Number((x/rate).toFixed(3)))
            add(card,'p','Coverage · '+fact[10].map(([a,b])=>seconds(a)+'–'+seconds(b)+' s').join(', '))
        } else add(card,'p','Timing unknown')
        const part=fact[8]&&origin?.[6].find(p=>hex(p[0])===hex(fact[8]))
        if(part?.[9]?.length) add(card,'p',part[9].join(' · '))
        add(card,'small','Signed '+date(fact[16])+' · Policy '+fact[15]+' · Issuer '+hex(fact[2]).slice(-8))
    }
    if(s.full.info.evidenceUnavailable.length) add(panel,'p','Some edition evidence is unavailable.')
    add(panel,'p','Based on files available here. Later changes may exist. Open Edition for signed updates.')
}

// The public image contains no source media, private edition IDs or serials.
function publicCard(panel,issue,valid,s) {
    const show=add(panel,'button','Preview redacted card','outline')
    show.onclick=()=>{
        if(!valid()) return
        show.remove()
        const canvas=add(panel,'canvas','','redacted-card')
        canvas.width=900
        canvas.height=490
        canvas.setAttribute('aria-label','Signed edition · Issue and listener details omitted')
        const c=canvas.getContext('2d')
        c.fillStyle='#101b1a'
        c.fillRect(0,0,900,490)
        c.strokeStyle='#374e40'
        for(let r=64;r<400;r+=12) {c.beginPath();c.arc(860,205,r,0,2*Math.PI);c.stroke()}
        c.fillStyle='#b9ef9e'
        c.font='bold 36px sans-serif'
        c.fillText('.vp3',60,83)
        c.font='bold 68px sans-serif'
        c.fillStyle='#fff'
        c.fillText('Signed edition',60,237)
        c.font='32px sans-serif'
        c.fillText('Run limit · '+issue.total,60,310)
        c.font='24px sans-serif'
        c.fillStyle='#c0ceca'
        c.fillText('Display card only · No personal details',60,432)
        canvas.toBlob(blob=>{
            if(!blob||!valid()) return
            const a=add(panel,'a','Save redacted PNG')
            a.download='VP3-edition.png'
            a.href=URL.createObjectURL(blob)
            s.photos.push(a.href)
        },'image/png')
    }
}

export function editionPanel(s,panel,valid,refresh) {
    const info=s.full?.info
    if(!info) return void add(panel,'p','Use Verify all to check the issue and recording history.')
    const issue=info.issue
    if(issue) {
        const card=add(panel,'article','','issue-card')
        add(card,'small','ORIGINAL ISSUE   /   '+date(issue.issued))
        add(card,'strong',String(issue.number).padStart(3,'0')+' / '+issue.total)
        add(card,'h3','Issue signature verified')
        add(card,'p','Authorized distributor · Run '+issue.run.slice(-8)+' · Limit '+issue.total)
        add(panel,'p','This signed number identifies the original issue. It cannot certify a performer, a present owner or the number of copies in circulation.')
        publicCard(panel,issue,valid,s)
    } else if(info.issueInvalid) add(panel,'p','Unverified issue card. Keep your copy and request a repair.','notice')
    else add(panel,'p','No signed number is available for this edition.')
    add(panel,'h3','Included offline')
    const items=add(panel,'ul','','inventory')
    const profile=s.album.info.profile
    add(items,'li',profile.format+' · '+s.tracks.length+' tracks · MP3')
    for(const tab of s.edition[7]) add(items,'li',tab[1])
    add(panel,'p','This edition is a fixed copy. Later gallery posts and online additions remain on the artist’s site.')
    const logs=s.review?.history||[]
    add(panel,'h3','Recording history')
    summary(s.review,panel)
    if(!logs.length) add(panel,'p','No additional verified history.')
    for(const row of logs) {
        const group=add(panel,'details','','history-line')
        add(group,'summary',row.role+' · '+row.state+' · '+date(row.asOf))
        add(group,'p','Statement '+row.id.slice(-8)+' · Revision '+row.serial)
        for(const change of row.changes)
            add(group,'p','#'+change.serial+' · '+date(change.when)+' · '+change.state+(change.reason?' · '+change.reason:''))
    }
    const report=add(panel,'p',s.updateNote||'','update-report')
    report.id='update-report'
    report.setAttribute('role','status')
    if(!s.history) return
    if(s.history.files.length) {
        const downloads=add(panel,'details','','history-downloads')
        add(downloads,'summary','Save protected updates ('+s.history.files.length+')')
        for(const [i,bytes] of s.history.files.entries()) {
            const a=add(downloads,'a','Save update '+(i+1))
            a.download='Update-'+(i+1)+'.vp3u'
            a.href=URL.createObjectURL(new Blob([bytes]))
            s.photos.push(a.href)
        }
    }
    const section=add(panel,'details','','history-import')
    add(section,'summary','Import signed corrections')
    add(section,'p','Free · Updates affect dated recording statements only. Your album, tracks and purchase stay unchanged. You can select several files in any order.')
    const files=field(section,'Protected updates (.vp3u)','history-files','file',true)
    const key=field(section,'Owner backup (.vp3b)','history-backup','file')
    const password=field(section,'Separate secret','history-secret','password')
    const size=add(section,'p')
    const apply=add(section,'button','Verify and apply','outline')
    apply.disabled=true
    files.onchange=()=>{
        const count=files.files.length
        const kib=Math.ceil([...files.files].reduce((n,f)=>n+f.size,0)/1024)
        size.textContent=count+' selected · '+kib+' KiB · '+(s.copy?'Save in this library':'Use this session only')
        apply.disabled=!count
    }
    apply.onclick=async()=>{
        if(!valid()||s.updating) return
        const secret=password.value.trim()
        password.value=''
        apply.disabled=true
        apply.textContent='Checking updates…'
        await applyCorrections(s,[...files.files],key.files[0],secret)
        if(alive(s)) refresh()
    }
}
