import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import net from 'node:net';
import {createHmac,createHash} from 'node:crypto';
import {spawn} from 'node:child_process';
const tmp=fs.mkdtempSync(path.join(os.tmpdir(),'vp3-image-api-'));fs.cpSync('includes',path.join(tmp,'includes'),{recursive:true});fs.mkdirSync(path.join(tmp,'api'));
fs.copyFileSync('api/chat-canvas-media-v1.php',path.join(tmp,'api/chat-canvas-media-v1.php'));fs.copyFileSync('media-library-file-v86.php',path.join(tmp,'media-library-file-v86.php'));
fs.copyFileSync('api/media-library-image-v1.php',path.join(tmp,'api/media-library-image-v1.php'));
fs.copyFileSync('tests/fixtures/image-generation-v1.php',path.join(tmp,'includes/image-fixture.php'));fs.copyFileSync('tests/fixtures/workflow-agent-schema-v1.php',path.join(tmp,'includes/workflow-agent-schema-v1.php'));
fs.mkdirSync(path.join(tmp,'sessions'));
fs.writeFileSync(path.join(tmp,'includes/bootstrap.php'),`<?php define('STONEFELLOW_ROOT',dirname(__DIR__));session_save_path(STONEFELLOW_ROOT.'/sessions');session_start();$GLOBALS['imageFixtureFile']=dirname(__DIR__).'/image.sqlite';$GLOBALS['noImageProvider']=!isset($_SERVER['HTTP_X_FIXTURE_PROVIDER']);$GLOBALS['noImageEntitlement']=isset($_SERVER['HTTP_X_FIXTURE_NO_QUOTA']);require __DIR__.'/image-fixture.php';`);
fs.writeFileSync(path.join(tmp,'seed.php'),`<?php require __DIR__.'/includes/bootstrap.php';$GLOBALS['noImageProvider']=false;$u=['id'=>1,'is_active'=>1];$p=['kind'=>'user_agent','owner_user_id'=>1,'agent_id'=>7];$plan=image_fixture_plan_v1();if(isset($_GET['count']))$plan['count']=(int)$_GET['count'];$g=vp3_image_queue_v1(db(),$u,$p,$plan,image_fixture_turn_v1());if(($_GET['mode']??'')==='complete')$g=vp3_image_tick_v1(db(),$u,vp3_image_row_v1(db(),$u,$g['id']),function($url,$body,$key){file_put_contents(__DIR__.'/provider-calls.txt','.',FILE_APPEND);return image_fixture_response_v1($body['size'],$body['n']);});header('Content-Type: application/json');echo json_encode($g);`);
fs.writeFileSync(path.join(tmp,'complete-workspace.php'),`<?php require __DIR__.'/includes/bootstrap.php';$GLOBALS['noImageProvider']=false;$u=['id'=>1,'is_active'=>1];$g=vp3_image_tick_v1(db(),$u,vp3_image_row_v1(db(),$u,$_GET['id']),function($url,$body,$key){file_put_contents(__DIR__.'/provider-calls.txt','.',FILE_APPEND);return image_fixture_response_v1($body['size']);});header('Content-Type: application/json');echo json_encode($g);`);
const server=net.createServer();await new Promise(r=>server.listen(0,'127.0.0.1',r));const port=server.address().port;await new Promise(r=>server.close(r));
const child=spawn(process.env.VP3_PHP_BINARY||'php',['-S',`127.0.0.1:${port}`,'-t',tmp],{stdio:['ignore','ignore','pipe']});let logs='';child.stderr.on('data',v=>logs+=v);
const base=`http://127.0.0.1:${port}`;const endpoint=base+'/api/chat-canvas-media-v1.php';let checks=0;
async function post(body,headers={}){const r=await fetch(endpoint,{method:'POST',headers:{'Content-Type':'application/json',...headers},body:JSON.stringify({csrf_token:'fixture',conversation_id:11,agent_id:7,...body})});const raw=await r.text();let data;try{data=JSON.parse(raw);}catch(_){throw Error(raw+'\n'+logs.slice(-2000));}return {r,data,raw};}
const callCount=()=>fs.existsSync(path.join(tmp,'provider-calls.txt'))?fs.readFileSync(path.join(tmp,'provider-calls.txt'),'utf8').length:0;
async function check(label,fn){await fn();checks++;console.log('PASS '+label);}
const workspaceEndpoint=base+'/api/media-library-image-v1.php';
async function workspace(action,body={},headers={}){
 const r=await fetch(workspaceEndpoint,{method:'POST',headers:{'Content-Type':'application/json',Cookie:'PHPSESSID=owner-workspace','X-Fixture-Provider':'1',...headers},body:JSON.stringify({action,csrf_token:'fixture',owner_key:headers['X-Fixture-User']||'1',...body})});
 const raw=await r.text();
 return {r,data:JSON.parse(raw),raw};
}
try{
 for(let i=0;i<100;i++){try{await fetch(base+'/');break;}catch(_){await new Promise(r=>setTimeout(r,30));}}
 let g=await(await fetch(base+'/seed.php?mode=complete')).json();assert.equal(g.status,'completed');const id=g.id,asset=g.asset.id;
 await check('production media API enforces POST, authentication, permission and CSRF',async()=>{
  assert.equal((await fetch(endpoint)).status,405);
  assert.equal((await post({action:'get',generation_id:id},{'X-Fixture-Anonymous':'1'})).r.status,401);
  assert.equal((await post({action:'get',generation_id:id},{'X-Fixture-Denied':'1'})).r.status,403);
  assert.equal((await post({action:'get',generation_id:id,csrf_token:'wrong'})).r.status,419);
 });
 await check('fresh API requests restore a confirmed image without invoking OpenAI',async()=>{const before=callCount();for(const action of ['get','tick','get']){const d=await post({action,generation_id:id});assert.equal(d.data.generation.status,'completed');assert.equal(d.data.generation.asset.id,asset);assert.equal(d.raw.includes('fixture-image-secret'),false);}assert.equal(callCount(),before);});
 await check('generation cards are bound to their owner, Agent and conversation',async()=>{
  assert.equal((await post({action:'get',generation_id:id,conversation_id:13,agent_id:9},{'X-Fixture-User':'2'})).r.status,404);
  assert.equal((await post({action:'get',generation_id:id,conversation_id:12,agent_id:8})).r.status,404);
  assert.equal((await post({action:'get',generation_id:id,conversation_id:11,agent_id:8})).data.ok,false);
 });
 await check('private asset batch lookup cannot disclose another owner image',async()=>{
  const own=await post({action:'assets',asset_ids:[asset]});assert.equal(own.data.assets[0].id,asset);assert.equal(own.data.assets[0].available,true);
  const foreign=await post({action:'assets',asset_ids:[asset],conversation_id:13,agent_id:9},{'X-Fixture-User':'2'});assert.deepEqual(foreign.data.assets,[]);
 });
 await check('selecting a private base validates its bytes and does not invoke a provider',async()=>{
  const before=callCount();
  const selected=await post({action:'reference',asset_id:asset},{'X-Fixture-No-Quota':'1'});
  assert.equal(selected.r.status,200);assert.equal(selected.data.reference.asset_id,asset);
  assert.equal(selected.data.reference.mime_type,'image/png');assert.equal(selected.data.reference.width,1024);
  assert.match(selected.data.reference.sha256,/^[a-f0-9]{64}$/);assert.match(selected.data.reference.revision,/^[a-f0-9]{64}$/);
  assert.equal(selected.data.asset.id,asset);assert.equal(selected.data.reference.bytes,undefined);
  assert.equal(selected.raw.includes('fixture-image-secret'),false);assert.equal(callCount(),before);
 });
 await check('base selection rejects foreign ownership, invalid scope and malformed identifiers',async()=>{
  assert.equal((await post({action:'reference',asset_id:asset,conversation_id:13,agent_id:9},{'X-Fixture-User':'2'})).r.status,404);
  assert.equal((await post({action:'reference',asset_id:asset,agent_id:8})).data.ok,false);
  for(const invalid of [String(asset),0,-1,null,{},9007199254740992]){
   assert.equal((await post({action:'reference',asset_id:invalid})).r.status,422);
  }
  assert.equal((await post({action:'reference',asset_id:999999})).r.status,404);
 });
 await check('a supplied page identity must match the current owner session',async()=>{
  const headers={Cookie:'PHPSESSID=image-reference-owner','X-VP3-Working-Attention':createHmac('sha256','fixture').update('working-attention|1|image-reference-owner').digest('hex')};
  assert.equal((await post({action:'reference',asset_id:asset},headers)).r.status,200);
  assert.equal((await post({action:'reference',asset_id:asset},{...headers,'X-VP3-Working-Attention':'stale-page'})).r.status,403);
  assert.equal((await post({action:'reference',asset_id:asset},{...headers,Cookie:'PHPSESSID=another-image-owner'})).r.status,403);
 });
 let generatedBatch;
 await check('a four-image job reloads all ordered private results after one provider call',async()=>{
  const before=callCount();
  const batch=await(await fetch(base+'/seed.php?mode=complete&count=4')).json();
  generatedBatch=batch;
  assert.equal(batch.status,'completed');assert.equal(batch.count,4);assert.equal(batch.completed_count,4);
  const ids=batch.assets.map(a=>a.id);assert.equal(new Set(ids).size,4);assert.equal(batch.asset.id,ids[0]);
  for(const action of ['get','tick']){
   const restored=await post({action,generation_id:batch.id});
   assert.deepEqual(restored.data.generation.assets.map(a=>a.id),ids);
  }
  assert.equal(callCount(),before+1);
 });
 await check('the exact third generated image can be attached without regenerating or replacing its siblings',async()=>{
  const before=callCount(),third=generatedBatch.assets[2],first=generatedBatch.assets[0];
  const selected=await post({action:'reference',asset_id:third.id});
  assert.equal(selected.r.status,200);assert.equal(selected.data.asset.id,third.id);
  assert.equal(selected.data.reference.asset_id,third.id);assert.equal(selected.data.reference.title,third.title);
  const thirdBytes=Buffer.from(await(await fetch(base+third.url)).arrayBuffer());
  const firstBytes=Buffer.from(await(await fetch(base+first.url)).arrayBuffer());
  assert.equal(selected.data.reference.sha256,createHash('sha256').update(thirdBytes).digest('hex'));
  assert.notEqual(selected.data.reference.sha256,createHash('sha256').update(firstBytes).digest('hex'));
  assert.equal(selected.data.reference.bytes,undefined);assert.equal(callCount(),before);
  const reloaded=await post({action:'get',generation_id:generatedBatch.id});
  assert.deepEqual(reloaded.data.generation.assets.map(a=>a.id),generatedBatch.assets.map(a=>a.id));
  assert.equal(reloaded.data.generation.count,4);
 });
 await check('plural reference review resolves every photo in exact order without image quota or a provider call',async()=>{
  const before=callCount(),ids=[generatedBatch.assets[2].id,generatedBatch.assets[0].id,generatedBatch.assets[1].id];
  const reviewed=await post({action:'references',asset_ids:ids},{'X-Fixture-No-Quota':'1'});
  assert.equal(reviewed.r.status,200,reviewed.raw);assert.deepEqual(reviewed.data.assets.map(item=>item.id),ids);
  assert.deepEqual(reviewed.data.references.map(item=>item.asset_id),ids);
  for(const source of reviewed.data.references){assert.match(source.revision,/^[a-f0-9]{64}$/);assert.equal(source.bytes,undefined);assert.ok(source.byte_size>0);}
  assert.equal(callCount(),before);
 });
 await check('plural reference review rejects incomplete sets, foreign owners and malformed limits atomically',async()=>{
  for(const ids of [[],[asset,asset],[asset,'2'],[asset,0],[asset,9007199254740992],[asset,1,2,3,4]]){
   assert.equal((await post({action:'references',asset_ids:ids})).r.status,422);
  }
  const missing=await post({action:'references',asset_ids:[asset,999999]});assert.equal(missing.r.status,404);assert.equal(missing.data.assets,undefined);
  assert.equal((await post({action:'references',asset_ids:[asset],conversation_id:13,agent_id:9},{'X-Fixture-User':'2'})).r.status,404);
  assert.equal((await post({action:'references',asset_ids:[asset],agent_id:8})).r.status,403);
 });
 await check('the existing authenticated file route serves actual saved PNG bytes',async()=>{const own=await fetch(base+'/media-library-file-v86.php?id='+asset);assert.equal(own.status,200);assert.match(own.headers.get('content-type'),/image\/png/);assert.equal(own.headers.get('x-content-type-options'),'nosniff');const bytes=new Uint8Array(await own.arrayBuffer());assert.deepEqual([...bytes.slice(0,8)],[137,80,78,71,13,10,26,10]);assert.equal((await fetch(base+'/media-library-file-v86.php?id='+asset,{headers:{'X-Fixture-User':'2'}})).status,404);});
 await check('malformed references and oversized batches fail before reading media',async()=>{assert.equal((await post({action:'assets',asset_ids:Array.from({length:13},(_,i)=>i+1)})).r.status,422);assert.equal((await post({action:'assets',asset_ids:['1']})).r.status,422);assert.equal((await post({action:'get',generation_id:'../../secret'})).r.status,422);});
 g=await(await fetch(base+'/seed.php')).json();
 await check('a queued request can be cancelled before any paid provider call',async()=>{const before=callCount();let r=await post({action:'cancel',generation_id:g.id});assert.equal(r.r.status,422);r=await post({action:'cancel',generation_id:g.id,confirmed:true});assert.equal(r.data.generation.status,'cancelled');assert.equal((await post({action:'tick',generation_id:g.id})).data.generation.status,'cancelled');assert.equal(callCount(),before);});
 g=await(await fetch(base+'/seed.php')).json();
 await check('disabled provider settings stop the canonical job without an outbound image call',async()=>{const before=callCount();const r=await post({action:'tick',generation_id:g.id});assert.equal(r.data.generation.status,'failed');assert.match(r.data.generation.message,/disabled|unavailable/);assert.equal(callCount(),before);});
 await check('Media Library generation requires an authenticated owner, Chat access, CSRF, and an allowed request shape',async()=>{
  assert.equal((await fetch(workspaceEndpoint)).status,405);
  assert.equal((await workspace('status',{}, {'X-Fixture-Anonymous':'1'})).r.status,401);
  assert.equal((await workspace('status',{}, {'X-Fixture-Denied':'1'})).r.status,403);
  assert.equal((await workspace('status',{csrf_token:'other'})).r.status,419);
  assert.equal((await workspace('status',{owner_key:'1'}, {'X-Fixture-User':'2'})).r.status,409);
  assert.equal((await workspace('preview',{prompt:'A test image',conversation_id:11})).r.status,422);
  assert.equal((await workspace('preview',{prompt:'A test image',model:'custom'})).r.status,422);
  assert.equal((await workspace('preview',{prompt:'x'.repeat(4001)})).r.status,422);
  assert.equal((await workspace('preview',{prompt:'x'.repeat(32769)})).r.status,413);
  const unavailable=await workspace('status',{}, {'X-Fixture-No-Quota':'1'});
  assert.equal(unavailable.data.can_generate,false);
  assert.match(unavailable.data.message,/not included/);
  assert.equal((await workspace('preview',{prompt:'A test image'}, {'X-Fixture-No-Quota':'1'})).r.status,403);
 });
 const prompt={prompt:'A blue mug in a bright kitchen',title:'Blue mug',size:'1536x1024',quality:'high',background:'transparent'};
 let request,workspaceId;
 await check('Media Library signs exact prompt review and admits one job only after owner confirmation',async()=>{
  const before=callCount();
  const preview=(await workspace('preview',prompt)).data;
  assert.deepEqual(preview.plan,prompt);
  assert.deepEqual((await workspace('status')).data.generations,[]);
  assert.equal((await workspace('submit',prompt)).r.status,422);
  request={...preview.plan,request_key:preview.request_key,review_token:preview.review_token,confirmed:true};
  assert.equal((await workspace('submit',{...request,prompt:'Unreviewed prompt'})).r.status,409);
  assert.equal((await workspace('submit',request,{Cookie:'PHPSESSID=different-session'})).r.status,409);
  assert.equal((await workspace('submit',request,{'X-Fixture-User':'2'})).r.status,409);
  const queued=(await workspace('submit',request)).data.generation;
  workspaceId=queued.id;
  assert.equal(queued.status,'queued');
  assert.equal((await workspace('submit',request)).data.generation.id,workspaceId);
  assert.deepEqual((await workspace('status')).data.generations.map(job=>job.id),[workspaceId]);
  assert.equal(callCount(),before);
 });
 await check('Workspace and Chat job operations cannot cross scopes or expose a different owner',async()=>{
  for(const action of ['get','tick','cancel']){
   const confirmed=action==='cancel'?{confirmed:true}:{};
   assert.equal((await workspace(action,{generation_id:id,...confirmed})).r.status,404);
   assert.equal((await workspace(action,{generation_id:workspaceId,...confirmed},{'X-Fixture-User':'2'})).r.status,404);
   assert.equal((await post({action,generation_id:workspaceId,...confirmed})).r.status,404);
  }
  assert.deepEqual((await workspace('status',{}, {'X-Fixture-User':'2'})).data.generations,[]);
 });
 await check('completed workspace jobs reload and point to the same private saved image',async()=>{
  const before=callCount();
  const g=await(await fetch(base+'/complete-workspace.php?id='+workspaceId)).json();
  assert.equal(g.status,'completed');
  for(const action of ['get','tick']){
   const saved=await workspace(action,{generation_id:workspaceId},{Cookie:'PHPSESSID=restored-workspace'});
   assert.equal(saved.data.generation.asset.id,g.asset.id);
   assert.equal(saved.raw.includes('fixture-image-secret'),false);
  }
  assert.equal((await workspace('status')).data.generations[0].asset.id,g.asset.id);
  assert.equal((await workspace('submit',request)).data.generation.asset.id,g.asset.id);
  assert.equal((await fetch(base+g.asset.url)).status,200);
  assert.equal((await fetch(base+g.asset.url,{headers:{'X-Fixture-User':'2'}})).status,404);
  assert.equal(callCount(),before+1);
 });
 await check('workspace cancellation is confirmed and prevents a paid call',async()=>{
  const before=callCount();
  const preview=(await workspace('preview',prompt)).data;
  const g=(await workspace('submit',{...preview.plan,request_key:preview.request_key,review_token:preview.review_token,confirmed:true})).data.generation;
  assert.notEqual(g.id,workspaceId);
  assert.equal((await workspace('cancel',{generation_id:g.id})).r.status,422);
  for(const action of ['cancel','tick']){
   const confirmed=action==='cancel'?{confirmed:true}:{};
   assert.equal((await workspace(action,{generation_id:g.id,...confirmed})).data.generation.status,'cancelled');
  }
  assert.equal(callCount(),before);
 });
 console.log(`CHAT_CANVAS_MEDIA_API=PASS (${checks} cases; production API, canonical job and real private file route)`);
}catch(e){console.error(logs.slice(-3000));throw e;}finally{child.kill();await new Promise(r=>child.exitCode!==null?r():child.once('exit',r));fs.rmSync(tmp,{recursive:true,force:true});}
