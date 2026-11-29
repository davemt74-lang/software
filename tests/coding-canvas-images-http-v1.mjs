import assert from 'node:assert/strict';
import {execFileSync,spawn} from 'node:child_process';
import {randomUUID} from 'node:crypto';
import fs from 'node:fs/promises';
import os from 'node:os';
import path from 'node:path';
import {fileURLToPath} from 'node:url';
import {localPort} from './fixtures/phone-site-v1.mjs';
const source=fileURLToPath(new URL('..',import.meta.url)),root=await fs.mkdtemp(path.join(os.tmpdir(),'vp3-images-http-'));
const php=process.env.VP3_PHP_BINARY||'php',env={...process.env,VP3_CANVAS_IMAGES_SOURCE:source,VP3_CANVAS_IMAGES_ROOT:root};
for(const key of ['VP3_SECTION7_MYSQL_DSN','VP3_CLOUD_SCHEDULE_DSN','VP3_IMAGE_TEST_DSN','VP3_TEST_MYSQL_DSN'])delete env[key];
let server,logs='';
try{
  const fixture=JSON.parse(execFileSync(php,[path.join(source,'tests/fixtures/coding-canvas-images-http-v1.php')],{env,encoding:'utf8'}));
  await fs.mkdir(path.join(root,'api'));await fs.mkdir(path.join(root,'includes'));
  await fs.copyFile(path.join(source,'api/coding-canvas-v1.php'),path.join(root,'api/coding-canvas-v1.php'));
  await fs.copyFile(path.join(source,'tests/fixtures/coding-canvas-images-http-v1.php'),path.join(root,'includes/bootstrap.php'));
  for(const file of ['coding-canvas-jobs-v1.php','coding-canvas-command-grants-v1.php','coding-canvas-images-v1.php','coding-canvas-email-v1.php'])
    await fs.writeFile(path.join(root,'includes',file),'<?php require_once getenv("VP3_CANVAS_IMAGES_SOURCE")."/includes/'+file+'";');
  await fs.writeFile(path.join(root,'ready.txt'),'ready');
  const port=await localPort(),base='http://127.0.0.1:'+port;
  server=spawn(php,['-d','display_errors=0','-d','log_errors=1','-S','127.0.0.1:'+port,'-t',root],{env,stdio:['ignore','ignore','pipe']});
  server.stderr.on('data',chunk=>{logs+=chunk;});
  for(let count=0;;count++){try{if((await fetch(base+'/ready.txt')).ok)break;}catch{}if(count>60)throw Error('Canvas images HTTP server did not start');await new Promise(resolve=>setTimeout(resolve,50));}
  const id=fixture.app.canvas.id;
  async function call(status,body,headers={}){
    const response=await fetch(base+'/api/coding-canvas-v1.php',{method:'POST',headers:{'Content-Type':'application/json',...headers},
      body:JSON.stringify({action:'image_permissions',csrf_token:'fixture',agent_id:7,conversation_id:11,canvas_id:id,revision:1,...body})});
    const text=await response.text();assert.equal(response.status,status,text);const result=JSON.parse(text);assert.equal(result.ok,status===200,text);assert.equal(response.headers.get('cache-control'),'no-store');return result;
  }
  const opened=await call(200,{action:'open'});assert.equal(opened.image_generation.enabled,false);assert.equal(opened.image_generation.can_manage,true);
  assert.equal(opened.image_generation.can_generate,false);
  const token=(await call(200,{})).image_generation.revision_token;
  const settings={enabled:true,phone_enabled:false,daily_limit:1};
  const grant=(await call(200,{action:'save_image_permissions',expected_permission:token,settings})).image_generation;
  await call(409,{action:'save_image_permissions',expected_permission:token,settings});
  await call(422,{action:'save_image_permissions',expected_permission:grant.revision_token,settings:{...settings,daily_limit:'1'}});
  const draft=(await call(200,{canvas_id:fixture.draft.canvas.id})).image_generation;
  await call(409,{action:'save_image_permissions',canvas_id:fixture.draft.canvas.id,expected_permission:draft.revision_token,settings});
  const generate={action:'image_generate',expected_permission:grant.revision_token,request_id:randomUUID(),options:{prompt:'An exact owner cactus'}};
  await call(403,{...generate,options:{...generate.options,automatic:{trigger:'event',key:'scene-1'}}});
  await call(419,{...generate,csrf_token:'wrong'});await call(401,generate,{'X-Fixture-Anonymous':'1'});
  await call(403,generate,{'X-Fixture-Denied':'1'});await call(403,generate,{'X-Fixture-User':'2'});
  await call(403,{...generate,agent_id:8});await call(403,{...generate,conversation_id:12});
  await call(422,{...generate,options:{...generate.options,api_key:'untrusted'}});
  await call(422,{...generate,grant:true});await call(422,{...generate,revision:'1'});
  const job=(await call(200,generate)).image_job;
  assert.equal(job.status,'queued');assert.equal((await call(200,generate)).image_job.id,job.id);
  await call(409,{...generate,options:{prompt:'Changed prompt'}});
  const status={action:'image_status',expected_permission:grant.revision_token,generation_id:job.id};
  assert.deepEqual((await call(200,status)).image_job,job);
  assert.equal((await call(200,{action:'image_list',expected_permission:grant.revision_token})).image_jobs.length,1);
  await call(409,{action:'image_pixels',expected_permission:grant.revision_token,generation_id:job.id});
  const other=(await call(200,{action:'save_image_permissions',agent_id:8,conversation_id:12,canvas_id:fixture.other.canvas.id,
    expected_permission:(await call(200,{agent_id:8,conversation_id:12,canvas_id:fixture.other.canvas.id})).image_generation.revision_token,settings})).image_generation;
  await call(404,{...status,agent_id:8,conversation_id:12,canvas_id:fixture.other.canvas.id,expected_permission:other.revision_token});
  const off=(await call(200,{action:'save_image_permissions',expected_permission:grant.revision_token,settings:{...settings,enabled:false}})).image_generation;
  await call(403,{...status,expected_permission:off.revision_token});
  const on=(await call(200,{action:'save_image_permissions',expected_permission:off.revision_token,settings})).image_generation;
  await call(429,{...generate,expected_permission:on.revision_token,request_id:randomUUID()});
  const automated={agent_id:8,conversation_id:12,canvas_id:fixture.other.canvas.id};
  const policy=(await call(200,{...automated})).image_generation;
  const auto=(await call(200,{...automated,action:'save_image_permissions',expected_permission:policy.revision_token,
    settings:{...settings,daily_limit:2,automatic_triggers:['event'],timer_interval_seconds:60}})).image_generation;
  const event={...generate,...automated,expected_permission:auto.revision_token,request_id:randomUUID(),
    options:{prompt:'A private scene illustration',automatic:{trigger:'event',key:'story-scene-1'}}};
  const eventJob=(await call(200,event)).image_job;
  assert.equal(eventJob.trigger,'event');assert.equal((await call(200,{...event,request_id:randomUUID()})).image_job.id,eventJob.id);
  await call(409,{...event,request_id:randomUUID(),options:{...event.options,prompt:'A changed illustration'}});
  await call(403,{...event,options:{...event.options,automatic:{trigger:'timer',key:'period-1'}}});
  for(const automatic of [null,{trigger:'event'},{trigger:'event',key:'scene 1'},{trigger:'event',key:'scene',grant:true}])
    await call(422,{...event,options:{...event.options,automatic}});
  await call(422,{...automated,action:'save_image_permissions',expected_permission:auto.revision_token,
    settings:{...settings,automatic_triggers:['event'],timer_interval_seconds:61}});
  await call(404,{...event,agent_id:7,conversation_id:11});
  // Reference edits use the same secure controller, with no live provider work in HTTP tests.
  const refApp={canvas_id:fixture.reference_app.canvas.id};
  const refPolicy=(await call(200,refApp)).image_generation;
  const edited={...generate,...refApp,action:'image_edit',expected_permission:refPolicy.revision_token,
    request_id:randomUUID(),options:{prompt:'Keep this cactus; use a white pot',source:fixture.reference.id}};
  await call(403,edited);
  const editGrant=(await call(200,{...refApp,action:'save_image_permissions',expected_permission:refPolicy.revision_token,
    settings:{...settings,edit_enabled:true,daily_limit:4}})).image_generation;
  edited.expected_permission=editGrant.revision_token;
  await call(419,{...edited,csrf_token:'wrong'});
  await call(401,edited,{'X-Fixture-Anonymous':'1'});
  await call(403,edited,{'X-Fixture-User':'2'});
  for(const source of [23,'https://example.test/source.png','data:image/png;base64,AA==',null])
    await call(422,{...edited,options:{...edited.options,source}});
  await call(404,{...edited,options:{...edited.options,source:job.id}});
  await call(409,edited); // The independent automatic fixture still owns the canonical active slot.
  await call(200,{...automated,action:'save_image_permissions',expected_permission:auto.revision_token,settings:{...settings,enabled:false}});
  const variant=(await call(200,edited)).image_job;
  assert.equal(variant.operation,'edit');assert.equal(variant.source_id,fixture.reference.id);
  assert.equal((await call(200,edited)).image_job.id,variant.id);
  await call(409,{...edited,options:{...edited.options,prompt:'A different variant'}});
  const previous=(await call(200,{...refApp,action:'image_list',expected_permission:editGrant.revision_token,before:variant.id})).image_jobs;
  assert.deepEqual(previous.map(row=>row.id),[fixture.reference.id]);
  await call(422,{...refApp,action:'image_list',expected_permission:editGrant.revision_token,before:23});
  await call(404,{...refApp,action:'image_list',expected_permission:editGrant.revision_token,before:job.id});
  assert.doesNotMatch(JSON.stringify(variant),/asset_id|image_url|reference_json|user-media/);
  assert.doesNotMatch(JSON.stringify(job),/api_key|asset_url|config_json|prompt|provider_route|lease_token/);
  const gallery={canvas_id:fixture.gallery_app.canvas.id,revision:2,expected_permission:fixture.gallery_grant.revision_token};
  const catalog=(await call(200,{...gallery,action:'image_reuse_catalog'})).image_reuse;
  assert.deepEqual(catalog.selected,[]);assert.equal(catalog.rows[0].id,fixture.gallery_source.id);
  await call(404,{...gallery,action:'image_pixels',generation_id:fixture.gallery_source.id});
  const preview=(await call(200,{...gallery,action:'image_reuse_pixels',generation_id:fixture.gallery_source.id})).image_pixels;
  assert.ok(preview.data.startsWith('data:image/png;base64,'));assert.equal(preview.id,fixture.gallery_source.id);
  const reuse={...gallery,action:'image_reuse_save',expected_collection:catalog.revision_token,selected:[fixture.gallery_source.id]};
  await call(419,{...reuse,csrf_token:'wrong'});await call(401,reuse,{'X-Fixture-Anonymous':'1'});await call(403,reuse,{'X-Fixture-User':'2'});
  await call(422,{...reuse,selected:[23]});await call(422,{...reuse,selected:[fixture.gallery_source.id,fixture.gallery_source.id]});
  await call(422,{...reuse,selected:Array.from({length:21},()=>randomUUID())});await call(422,{...reuse,asset_id:23});
  await call(409,{...reuse,expected_collection:'0'.repeat(64)});await call(404,{...reuse,selected:[fixture.reference.id]});
  await call(422,{...gallery,action:'image_reuse_catalog',before:23});await call(404,{...gallery,action:'image_reuse_catalog',before:fixture.reference.id});
  const approved=(await call(200,reuse)).image_reuse;
  assert.deepEqual((await call(200,{...gallery,action:'image_list'})).image_jobs.map(row=>row.id),[fixture.gallery_source.id]);
  assert.equal((await call(200,{...gallery,action:'image_pixels',generation_id:fixture.gallery_source.id})).image_pixels.id,fixture.gallery_source.id);
  const areas=(await call(200,{...gallery,action:'image_selections'})).image_selections;assert.equal(areas.areas[0].name,'cover');
  const selection={...gallery,action:'image_selection_save',expected_selection:areas.revision_token,request_id:randomUUID(),area:'cover',operation:'select',generation_id:fixture.gallery_source.id};
  await call(419,{...selection,csrf_token:'wrong'});await call(401,selection,{'X-Fixture-Anonymous':'1'});await call(403,selection,{'X-Fixture-User':'2'});
  await call(403,{...selection,agent_id:8});await call(403,{...selection,conversation_id:12});
  for(const fields of [{area:'missing'},{generation_id:23},{request_id:23},{asset_id:23},{automatic:null},{automatic:{trigger:'event',key:'scene',untrusted:true}}])await call(422,{...selection,...fields});
  await call(403,{...selection,automatic:{trigger:'event',key:'scene'}});await call(404,{...selection,generation_id:fixture.reference.id});
  const picked=(await call(200,selection)).image_selections;assert.equal(picked.areas[0].image_id,fixture.gallery_source.id);
  assert.equal((await call(200,selection)).image_selections.duplicate,true);
  await call(409,{...selection,request_id:randomUUID(),generation_id:null});
  const choicePixels={...gallery,action:'image_selection_pixels',expected_selection:picked.revision_token,area:'cover'};
  assert.equal((await call(200,choicePixels)).image_pixels.id,fixture.gallery_source.id);
  await call(409,{...choicePixels,expected_selection:areas.revision_token});await call(422,{...choicePixels,area:23});
  assert.doesNotMatch(JSON.stringify(picked),/output_hash|asset_id|reuse_grant|user-media|data:image/);
  await call(409,{...reuse,selected:[]});
  await call(200,{...reuse,expected_collection:approved.revision_token,selected:[]});
  await call(404,{...gallery,action:'image_pixels',generation_id:fixture.gallery_source.id});
  assert.deepEqual((await call(200,{...gallery,action:'image_list'})).image_jobs,[]);
  assert.equal((await call(200,{...gallery,action:'image_selections'})).image_selections.areas[0].available,false);
  await call(404,choicePixels);
  assert.doesNotMatch(logs,/PHP (?:Fatal error|Warning|Parse error)/);
  console.log('Canvas images HTTP passed: manual/automatic/reference-edit grants, reviewed version reuse and revocation, scoped history, nested input validation, canonical recovery, CSRF, owner/Agent/Chat scope and rolling caps.');
}catch(error){console.error(logs.slice(-4000));throw error;}
finally{server?.kill('SIGTERM');if(server&&server.exitCode===null)await new Promise(resolve=>server.once('exit',resolve));await fs.rm(root,{recursive:true,force:true});}
