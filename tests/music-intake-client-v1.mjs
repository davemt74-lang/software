import assert from 'node:assert/strict';
import {readFile} from 'node:fs/promises';
import vm from 'node:vm';
import {webcrypto,createHash} from 'node:crypto';
import {deflateRawSync} from 'node:zlib';

const source=await readFile(new URL('../admin/stem-browser-zip-v79.js',import.meta.url),'utf8');
let checks=0;
const ok=(value,message)=>{assert.ok(value,message);checks++;};
const eq=(value,expected,message)=>{assert.deepEqual(value,expected,message);checks++;};
const copy=value=>JSON.parse(JSON.stringify(value));
const hash=bytes=>createHash('sha256').update(bytes).digest('hex');
const frame=(parts,name='project.zip')=>Object.assign(new Blob(parts),{name});
function zip(files,{compressed=false,declaredSize=null}={}){
  const local=[],central=[];let offset=0;
  for(const [name,original]of files){const bytes=Buffer.from(original),packed=compressed?deflateRawSync(bytes):bytes,filename=Buffer.from(name),size=declaredSize??bytes.length;
    const head=Buffer.alloc(30);head.writeUInt32LE(0x04034b50);head.writeUInt16LE(20,4);head.writeUInt16LE(compressed?8:0,8);head.writeUInt32LE(packed.length,18);head.writeUInt32LE(size,22);head.writeUInt16LE(filename.length,26);
    local.push(head,filename,packed);const directory=Buffer.alloc(46);directory.writeUInt32LE(0x02014b50);directory.writeUInt16LE(20,6);directory.writeUInt16LE(compressed?8:0,10);directory.writeUInt32LE(packed.length,20);directory.writeUInt32LE(size,24);directory.writeUInt16LE(filename.length,28);directory.writeUInt32LE(offset,42);central.push(directory,filename);offset+=head.length+filename.length+packed.length;
  }
  const listing=Buffer.concat(central),end=Buffer.alloc(22);end.writeUInt32LE(0x06054b50);end.writeUInt16LE(files.length,8);end.writeUInt16LE(files.length,10);end.writeUInt32LE(listing.length,12);end.writeUInt32LE(offset,16);
  return frame([...local,listing,end]);
}
const rpp=Buffer.from('<REAPER_PROJECT 0.1 7\nTEMPO 120 4 4\n>\n'),audio=Buffer.alloc(150000,19);
const packageFile=()=>zip([['Session/Song.rpp',rpp],['Session/Drums.mp3',audio],['Session/Bass.mp3',Buffer.from(audio).fill(32)]]);

