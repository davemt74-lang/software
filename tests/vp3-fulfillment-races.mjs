// Run with Node 24, PHP with PDO SQLite, and the private worker.
// node tests/vp3-fulfillment-races.mjs ../stoneward
// Every contender opens a fresh PHP process and its own connection to one
// temporary dispatch register. The barrier opens only after all are ready.
import assert from 'node:assert/strict'
import {spawn,spawnSync} from 'node:child_process'
import {once} from 'node:events'
import {createHash,randomBytes} from 'node:crypto'
import {openAsBlob} from 'node:fs'
import {mkdtemp,readFile,writeFile,rename,rm} from 'node:fs/promises'
import {tmpdir} from 'node:os'
import {join,resolve} from 'node:path'
import {fileURLToPath,pathToFileURL} from 'node:url'
import {createGuest,recoverGuest,answerGuest} from '../assets/vp3m-guest.mjs'
import {decode,hex} from '../assets/vp3m/wire.mjs'

const root=fileURLToPath(new URL('../',import.meta.url))
const repos=[root,...process.argv.slice(2).map(path=>resolve(path))]
const readers=await Promise.all(repos.map(repo=>import(pathToFileURL(join(repo,'assets/vp3m/reader.mjs')))))
const reviewers=await Promise.all(repos.map(repo=>import(pathToFileURL(join(repo,'assets/vp3m/corrections.mjs')))))
const temp=await mkdtemp(join(tmpdir(),'vp3-fulfillment-race-'))
const id=()=>randomBytes(16).toString('hex')
const sum=data=>createHash('sha256').update(data).digest('hex')
const worker=join(root,'tools/vp3m/dispatch.mjs')

// Caller sends the public profile and one-time proof only. Recovery material
// stays with the test buyer. No mocked workers or simulated package files.
const bridge=String.raw`
require getcwd().'/includes/vp3-dispatch.php';
$ctx=json_decode(fgets(STDIN),true,20,JSON_THROW_ON_ERROR);
[$dir,$store,$edition,$offer,$worker]=$ctx;
$d=new Vp3Dispatch($dir,$store,$edition,$offer,['worker'=>$worker,'environment'=>'test',
    'publish'=>true,'sell'=>true,'manufacture'=>true]);
echo "ready\n";
flush();
[$domain,$op,$b]=json_decode(fgets(STDIN),true,20,JSON_THROW_ON_ERROR);
try {
    $answer=match ($domain) {
        'run'=>$d->atomic(fn()=>Vp3Production::execute($d,$op,$b)),
        'order'=>$d->atomic(fn()=>Vp3Orders::execute($d,$op,$b)),
        'save'=>$d->saveOffer($b['path']),
        'challenge'=>$d->challenge($b,$op==='collector'),
        'claim'=>$d->confirm($b,$op==='collector'),
        'assistance'=>match ($op) {
            'receipt'=>$d->token('owner-receipt',$b['unit'].$d->unit($b['unit'])['recipient']),
            'approve'=>$d->approveAssistance($b['unit'],$b['order']),
            'inspect'=>$d->assistance($b)
        },
        'setup'=>$d->returnCode($d->unit($b['unit'])),
        'files'=>$d->sql('SELECT file_id FROM file_ids WHERE unit=? ORDER BY position',[$b['unit']])->fetchAll(PDO::FETCH_COLUMN),
        'summary'=>[
            'units'=>(int)$d->sql('SELECT count(*) FROM units')->fetchColumn(),
            'files'=>(int)$d->sql('SELECT count(DISTINCT file_id) FROM file_ids')->fetchColumn(),
            'assigned'=>(int)$d->sql('SELECT count(*) FROM units WHERE listener IS NOT NULL')->fetchColumn(),
            'delivered'=>(int)$d->sql('SELECT count(*) FROM deliveries')->fetchColumn(),
            'charged'=>(int)$d->sql('SELECT count(*) FROM test_orders WHERE settled IS NOT NULL AND free=0')->fetchColumn(),
            'issued'=>(int)$d->sql("SELECT count(*) FROM dispatch_events WHERE event='issued'")->fetchColumn()
        ],
        'update'=>base64_encode($d->download($b['unit'],$b['name'],$d->ticket($b['unit'],time()+60))[2]),
        'fetch'=>$d->download($b['unit'],$b['name'],$d->ticket($b['unit'],time()+60))
    };
    echo json_encode(['result'=>$answer],JSON_THROW_ON_ERROR);
} catch (Vp3BuilderProblem $e) {
    echo json_encode(['status'=>$e->getCode(),'message'=>$e->getMessage()],JSON_THROW_ON_ERROR);
}
`

