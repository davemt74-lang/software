// Run on Node 24 with the paired checkout path. Only public SDK files are read.
import assert from 'node:assert/strict'
import {readFile} from 'node:fs/promises'
import {resolve} from 'node:path'
import {fileURLToPath} from 'node:url'
import {authorizePort,capabilities,negotiate,CONTROL_LIMIT,SESSION_LIMIT} from '../assets/vp3-player/control.mjs'
const root=fileURLToPath(new URL('..',import.meta.url))
import {createHash} from 'node:crypto'
const readPins=async dir=>JSON.parse(await readFile(resolve(dir,'vp3-music-sdk-v1.json'),'utf8'))
const pins=await readPins(resolve(root,'docs/music-listening'))
assert.deepEqual(pins,await readPins(resolve(process.argv[2],'docs')))
assert.deepEqual(pins.capabilities,capabilities)
for(const file of ['control.mjs','controller.php','devices.mjs','library.mjs','audio.mjs','app.mjs'])
    assert.ok(pins.sha256['assets/vp3-player/'+file])
for(const [file,digest] of Object.entries(pins.sha256)){
    assert.match(file,/^assets\/vp3(?:m|-player)[a-z0-9./-]*$/)
    assert.ok(!file.includes('..'))
    for(const dir of [root,process.argv[2]])
        assert.equal(createHash('sha256').update(await readFile(resolve(dir,file))).digest('hex'),digest,file)
}
const peer={v:1,format:'VP3M 1.1',requires:['occurrence'],futureTheme:'unknown'}
assert.equal(negotiate(peer),capabilities)
assert.equal(negotiate({...peer,format:'VP3M 1.0'}),capabilities)
for(const bad of [{v:2},{format:'VP3M 1.2'},{requires:['remote-keys']},{requires:null},{v:0},{v:true}]){
    assert.throws(()=>negotiate({...peer,...bad}))
}
assert.equal(CONTROL_LIMIT,16384)
assert.equal(SESSION_LIMIT,3600*1000)
function pair() {
    const {port1:owner,port2:remote}=new MessageChannel()
    const events=[]
    let n=0,active=true
    const enrollment=authorizePort(owner,peer,{
        active:()=>active,count:()=>3,durationMs:()=>312000,playing:()=>true,
        apply:(a,v)=>events.push([a,v])
    },{now:()=>n})
    const next=()=>new Promise((resolve,reject)=>{
        const timer=setTimeout(()=>reject(Error('timeout')),2000)
        remote.once('message',value=>{clearTimeout(timer);resolve(value)})
    })
    return {events,close(){enrollment.disconnect();remote.close()},
        expire:()=>{n=SESSION_LIMIT},rollback:()=>{n=-1},revoke:()=>{active=false},
        next,async send(input){const pending=next();remote.postMessage(input);return pending}}
}
const good=pair()
const intro=await good.next()
assert.deepEqual(Object.keys(intro).sort(),['actions','session','v'])
assert.match(intro.session,/^[0-9a-f]{32}$/)
let seq=0
for(const [action,fields] of [['play',{}],['seek',{ms:42}],['next',{}],['previous',{}],['select',{index:2}],['pause',{}],['status',{}]]){
    const reply=await good.send(JSON.stringify({v:1,session:intro.session,seq:++seq,action,...fields}))
    assert.deepEqual(reply,{v:1,seq,playing:true})
}
assert.equal(good.events.length,6)
assert.deepEqual(good.events[4],['select',2])
assert.equal((await good.send(JSON.stringify({v:1,session:intro.session,seq,action:'play'}))).end,true)
assert.equal(good.events.length,6)
good.close()
let denied=0
for (const bad of ['expire','rollback','revoke','oversize','duplicate','malformed','wrong-channel',
    ...['backup','restore','unlock','erase','claim','export','reissue','list','inspect','wallet','output','enroll','history','transfer'].map(action=>({action})),
    {session:intro.session},{v:0},{seq:2},{seq:true},{seq:0},{action:'seek',ms:-1},{action:'seek',ms:312001},
    {action:'select',index:3},{action:'select',index:false},{action:'select',index:0.1},{media:'A'},{action:'play',user:'owner'}]){
    const test=pair()
    try {
        const {session}=await test.next()
        if(['expire','rollback','revoke'].includes(bad)) test[bad]()
        const request={v:1,session,seq:1,action:'play',...(typeof bad==='object'?bad:{})}
        const response=await test.send(bad==='oversize'?' '.repeat(CONTROL_LIMIT)+JSON.stringify(request):
            bad==='duplicate'?'{"action":"erase",'+JSON.stringify(request).slice(1):
            bad==='malformed'?'{':bad==='wrong-channel'?request:JSON.stringify(request))
        assert.deepEqual(response,{v:1,end:true})
        assert.equal(test.events.length,0)
        denied++
    }finally{test.close()}
}
console.log('PASS two products, 7 approved commands, repeat occurrence, revocation, monotonic expiry, clock rollback, 16 KiB bound, replay and',denied,'denials')