function server(){
  const states=new Map(),receipts=new Map(),calls=[],effects={init:0,chunks:0,rows:0,placed:0,complete:0};
  let lose=null,deny=false,wrong=false,revision='a'.repeat(64),hasProject=false,changeOnInit=false;
  const envelope=()=>({ok:true,recovery_protocol:'vp3_stem_recovery_v1',owner_user_id:wrong?99:11,workspace_id:1,track_id:9});
  const response=(body,status=200)=>({ok:status>=200&&status<300,status,json:async()=>copy(body)});
  const snapshot=state=>({...copy(state),can_resume:!['complete','cancelled','expired','stale'].includes(state.status)});
  const reply=(body,state)=>({...envelope(),...body,...(state?{recovery:snapshot(state)}:{})});
  async function fetch(url,options){
    if(options.signal?.aborted)throw Object.assign(new Error('Aborted'),{name:'AbortError'});
    eq(url.origin,'https://vp3.test','Project requests remain on this origin');eq(options.redirect,'error','Project requests never follow a sign-in redirect');
    const fields={};for(const [name,value]of options.body.entries())fields[name]=value instanceof Blob?{size:value.size,sha256:hash(Buffer.from(await value.arrayBuffer()))}:value;
    calls.push(copy(fields));const action=fields.action,id=fields.upload_id;
    if(deny)return response({ok:false,error:'Current song access denied'},403);
    if(action==='probe')return response(reply({phase:'probe',max_chunk_bytes:65536,max_package_bytes:10485760,target_revision:revision,has_existing_project:hasProject}));
    if(action==='list')return response(reply({items:[...states.values()].map(snapshot),pagination:{has_more:false,next_after:null}}));
    let state=states.get(id);
    if(action==='status')return state?response(reply({phase:'status'},state)):response({ok:false,error:'Missing saved import'},404);
    const requestHash=hash(JSON.stringify(Object.fromEntries(Object.entries(fields).filter(([key])=>!['csrf_token','operation_key'].includes(key))))),receiptKey=id+':'+fields.operation_key;
    if(receipts.has(receiptKey)){eq(receipts.get(receiptKey).hash,requestHash,'An uncertain operation retries exactly the same content');return response(reply(receipts.get(receiptKey).body,state));}
    if(action==='init'){
      if(changeOnInit){changeOnInit=false;revision='b'.repeat(64);hasProject=true;return response({ok:false,error:'Song or project changed',conflict:true},409);}
      if(fields.target_revision!==revision||hasProject&&fields.replace_existing!=='1')return response({ok:false,error:'Current replacement confirmation required'},409);
      const manifest={zip:JSON.parse(fields.zip_json),files:JSON.parse(fields.files_json).map(({duration,...file})=>file),rpp:fields.has_rpp==='1'?{name:fields.rpp_name,size:Number(fields.rpp_size),fingerprint:fields.rpp_fingerprint,chunk_bytes:Number(fields.rpp_chunk_bytes)}:null,requires_rpp:fields.require_rpp==='1',intake_session_id:fields.intake_session_id||''};
      state={session_id:id,status:'uploading',owner_user_id:11,workspace_id:1,track_id:9,sequence:states.size+1,expires_at:'2026-12-05T12:00:00Z',manifest,
        files:manifest.files.map((file,index)=>({index,next_chunk:0,written:0,complete:false})),rpp:{next_chunk:0,written:0,complete:false},stage:'uploading',next_index:0,pending_index:null,review:null,review_approved:false,receipt:null,conflict:false};states.set(id,state);effects.init++;
    }
    if(!state)return response({ok:false,error:'Missing saved import'},404);
    if(action==='pause')state.status='paused';
    if(action==='resume')state.status='uploading';
    if(action==='abort')state.status='cancelled';
    if(['rpp_chunk','file_chunk'].includes(action)){
      const index=Number(fields.file_index),file=action==='rpp_chunk'?state.rpp:state.files[index],desc=action==='rpp_chunk'?state.manifest.rpp:state.manifest.files[index];
      eq(Number(fields.chunk_index),file.next_chunk,'The client sends only the next acknowledged chunk');
      eq(Number(fields.chunk_bytes),desc.chunk_bytes,'Each file retains its immutable chunk size');
      file.next_chunk++;file.written+=fields.chunk.size;file.complete=file.written===desc.size;effects.chunks++;
      if(state.files.every(value=>value.complete)&&state.rpp.complete)state.stage='uploaded';
    }
    let body={phase:action};
    if(action==='meta')state.stage='metadata';
    if(action==='review_prepare'){state.stage='metadata';state.review={project:{project_name:'Song'},track:{title:'Saved Song'},stems:state.manifest.files.map(file=>({file_name:file.name}))};body.review=state.review;}
    if(action==='review'){state.review=JSON.parse(fields.review_json);state.stage='reviewed';state.review_approved=true;}
    if(['save_open','save_rpp','save_db'].includes(action)){ok(state.review_approved,'Saving a project always follows explicit metadata review');state.stage=action;}
    if(action==='row_add'){eq(Number(fields.file_index),state.next_index,'Stem row targets its exact next index');state.stage='rows';state.pending_index=state.next_index;effects.rows++;}
    if(action==='file_place'){eq(Number(fields.file_index),state.pending_index,'Stem placement targets the explicit pending index');state.stage='rows';state.pending_index=null;state.next_index++;effects.placed++;}
    if(action==='save_finish'){state.status='complete';state.stage='complete';state.receipt={phase:'complete',stem_count:state.manifest.files.length,project_id:71,studio_url:'/admin/stems.php?track=9',available:true};effects.complete++;body=state.receipt;}
    receipts.set(receiptKey,{hash:requestHash,body:copy(body)});
    if(lose===action){lose=null;throw new Error('Acknowledgement lost after server effect');}
    return response(reply(body,state));
  }
  return {fetch,states,calls,effects,lose:action=>{lose=action;},deny:()=>{deny=true;},wrong:()=>{wrong=true;},existing:()=>{hasProject=true;},changeOnInit:()=>{changeOnInit=true;}};
}
function world(service=server(),options={}){
  const checkpoints=[],progress=[],files=[],completed=[];let reviews=0,withdrawals=0,confirmations=0;
  const window={location:{origin:'https://vp3.test',href:'https://vp3.test/music-intake.php?workspace=1'},confirm:()=>{confirmations++;return options.confirm!==false;},STONEFELLOW_STEM_IMPORT_META:{parseRppText:()=>({file_map:{}}),review:async(value,settings)=>{reviews++;ok(settings.beforeSave&&settings.projectOnly,'Recovery uses the existing explicit project-only metadata review');return options.review?options.review(value):value;}}};
  const context={window,document:{},crypto:webcrypto,TextEncoder,TextDecoder,Blob,Response,FormData,AbortController,DecompressionStream,URL,fetch:service.fetch,console};
  vm.runInNewContext(source,context);
  const config={ownerUserId:11,workspaceId:1,trackId:9,endpoint:'/api/stem-direct-v79.php',csrf:'fresh-page-token',chunkBytes:65536,maxBytes:10485760,requireProject:true,musicLibrary:true};
  const hooks={onCheckpoint:value=>checkpoints.push(copy(value)),onProgress:value=>progress.push(value),onFile:value=>files.push(value),onComplete:value=>completed.push(copy(value)),onUnavailable:()=>withdrawals++};
  return {service,api:window.VP3StemPackageImporterV1,config,hooks,checkpoints,progress,files,completed,get reviews(){return reviews;},get withdrawals(){return withdrawals;},get confirmations(){return confirmations;}};
}

