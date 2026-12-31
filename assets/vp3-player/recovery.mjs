// Local recovery never requests a service code or remote verification.
// Store only signed public history after an explicit update. Album coverage,
// listener data, one-use secrets and download URLs live in this view only.
import {equal,hex} from '../vp3m/wire.mjs'
import {installedTrust} from '../vp3m/trust.mjs'
import {openRecovery,recoveryTrust,readRecovery} from '../vp3m/recovery-trust.mjs'
import {recoverGuest,rewrapGuest} from '../vp3m-guest.mjs'
import {practiceHistory} from './edition.mjs'
import {fileHashes} from './fast-hash.mjs'

const $=id=>document.getElementById(id)
const decode=s=>Uint8Array.from(atob(s),c=>c.charCodeAt(0))
const pinned=globalThis.VP3_RETAINED
const anchor=pinned && Object.fromEntries(Object.entries(pinned).map(([key,data])=>[key,decode(data)]))
const accepted=new Map()
async function bytes(file,max) {
    if(!file || !file.size || file.size>max) throw Error('invalid')
    return new Uint8Array(await file.arrayBuffer())
}
async function optional(id,max) {
    const f=$(id).files[0]
    return f?bytes(f,max):undefined
}
function base64(raw) {
    let s=''
    for(let i=0;i<raw.length;i+=8192) s+=String.fromCharCode(...raw.subarray(i,i+8192))
    return btoa(s)
}
export async function records(original,update,incident,proof,commit) {
    if(anchor && original && !equal(anchor.root,original.root)) throw Error('trust_conflict')
    const {root,snapshot}=original || anchor || {}
    if(!root || !snapshot) throw Error('trust_required')
    const name='vp3:public-trust:'+hex(root)
    async function check() {
        let retained=anchor?.current || snapshot
        for(const cached of [original?.archive?.current,accepted.get(name),saved(name)]) {
            if(!cached || equal(cached,retained)) continue
            const a=await installedTrust(root,retained),b=await installedTrust(root,cached)
            if(a.generation>b.generation) await installedTrust(root,retained,cached)
            else {await installedTrust(root,cached,retained);retained=cached}
        }
        const current=update || retained
        const out={root,snapshot,current,retained,incident:incident||anchor?.incident,proof}
        await recoveryTrust(out)
        const previous=accepted.get(name)
        accepted.set(name,current)
        if(previous && !equal(previous,current))
            dispatchEvent(new CustomEvent('vp3-trust-change',{detail:name}))
        if(update) {
            try {localStorage.setItem(name,base64(current))}
            catch { $('reader-mode').textContent='Public update held for this session only. Keep the signed update with your reader.' }
        }
        if(commit) await commit(out)
        return out
    }
    return navigator.locks?.request?navigator.locks.request(name,check):check()
}
// The user must bring the newer signed snapshot to the rehearsal. The
// browser's retained floor rejects rollback but cannot stand in for a file
// missing from the independent archive.
export async function backupRecords(copy,latest,incident,proof) {
    const [update,policy,witness]=await Promise.all([
        latest && bytes(latest,1048576),incident && bytes(incident,4096),proof && bytes(proof,4096)])
    const trust=await records(copy,update,policy,witness)
    if(!update && !equal(trust.current,copy.snapshot)) throw Error('latest_required')
    return trust
}
export function confirmRecords(copy,expected,commit) {
    return records(copy,null,null,null,({current})=>{
        if(!equal(current,expected.current)) throw Error('history_changed')
        return commit()
    })
}
function saved(name) {
    let value
    try {value=localStorage.getItem(name)} catch {return null}
    if(!value) return null
    if(value.length>1400000) throw Error('trust_conflict')
    return decode(value)
}
const fields=['kit-files','kit-proof','kit-backup','kit-secret','kit-corrections','kit-latest','kit-incident','kit-receipt']
async function fromFiles(files,parse) {
    return anchor && !files.length?null:parse(files)
}
export async function restoreOptions(files,parse) {
    return records(await fromFiles(files,parse),await optional('latest',1048576),
        await optional('incident',4096),await optional('receipt',4096))
}
export {openRecovery}
export function recoveryPanel(parse,hash,message) {
    $('kit-trust').hidden=!!anchor
    $('reader-mode').textContent=anchor?
        'Development reader · Bundled MP3 decoder and signed test history. Only editions under this retained test root can open here.':
        'Keep trusted publisher files apart from the album. Use an independently verified reader and check the delivery source first.'
    let job=null,url=null,owner=null
    function dropNew() {
        if(url) URL.revokeObjectURL(url)
        url=null
        $('rotation').hidden=true
        $('save-backup').removeAttribute('href')
        $('new-secret').value=''
        $('new-secret').type='password'
        $('reveal').textContent='Show secret'
    }
    function stop() {
        job?.abort()
        job=owner=null
        dropNew()
        $('coverage').textContent=''
        $('coverage-list').replaceChildren()
        $('rotate').hidden=true
        $('rotate').disabled=$('practice-run').disabled=false
    }
    function reset() {
        stop()
        for(const field of [...fields,'latest','receipt','incident']) $(field).value=''
        $('practice').open=$('updates').open=false
    }
    for(const field of fields) $(field).oninput=stop
    $('practice').ontoggle=()=>{if(!$('practice').open) reset()}
    $('clear-kit').onclick=reset
    $('practice-run').onclick=async()=>{
        stop()
        const task=job=new AbortController()
        const files=[...$('kit-files').files],pass=$('kit-secret').value.trim()
        const key=$('kit-backup').files[0]
        $('kit-secret').value=''
        $('practice-run').disabled=true
        const progress=$('coverage')
        try {
            if(!files.length || !key || key.size>512 || !pass) throw Error('backup')
            const changes=[...$('kit-corrections').files]
            if(changes.length && files.length!==1) throw Error('one_copy')
            const trust=await records(await fromFiles([...$('kit-proof').files],parse),
                await optional('kit-latest',1048576),await optional('kit-incident',4096),await optional('kit-receipt',4096))
            const profile=await recoverGuest(key,pass).catch(()=>{throw Error('locked')})
            const verified=new Set()
            let count=0
            for(const [index,file] of files.entries()) {
                if(job!==task) return
                progress.textContent='Checking '+(index+1)+' of '+files.length+'…'
                let label
                try {
                    const result=await readRecovery(file,{...trust,backup:profile.backup,secret:pass,
                        signal:task.signal,hash:await fileHashes(file.size,hash)})
                    const {info}=result
                    if(info.status!=='usable') throw Error(info.status)
                    if(changes.length) await practiceHistory(result,changes,profile.backup,pass)
                    verified.add(info.unit)
                    count++
                    label='Verified · '+info.unit.slice(-8)+' · Credential v'+profile.version+(changes.length?' · Updates verified':'')
                } catch(e) {label='Unchecked · '+message(e)}
                if(job!==task) return
                const item=document.createElement('li')
                item.textContent=label
                $('coverage-list').append(item)
            }
            progress.textContent=count+' of '+files.length+' verified · '+verified.size+' distinct copies'+
                (count===files.length?' · Keep both backups until the new one passes.':' · Keep all earlier backups. Check the other copies separately.')
            if(count) {owner=profile;$('rotate').hidden=false}
        } catch(e) {if(job===task) progress.textContent=message(e)}
        finally {if(job===task) $('practice-run').disabled=false}
    }
    $('rotate').onclick=async()=>{
        if(!owner) return
        const task=job
        $('rotate').disabled=true
        try {
            const changed=await rewrapGuest(owner.backup,owner.secret)
            if(job!==task) return
            owner=null
            $('save-backup').href=url=URL.createObjectURL(new Blob([changed.backup]))
            $('new-secret').value=changed.secret
            $('rotation').hidden=false
            $('rotate').hidden=true
        } catch(e) {if(job===task) {$('coverage').textContent=message(e);$('rotate').disabled=false}}
    }
    $('reveal').onclick=()=>{
        const show=$('new-secret').type==='password'
        $('new-secret').type=show?'text':'password'
        $('reveal').textContent=show?'Hide secret':'Show secret'
    }
    return {reset,pinned:!!anchor}
}