function processFor(repo,ctx) {
    const child=spawn('php',['-r',bridge],{cwd:repo,timeout:60000})
    const error=[],chunks=[]
    child.stderr.on('data',block=>error.push(block))
    child.stdout.on('data',block=>chunks.push(block))
    const done=once(child,'close')
    const ready=Promise.race([once(child.stdout,'data'),done])
    child.stdin.write(JSON.stringify(ctx)+'\n')
    return {
        ready:ready.then(([piece])=>{
            assert.equal(piece?.toString(),'ready\n',Buffer.concat(error).toString())
        }),
        async run(command) {
            child.stdin.end(JSON.stringify(command)+'\n')
            const [exit]=await done
            assert.equal(exit,0,Buffer.concat(error).toString()+Buffer.concat(chunks).toString().slice(-300))
            assert.equal(error.length,0,Buffer.concat(error).toString())
            return JSON.parse(Buffer.concat(chunks).toString().slice(6))
        },
        stop(){ child.kill() }
    }
}

async function buildEdition() {
    async function run(action,params) {
        const dir=await mkdtemp(join(temp,action+'-'))
        await writeFile(join(dir,'input.json'),JSON.stringify(params))
        const out=spawnSync(process.execPath,[join(root,'tools/vp3m/build-edition.mjs'),action,dir],
            {encoding:'utf8',timeout:60000})
        assert.equal(out.status,0,out.stdout+out.stderr)
        return {dir,...JSON.parse(out.stdout)}
    }
    const files={},sources={},a=id(),b=id()
    for(const source of [a,b]) {
        const frames=Buffer.alloc(960*(source===a?60:80))
        for(let n=0;n<frames.length;n+=960) frames.set([255,251,228,0],n)
        const path=join(temp,source+'.mp3')
        await writeFile(path,frames)
        const digest=sum(frames)
        const {quality,detail}=await run('prepare',{path,digest})
        files[source]={path,digest,revision:id(),approved:digest,quality,detail}
        sources[source]={origin:'import',credit:'Studio',parts:[]}
    }
    const tracks=[a,b,a].map((source,n)=>({id:id(),source,title:'Track '+n,lyrics:'Appearance '+n,notes:''}))
    const draft={title:'Test release',artist:'Studio',kind:'album',tracks,photos:[],fields:[],notes:'',sources}
    const release=await run('build',{environment:'test',draft,files,enableDispatch:true})
    for(const file of Object.values(files)) await rm(file.path)
    return {release,tracks}
}

function ok(reply) {
    assert.equal(reply.status,undefined,reply.message)
    return reply.result
}
function denied(reply) {
    assert([403,404,409,422].includes(reply.status),JSON.stringify(reply).slice(0,160))
}