let app=world();
const observed=[];const content=Buffer.alloc(150001,27),probeFile={size:content.length,slice:(start,end)=>({arrayBuffer:async()=>{observed.push(end-start);return content.subarray(start,end);}})};
const expectedParts=[];for(let start=0;start<content.length;start+=65536)expectedParts.push(hash(content.subarray(start,start+65536)));
eq(await app.api.fingerprintFile(probeFile,65536),hash(Buffer.from(`vp3-file-v1\n${content.length}\n65536\n${expectedParts.join('\n')}`)),'Content fingerprint independently matches the documented recipe');
ok(observed.every(size=>size<=65536),'Hashing never reads a whole large file into one buffer');
const sameBytes=frame([content],'renamed.wav');eq(await app.api.fingerprintFile(sameBytes,65536),await app.api.fingerprintFile(frame([content],'original.mp3'),65536),'A file name does not establish content identity');
ok(await app.api.fingerprintFile(sameBytes,131072)!==await app.api.fingerprintFile(sameBytes,65536),'The immutable chunk partition is part of file identity');

let engine=app.api.create(app.config,app.hooks);eq(app.service.calls.length,0,'Constructing the importer never starts a network read or write');
await engine.importPackage(packageFile());eq(app.service.effects,{init:1,chunks:7,rows:2,placed:2,complete:1},'One package creates each intended project effect once');
eq(app.reviews,1,'The user reviews one parsed package before saving');eq(app.completed.length,1,'Completion reaches the same presentation hook');
ok(app.progress.at(-1).percent===100,'Progress completes only after the durable receipt');
ok(!JSON.stringify(app.checkpoints).includes('fresh-page-token'),'Recovery checkpoints never persist credentials');
ok(app.service.calls.filter(call=>!['probe','status','list'].includes(call.action)).every(call=>/^[A-Za-z0-9:_-]{1,100}$/.test(call.operation_key)),'Every mutation has a stable bounded operation identity');

for(const action of ['init','file_chunk','review_prepare','review','save_db','row_add','file_place','save_finish']){
  app=world();app.service.lose(action);engine=app.api.create(app.config,app.hooks);
  await assert.rejects(engine.importPackage(packageFile()),/Acknowledgement lost/);checks++;
  const saved=copy(app.checkpoints.at(-1)),effectsBefore=copy(app.service.effects),callsBefore=app.service.calls.length;
  const recovered=app.api.create({...app.config,checkpoint:saved},app.hooks);
  eq(app.service.calls.length,callsBefore,action+' reload does not write');
  await recovered.read(saved.session_id);await recovered.list();eq(app.service.effects,effectsBefore,action+' status/list reads do not upload or save');
  await recovered.resume(packageFile());eq(app.service.effects,{init:1,chunks:7,rows:2,placed:2,complete:1},action+' explicit retry recovers exact effects without duplication');
  eq(app.service.calls.filter(call=>call.action==='init').length,1,action+' never recreates the initialized target');
}

app=world();app.service.lose('file_chunk');engine=app.api.create(app.config,app.hooks);await assert.rejects(engine.importPackage(packageFile()));
const stateBefore=copy(app.service.effects);await engine.pause();eq(engine.getState().status,'paused','Pause is retained as an explicit separate server state');
await engine.resume(packageFile());eq(app.service.effects.complete,1,'A paused project resumes to its one saved receipt');
ok(app.service.calls.some(call=>call.action==='resume'),'Resume is an explicit mutation after the retained pause');
ok(app.service.effects.chunks>=stateBefore.chunks,'Resume retains the acknowledged file prefix');

