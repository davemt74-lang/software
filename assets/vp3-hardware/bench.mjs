import {profiles,boards,decoders,outputs,checks,instruments,fields,counts,review,returnRoute} from './qualification.mjs'
import {outputTrial} from './output.mjs'
import {step} from './rehearsal.mjs'

const by=id=>document.getElementById(id)
const display=(id,text)=>{by(id).textContent=text}
const choose=(id,options)=>{
    for (const [key,value] of Object.entries(options)) by(id).add(new Option(Array.isArray(value)?value[0]:value,key))
}
function download(name,report) {
    const a=document.createElement('a')
    const url=URL.createObjectURL(new Blob([JSON.stringify(report,null,2)+'\n'],{type:'application/json'}))
    a.href=url
    a.download=name+'.json'
    document.body.append(a)
    a.click()
    a.remove()
    setTimeout(()=>URL.revokeObjectURL(url),30000)
}

let stop, timing
function showTiming(result) {
    display('elapsed',result.renderSeconds.toFixed(1)+' s')
    by('progress').value=result.renderSeconds
    display('first',result.firstSignalMs===null?'—':result.firstSignalMs+' ms')
    display('skew',result.worstClockSkewMs+' ms')
    display('stalls',String(result.observedStalls))
}
function finish(result) {
    stop=undefined
    timing=result
    showTiming(result)
    by('play').hidden=false
    by('stop').hidden=true
    by('duration').disabled=false
    by('save-sound').disabled=false
    display('sound-status',{
        unavailable:'Audio unavailable. Check the selected device and retry.',
        incomplete:'No complete browser signal detected. Check the output and retry.',
        interrupted:'Interrupted. Check the selected output before restarting.',
        stopped:'Stopped by you. Partial measurements retained.',
        ended:'Browser trial ended. Save the observations and check the physical output separately.'
    }[result.reason])
}
by('play').disabled=false
by('play').onclick=()=>{
    if (stop) return
    try {
        const seconds=Number(by('duration').value)
        stop=outputTrial(seconds,showTiming,finish)
        timing=null
        by('progress').max=seconds
        by('progress').value=0
        for (const id of ['elapsed','first','skew','stalls']) display(id,'—')
        by('play').hidden=true
        by('stop').hidden=false
        by('stop').focus({preventScroll:true})
        by('save-sound').disabled=true
        by('duration').disabled=true
        display('sound-status','Checking browser output…')
    } catch { display('sound-status','Audio unavailable. Check the selected device and retry.') }
}
by('stop').onclick=()=>stop?.()
by('save-sound').onclick=()=>{
    if (timing) download('vp3-browser-timing',{schema:'vp3.hardware.signal.v1',...timing})
}

choose('role',profiles)
choose('board',boards)
choose('decoder',decoders)
choose('output',outputs)
by('role').disabled=false
const setup=['role','product','scope','board','firmware','reader','edition','decoder','output']
function record() {
    const role=by('role').value
    const data=Object.fromEntries(setup.map(key=>[key,by(key).value]))
    for (const key of fields(role)) data[key]=by('measure-'+key).valueAsNumber
    for (const [key] of checks(role,data.edition)) data[key]=by('check-'+key).checked
    return review(data)
}
function describe() {
    const report=record()
    const count=report.missing.length
    display('decision',{
        'independent-review':'Ready for independent review',
        incomplete:'Trial incomplete',hold:'On hold'
    }[report.disposition])
    const first=count?'Next item · '+report.missing[0]+'.':''
    display('summary',[...report.blockers,count?count+' outstanding.':'',first,
        'No hardware approval or transfer is granted.'].filter(Boolean).join(' '))
}
function clearTrial() {
    const role=by('role').value
    const list=checks(role,by('edition').value)
    by('trial').hidden=!list.length
    by('values').replaceChildren()
    by('observations').replaceChildren()
    for (const key of fields(role)) {
        const [caption,min,max]=instruments[key]
        const input=Object.assign(document.createElement('input'),{
            id:'measure-'+key,type:'number',min,max,step:counts.includes(key)?'1':'any',
            inputMode:'decimal',autocomplete:'off'
        })
        const label=document.createElement('label')
        label.append(caption,input)
        by('values').append(label)
    }
    for (const [key,caption] of list) {
        const input=Object.assign(document.createElement('input'),{
            id:'check-'+key,type:'checkbox',autocomplete:'off'
        })
        const label=document.createElement('label')
        label.className='check'
        label.append(input,caption)
        by('observations').append(label)
    }
    describe()
}
function changeRole() {
    const role=by('role').value
    const [,scope,detail]=profiles[role]
    display('capability',scope)
    display('policy',detail)
    by('reader-label').hidden=['remote','speaker'].includes(role)
    by('edition-label').hidden=by('reader-label').hidden
    by('edition').value='1.0'
    by('reader').value=''
    by('firmware').value=''
    by('scope').value='simulation'
    by('board').value=role==='desktop'?'windows':'other'
    by('decoder').value=role==='remote'?'none':role==='speaker'?'pcm':'native'
    by('output').value=role==='remote'?'none':'local'
    clearTrial()
}
by('role').onchange=changeRole
by('setup').oninput=clearTrial
by('values').oninput=describe
by('observations').onchange=describe
by('save').onclick=()=>download('vp3-device-trial',record())
const preset=['#starter','#s31','#custom'].includes(location.hash)
if (preset) by('role').value=location.hash==='#starter'?'starter':'personal'
changeRole()
if (preset) {
    if (location.hash==='#s31') by('board').value='s31'
    describe()
    by('device').scrollIntoView()
}

const steps={
    empty:['Empty lab','Create synthetic profile','seed','Create six random records. This drill uses no actual credentials.'],
    owned:['Practice profile present','Request practice reset','request','The sample records remain until a separate erase step.'],
    requested:['Quarantine · reset pending','Erase lab samples only','erase','Reload to simulate a restart. No new profile can be created while the reset is pending.'],
    cleared:['Quarantine · proof pending','Verify empty lab','verify','The erase step returned. Reopen the database and independently check for remaining samples.'],
    verified:['Empty lab verified','Create second test profile','replace','No samples were found. Only the disposable database was checked. This says nothing about device erasure.'],
    second:['Second test profile created','Request another practice reset','request','New lab records were created after the empty check. Keep real equipment on hold until independently verified.']
}
let action='inspect', expected
by('step').disabled=false
by('step').onclick=async()=>{
    if (by('step').disabled) return
    by('step').disabled=true
    try {
        const state=await step(action,expected)
        const [title,button,next,detail]=steps[state.phase]
        display('state',title)
        display('step',button)
        display('drill-status',detail)
        action=next
        expected=state.revision
    } catch {
        display('state','Quarantine · unknown state')
        display('step','Recheck lab')
        display('drill-status','Storage is unavailable or the saved state changed. Do not transfer any device on this evidence.')
        action='inspect'
        expected=undefined
    } finally { by('step').disabled=false }
}
by('condition').onchange=()=>display('stock-status',returnRoute(by('condition').value))
by('condition').onchange()
window.addEventListener('pagehide',()=>{
    stop?.()
    timing=null
    by('save-sound').disabled=true
    by('condition').value='unknown'
    by('condition').onchange()
    by('product').value='VP3'
    by('role').value='desktop'
    changeRole()
})