async function exercise(repo,{release,tracks},deluxe) {
    const dir=await mkdtemp(join(temp,'dispatch-'))
    const offer={title:'Test release',artist:'Studio',digest:release.digest,bytes:release.bytes,
        dispatchDigest:release.dispatchDigest,revision:sum('frozen'),tracks:tracks.length,
        merchant:'test-merchant',seller:id(),currency:'USD',amount:1000,kind:'album',environment:'test'}
    const store=id(),ctx=[dir,store,release.edition,offer,worker]
    const race=async (...commands)=>{
        const children=commands.map(()=>processFor(repo,ctx))
        try {
            await Promise.all(children.map(c=>c.ready))
            return await Promise.all(children.map((child,i)=>child.run(commands[i])))
        } finally {children.forEach(child=>child.stop())}
    }
    const command=async (...args)=>(await race(args))[0]
    const call=async (...args)=>ok(await command(...args))
    const production=(action,data)=>call('run',action,data)
    const order=async (op,b)=>(await call('order',op,b)).order
    const summary=()=>call('summary','',{})
    const station=id()
    const approve=({job,signature})=>({job,signature,station})
    const guestA=await createGuest(),guestB=await createGuest()
    const challenge=(unit,code,owner,kind='standard')=>['challenge',kind,{unit,code,
        recipient:owner.recipient,listener:owner.listener,version:owner.version}]
    async function claim(unit,code,owner,kind='standard') {
        const {nonce,challenge:payload}=await call(...challenge(unit,code,owner,kind))
        const answer=await answerGuest(owner,payload)
        return ['claim',kind,{unit,code,nonce,answer,confirmed:true,saved:true}]
    }
    async function inspect(unit,owner,delivery) {
        const files=await call('files','',{unit})
        assert.deepEqual(files,[delivery.rootId,...delivery.children])
        const [path,digest]=await call('fetch','',{unit,name:'media.vp3'})
        assert.equal(digest,delivery.digest)
        assert.equal(sum(await readFile(path)),delivery.digest)
        const stock=join(dir,'stock',unit)
        const trust={root:await readFile(join(stock,'root')),snapshot:await readFile(join(stock,'snapshot.vp3t'))}
        for(const {readAlbum} of readers) {
            const album=await readAlbum(await openAsBlob(path),{...trust,...owner})
            assert.equal(album.info.status,'usable')
            assert.equal(album.info.unit,unit)
            assert.deepEqual(album.info.order,tracks.map(track=>track.id))
            assert.deepEqual(album.content.children.map(c=>hex(c[1])),delivery.children)
            assert.equal(album.content.facts.length,2)
        }
        denied(await command('fetch','',{unit,name:'unit.private'}))
        return path
    }
    await call('save','',{path:join(release.dir,'dispatch.private')})
    const request={request:id(),kind:'qr',quantity:100,numbered:true,approved:true}
    const [created,retry]=(await race(['run','create',request],['run','create',request])).map(ok)
    assert.deepEqual(created,retry)
    const run=created.run.id
    denied(await command('run','create',{...request,numbered:false}))
    denied(await command('run','close-press',{run,approved:true}))
    const all=created.slots.map(row=>row.slot)
    assert.equal(all.length,100)
    for(const slot of all.slice(96)) await production('cancel',{run,slot})
    const sheet=await production('print',{request:id(),station,run,slots:all.slice(0,96),proof:true})
    await production('confirm',{...approve(sheet),matched:true,custody:true})
    const gift=sheet.cards[36],spoiled=sheet.cards[40]
    assert.equal(gift.slot,37)
    assert.equal(spoiled.slot,41)
    const grant=await order('reserve',{request:id(),lines:[{kind:'qr',price:0,recipient:'gift',
        quantity:1,units:[gift.unit]}],free:true,confirmFree:true})
    await order('simulate',{order:grant.id,result:'free'})
    await order('handoff',{order:grant.id,unit:gift.unit,method:'gift'})
    const reprint=slot=>({run,slots:[slot],proof:true,custody:true,controlled:true,station,request:id()})
    const a=await claim(gift.unit,gift.code,guestA)
    const b=await claim(gift.unit,gift.code,guestB)
    const contenders=await race(a,b,['run','reprint',reprint(37)])
    denied(contenders[2])
    const winners=contenders.slice(0,2).filter(reply=>!reply.status)
    assert.equal(winners.length,1)
    const first=ok(winners[0])
    const [owner,other]=contenders[0].status?[guestB,guestA]:[guestA,guestB]
    denied(contenders[0].status?contenders[0]:contenders[1])
    denied(await command(...(contenders[0].status?b:a)))
    denied(await command(...challenge(gift.unit,gift.code,other)))
    const resume=await recoverGuest(owner.backup,owner.secret)
    const wrongProof=await claim(gift.unit,'',resume)
    denied(await command('claim','standard',{...wrongProof[2],answer:sum('not a proof')}))
    denied(await command(...wrongProof))
    const delivered=await call(...await claim(gift.unit,'',resume))
    assert.deepEqual(delivered,first)
    await inspect(gift.unit,resume,delivered)
    await production('hold',{run,slot:41,reason:'damaged'})
    const replacement=await production('reprint',reprint(41))
    assert.equal(replacement.cards[0].unit,spoiled.unit)
    assert.notEqual(replacement.cards[0].code,spoiled.code)
    const receipt={...approve(replacement),matched:true,custody:true}
    await production('confirm',receipt)
    const report=await production('confirm',receipt)
    assert.equal(report.slots[36].state,'claimed')
    const closed=await production('close-press',{run,approved:true})
    assert.equal(closed.run.certificate.issued,96)
    const [data,signature]=decode(Buffer.from(closed.run.certificate.statement,'base64'))
    assert.equal(closed.run.certificate.fingerprint,sum(data))
    const [domain,key,details]=decode(data)
    assert.equal(domain,'VP3/test/run-count/v1')
    assert.equal(hex(details[1]),release.edition)
    assert.equal(hex(details[2]),run)
    assert.deepEqual(details.slice(3,5),[96,100])
    const trusted=decode(await readFile(join(dir,'stock',gift.unit,'snapshot.vp3t')))
    const signer=trusted[2][3].find(row=>row[2]==='distribution' && hex(row[0])===hex(key))
    const pub=await crypto.subtle.importKey('raw',signer[1],'Ed25519',false,['verify'])
    assert(await crypto.subtle.verify('Ed25519',pub,signature,data))
    assert.deepEqual((await production('close-press',{run,approved:true})).run.certificate,closed.run.certificate)
    assert.equal(report.slots[40].state,'ready')
    assert.equal(report.slots[40].attempts,2)
    assert.equal(report.slots.filter(slot=>slot.generation!==1).length,1)
    assert.equal((await production('create',request)).slots.length,100)
    assert.deepEqual(await summary(),{units:100,files:400,assigned:1,delivered:1,charged:0,issued:1})
    console.log('PASS',repo,'100 slots, 96 signed releases, 400 File IDs, 37 gift race, 41 spoil and replacement, same assigned bytes on recovery')

    // The replacement belongs to the same unit. Its old QR cannot initiate
    // a guest assignment, even after the physical handoff becomes eligible.
    const mixed={request:id(),lines:[
        {kind:'qr',units:[spoiled.unit,sheet.cards[42].unit],quantity:2,price:1000},
        {kind:'digital',quantity:2,price:1000}
    ]}
    const reserved=await order('reserve',mixed)
    assert.deepEqual(await order('reserve',mixed),reserved)
    const payment={order:reserved.id,result:'cleared',event:id()}
    const [paid,callback]=(await race(['order','simulate',payment],['order','simulate',payment])).map(ok)
    assert.deepEqual(paid,callback)
    const [q1,q2,d1,d2]=paid.order.units
    for(const item of [q1,q2]) {
        await order('handoff',{order:reserved.id,unit:item.id,method:'ship',parcel:'parcel-'+item.slot})
    }
    denied(await command(...challenge(q1.id,spoiled.code,other)))
    const replaced=await call(...await claim(q1.id,replacement.cards[0].code,other))
    await inspect(q1.id,other,replaced)
    const digital=await claim(d1.id,d1.code,owner)
    const unopened=await claim(d2.id,d2.code,owner)
    const before=await order('refund',{order:reserved.id,unit:d2.id})
    assert.equal(before.refunded,1000)
    denied(await command(...unopened))
    const {digest}=await call(...digital)
    const partial=await order('refund',{order:reserved.id,unit:d1.id})
    assert.equal(partial.refunded,2000)
    assert.equal(partial.status,'partial_refund')
    assert.equal(partial.units[2].state,'claimed')
    assert.equal(partial.units[3].state,'refunded')
    assert.equal(partial.units[1].state,'delivered')
    assert.deepEqual(await order('simulate',payment),partial)
    const restored=await call(...await claim(d1.id,'',resume))
    assert.equal(restored.digest,digest)
    const personal=await inspect(d1.id,resume,restored)
    const folder=join(dir,'stock',d1.id,'personal')
    await rename(folder,folder+'.detached')
    denied(await command(...await claim(d1.id,'',resume)))
    await rename(folder+'.detached',folder)
    assert.equal(sum(await readFile(personal)),digest)
    assert.deepEqual(await call(...await claim(d1.id,'',resume)),restored)
    assert.deepEqual(await summary(),{units:102,files:408,assigned:3,delivered:3,charged:1,issued:3})
    console.log('PASS',repo,'split shipment, two concurrent callbacks, old code refusal, refund before and after claim, missing delivery hold')

    // A locked physical copy shares the same entitlement as its sealed QR
    // insert. The collector variant uses a local guest key for offline use.
    for(const kind of ['usb','collector']) {
        const collector=kind==='collector'
        const lot=await production('create',{request:id(),kind,quantity:1,approved:true,collectorTerms:collector})
        const job=await production('start',{request:id(),station,run:lot.run.id,slot:1})
        const card=job.cards[0],unit=card.unit
        const auth=approve(job)
        let file=card
        const holder=await createGuest()
        if(collector) {
            assert(!card.code && !card.url)
            file=await call(...await claim(unit,'',holder,'collector'))
            await inspect(unit,holder,file)
        } else {
            assert.equal(sum(await readFile(join(dir,'stock',unit,'factory.vp3'))),card.digest)
            denied(await command(...challenge(unit,card.code,holder)))
        }
        const check=await production('verify',{...auth,digest:file.digest,bytes:file.bytes})
        assert.equal(check.verified,true)
        await production('finish',{...auth,ejected:true,custody:true,insert:card.insert,collectorSealed:collector})
        const purchase=await order('reserve',{request:id(),lines:[{kind,quantity:1,units:[unit],price:1000}]})
        await order('simulate',{order:purchase.id,result:'cleared'})
        await order('handoff',{order:purchase.id,unit,method:'pickup'})
        if(collector) {
            denied(await command(...challenge(unit,'',holder)))
            denied(await command('fetch','',{unit,name:'media.vp3'}))
        } else {
            const result=await call(...await claim(unit,card.code,holder))
            const path=await inspect(unit,holder,result)
            assert.equal(result.rootId,card.rootId)
            assert.deepEqual(result.children,card.children)
            assert.equal(sum((await readFile(path)).subarray(0,card.bytes)),card.digest)
            denied(await command(...challenge(unit,card.code,other)))
        }
    }
    assert.deepEqual(await summary(),{units:104,files:416,assigned:5,delivered:5,charged:3,issued:5})
    console.log('PASS',repo,'USB factory and paired QR, sealed offline collector kit, no duplicate units')

    // A private operator cannot authorize a refund or a second collector claim.
    // The test bridge obtains a holder receipt only for this fixture.
    denied(await command('assistance','approve',{unit:d1.id,order:reserved.id}))
    const proofs=async (unit,order)=>({unit,replace:true,
        receipt:await call('assistance','receipt',{unit}),
        approval:await call('assistance','approve',{unit,order})})
    async function requestReplacement(auth,guest) {
        const payload={...auth,listener:guest.listener,recipient:guest.recipient,version:guest.version}
        const {nonce,challenge}=await call('challenge','standard',payload)
        return ['claim','standard',{...auth,answer:await answerGuest(guest,challenge),nonce,saved:true,confirmed:true}]
    }
    const sidecar=join(dir,'stock',gift.unit,'personal','approved-update.vp3u')
    await writeFile(sidecar,'future approved update')
    denied(await command('assistance','approve',{unit:gift.unit,order:grant.id}))
    assert.equal(await readFile(sidecar,'utf8'),'future approved update')
    await rm(sidecar)
    const subject={order:grant.id,unit:gift.unit}
    const credits=await call('order','credits',subject)
    assert.equal(credits.count,0)
    assert.equal(credits.facts.length,2)
    assert.equal(credits.facts[0].credit,'Studio')
    assert.equal(credits.facts[0].track,'Track 0')
    const correction={...subject,statement:credits.facts[0].statement,count:0,request:id(),
        approved:true,decision:'corrected',credit:'Session performer'}
    denied(await command('order','correct',{...correction,approved:false}))
    denied(await command('order','correct',{...correction,unit:q1.id}))
    const firstUpdate=await call('order','correct',correction)
    assert.equal(firstUpdate.count,1)
    assert.deepEqual(await call('order','correct',correction),firstUpdate)
    denied(await command('order','correct',{...correction,credit:'Already consumed'}))
    denied(await command('order','correct',{...correction,request:id()}))
    const withdrawal={...subject,statement:credits.facts[1].statement,count:1,request:id(),approved:true,decision:'withdrawn'}
    assert.equal((await call('order','correct',withdrawal)).count,2)
    const history=async ()=>Promise.all([1,2].map(async seq=>
        Buffer.from(await call('update','',{unit:gift.unit,name:'approved-'+seq+'.vp3u'}),'base64')))
    denied(await command('update','',{unit:gift.unit,name:'approved-3.vp3u'}))
    const originalUpdates=await history()
    assert.deepEqual(await history(),originalUpdates)
    const stale=await proofs(gift.unit,grant.id)
    const next=await call('assistance','inspect',stale)
    assert.equal(next.version,2)
    assert.equal(next.listener,resume.listener)
    const left=await createGuest(next),right=await createGuest(next)
    const staleRequest=await requestReplacement(stale,left)
    const auth=await proofs(gift.unit,grant.id)
    denied(await command(...staleRequest))
    denied(await command('claim','standard',{...staleRequest[2],...auth}))
    denied(await command('challenge','standard',{...auth,listener:other.listener,version:2,recipient:right.recipient}))
    const candidates=await Promise.all([left,right].map(guest=>requestReplacement(auth,guest)))
    const responses=await race(...candidates)
    assert.equal(responses.filter(r=>!r.status).length,1)
    const win=responses[0].status?1:0
    const changed=ok(responses[win]),successor=[left,right][win]
    denied(responses[1-win])
    denied(await command(...candidates[win]))
    denied(await command('assistance','inspect',auth))
    denied(await command(...challenge(gift.unit,'',owner)))
    assert.equal(changed.version,2)
    assert.equal(changed.rootId,first.rootId)
    assert.deepEqual(changed.children,first.children)
    const path=await inspect(gift.unit,successor,changed)
    const original=join(dir,'stock',gift.unit,'personal','media.vp3')
    const archived=await readFile(original),current=await readFile(path)
    assert.equal(sum(archived),first.digest)
    assert.notEqual(changed.digest,first.digest)
    assert.deepEqual(archived.subarray(0,-65536),current.subarray(0,-65536))
    const stock=join(dir,'stock',gift.unit)
    const trust={root:await readFile(join(stock,'root')),snapshot:await readFile(join(stock,'snapshot.vp3t'))}
    for(const {readAlbum} of readers) {
        for(const [file,profile,status] of [[original,owner,'usable'],[original,successor,'locked'],[path,owner,'locked']]) {
            const album=await readAlbum(await openAsBlob(file),{...trust,...profile})
            assert.equal(album.info.status,status)
        }
    }
    const newUpdates=await history()
    for(let i=0;i<2;i++) assert.notDeepEqual(originalUpdates[i],newUpdates[i])
    for(const [i,{readAlbum}] of readers.entries()) {
        const {reviewUpdates}=reviewers[i]
        let saved
        for(const [file,profile,files,wrong] of [[original,owner,originalUpdates,newUpdates],[path,successor,newUpdates,originalUpdates]]) {
            const album=await readAlbum(await openAsBlob(file),{...trust,...profile})
            assert.equal(album.info.issue.number,37)
            assert.equal(album.info.issue.run,run)
            assert.equal(album.info.issue.total,100)
            const review=await reviewUpdates(album,{...profile,files})
            assert.equal(review.facts.length,1)
            assert.equal(review.facts[0][13],'Session performer')
            assert.deepEqual(review.history.map(h=>h.state).sort(),['corrected','withdrawn'])
            if(saved) assert.deepEqual(review.records,saved)
            saved=review.records
            await assert.rejects(reviewUpdates(album,{...profile,files:wrong}),/invalid_update/)
        }
    }
    assert.deepEqual(await history(),newUpdates)
    console.log('PASS',repo,'approved updates protected per recipient, verified identical signed history and numbered issue after replacement')
    const damaged=Buffer.from(current)
    damaged[damaged.length-1]^=1
    await writeFile(path,damaged)
    denied(await command(...await claim(gift.unit,'',successor)))
    await writeFile(path,current)
    assert.deepEqual(await call(...await claim(gift.unit,'',successor)),changed)
    console.log('PASS',repo,'one replacement wins, stale approvals fail, archive preserved, crossed keys locked, changed retry refused')

    // Use the same replacement credential on a second unit. An interrupted
    // issuance resumes with that credential and never asks for the proofs twice.
    const second=await call(...await claim(q2.id,sheet.cards[42].code,owner))
    const pair=await proofs(q2.id,reserved.id)
    assert.equal((await call('assistance','inspect',pair)).canReuse,true)
    const reuse=await requestReplacement(pair,successor)
    const factory=join(dir,'stock',q2.id,'factory.vp3')
    const locked=await readFile(factory)
    await writeFile(factory,locked.subarray(0,-1))
    denied(await command(...reuse))
    denied(await command(...challenge(q2.id,'',resume)))
    await writeFile(factory,locked)
    const resumed=await call(...await claim(q2.id,'',successor))
    assert.equal(resumed.version,2)
    assert.equal(resumed.rootId,second.rootId)
    assert.deepEqual(resumed.children,second.children)
    await inspect(q2.id,successor,resumed)
    console.log('PASS',repo,'partial replacement recovers after factory restoration using same backup across two units')

    // An optional remaster is an independent paid edition. Use the first
    // buyer's real backup and test an interrupted installation on both readers.
    const oldCtx=ctx.slice(),oldMedia=await inspect(q1.id,other,replaced)
    const remaster=deluxe.release
    ctx[2]=remaster.edition
    ctx[3]={...offer,title:'Deluxe',digest:remaster.digest,bytes:remaster.bytes,
        dispatchDigest:remaster.dispatchDigest,revision:sum('deluxe')}
    await call('save','',{path:join(remaster.dir,'dispatch.private')})
    const sku={sku:'DELUXE',title:'New master + alternate lyrical notes',product:'upgrade',medium:'digital',
        previous:release.edition,amount:350,approved:true,limit:10}
    denied(await command('order','define',{...sku,previous:remaster.edition}))
    await call('order','define',sku)
    const line={kind:'digital',quantity:1,price:350,sku:'DELUXE',previousUnit:q1.id,accepted:true}
    for(const wrong of [{previousUnit:d1.id},{previousUnit:gift.unit},{accepted:false},{price:1000},{recipient:'gift'}])
        denied(await command('order','reserve',{request:id(),lines:[{...line,...wrong}]}))
    const reserve={request:id(),lines:[line]}
    const upgrade=await order('reserve',reserve)
    assert.deepEqual(await order('reserve',reserve),upgrade)
    denied(await command('order','reserve',{...reserve,request:id()}))
    assert.equal(upgrade.total,350)
    const added=upgrade.units[0].id
    const setup=await call('setup','',{unit:added})
    denied(await command('order','simulate',{order:upgrade.id,result:'cleared',event:id()}))
    denied(await command(...challenge(added,setup,owner)))
    assert.equal((await call(...await claim(added,setup,other))).preflight,true)
    const pay={order:upgrade.id,result:'cleared',event:id()}
    const confirmed=await order('simulate',pay)
    assert.deepEqual(await order('simulate',pay),confirmed)
    const installed=await call(...await claim(added,'',other))
    assert.notEqual(installed.rootId,replaced.rootId)
    const addedFile=(await call('fetch','',{unit:added,name:'media.vp3'}))[0]
    const saved=await readFile(addedFile)
    await writeFile(addedFile,saved.subarray(0,-1))
    denied(await command(...await claim(added,'',other)))
    for(const [unit,file,expected] of [[q1.id,oldMedia,replaced],[added,addedFile,installed]]) {
        if(unit===added) await writeFile(addedFile,saved)
        const home=join(dir,'stock',unit)
        const auth={root:await readFile(join(home,'root')),snapshot:await readFile(join(home,'snapshot.vp3t'))}
        for(const {readAlbum} of readers) {
            const album=await readAlbum(await openAsBlob(file),{...auth,...other})
            assert.equal(album.info.status,'usable')
            assert.equal(album.info.unit,expected.unit)
            assert.equal(sum(await readFile(file)),expected.digest)
        }
    }
    assert.deepEqual(await call(...await claim(added,'',other)),installed)
    ctx.splice(0,ctx.length,...oldCtx)
    assert.deepEqual(await call(...await claim(q1.id,'',other)),replaced)
    assert.equal((await summary()).charged,4)
    console.log('PASS',repo,'same-listener optional upgrade, one charge on retries, both editions replay offline after interruption')
}

try {
    const fixture=await buildEdition()
    const deluxe=await buildEdition()
    for(const repo of repos) await exercise(repo,fixture,deluxe)
} finally { await rm(temp,{recursive:true,force:true}) }