app=world();app.service.lose('file_chunk');engine=app.api.create(app.config,app.hooks);await assert.rejects(engine.importPackage(packageFile()));
app.service.lose('pause');await assert.rejects(engine.pause(),/Acknowledgement lost/);checks++;
const uncertainPause=copy(app.checkpoints.at(-1)),pauseKey=uncertainPause.pending_control.key;
engine=app.api.create({...app.config,checkpoint:uncertainPause},app.hooks);await engine.resume(packageFile());
const pauseCalls=app.service.calls.filter(call=>call.action==='pause');eq(pauseCalls.length,2,'Explicit Resume settles a prior unconfirmed Pause before proceeding');
ok(pauseCalls.every(call=>call.operation_key===pauseKey),'The unconfirmed Pause uses its exact original intent identity');eq(app.service.effects.complete,1,'Settling a prior Pause still saves one project');

app=world();app.service.lose('file_chunk');engine=app.api.create(app.config,app.hooks);await assert.rejects(engine.importPackage(packageFile()));
app.service.lose('abort');await assert.rejects(engine.cancel(),/Acknowledgement lost/);checks++;
engine=app.api.create({...app.config,checkpoint:app.checkpoints.at(-1)},app.hooks);await assert.rejects(engine.resume(packageFile()),/no longer resume/);checks++;
eq(app.service.effects.complete,0,'Resume cannot override a previously acknowledged but unconfirmed cancellation');

app=world();app.service.lose('file_chunk');engine=app.api.create(app.config,app.hooks);await assert.rejects(engine.importPackage(packageFile()));
const unavailable=[...app.service.states.values()][0];unavailable.status='stale';unavailable.availability='The original uploaded stem file is missing. Cancel this staging and choose the original package again.';
await assert.rejects(engine.resume(packageFile()),/original uploaded stem file is missing/);checks++;eq(app.service.effects.complete,0,'Missing acknowledged server staging never becomes a resumable or completed import');

app=world();app.service.lose('file_chunk');engine=app.api.create(app.config,app.hooks);await assert.rejects(engine.importPackage(packageFile()));
const beforeMismatch=copy(app.service.effects);await assert.rejects(engine.resume(zip([['Song.rpp',rpp],['Other.mp3',Buffer.alloc(150000,20)]])),/not the original/);checks++;
eq(app.service.effects,beforeMismatch,'Reselection mismatch cannot append bytes or change the target');
await engine.cancel();eq(engine.getState().status,'cancelled','Cancel discards the unfinished import separately from Pause');eq(app.service.effects.complete,0,'Cancelled staging never activates a project');

app=world(undefined,{review:()=>null});engine=app.api.create(app.config,app.hooks);await assert.rejects(engine.importPackage(packageFile()),/cancelled before saving/);checks++;
eq(engine.getState().status,'cancelled','The existing Cancel Import review control really cancels unfinished staging');eq(app.service.effects.rows,0,'Cancelling the review never creates stem rows');

app=world(undefined,{confirm:false});app.service.existing();engine=app.api.create(app.config,app.hooks);eq(await engine.importPackage(packageFile()),null,'Declining a current project replacement stops the import');eq(app.service.effects.init,0,'Replacement consent precedes server staging');eq(app.confirmations,1,'Live current-project state requests explicit replacement confirmation');
app=world();app.service.changeOnInit();engine=app.api.create(app.config,app.hooks);await assert.rejects(engine.importPackage(packageFile()),/changed/);checks++;
eq(app.service.effects.init,0,'A probe-to-init target revision change produces no new import');await engine.resume(packageFile());eq(app.confirmations,1,'Explicit retry asks about the newly existing current project');
const initCalls=app.service.calls.filter(call=>call.action==='init');ok(initCalls[0].target_revision!==initCalls[1].target_revision&&initCalls[1].replace_existing==='1','A new explicit confirmation carries the current target revision');

app=world();app.service.lose('file_chunk');engine=app.api.create(app.config,app.hooks);await assert.rejects(engine.importPackage(packageFile()));app.service.deny();await assert.rejects(engine.read(),/denied/);eq(app.withdrawals,1,'Revoked current authority clears the owning UI');
await assert.rejects(engine.resume(packageFile()),/Reload/);eq(app.service.effects.complete,0,'A withdrawn importer cannot keep saving');
app=world();app.service.wrong();engine=app.api.create(app.config,app.hooks);await assert.rejects(engine.importPackage(packageFile()),/account or song access changed/);eq(app.withdrawals,1,'Mismatched account success envelopes are rejected before ZIP work');eq(app.service.effects.init,0,'A stale account response cannot initialize an import');

app=world();engine=app.api.create(app.config,app.hooks);
await assert.rejects(engine.importPackage(zip([['Song.rpp',rpp],['Bomb.mp3',Buffer.alloc(300000,0)]],{compressed:true,declaredSize:1})),/Expanded size|size mismatch/);checks++;
eq(app.service.effects.init,0,'Bounded ZIP expansion rejects oversized declared content before staging');
console.log(`Music intake client: ${checks} checks passed.`);
