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
  assert.doesNotMatch(JSON.stringify(job),/api_key|asset_url|config_json|prompt|provider_route|lease_token/);
  assert.doesNotMatch(logs,/PHP (?:Fatal error|Warning|Parse error)/);
  console.log('Canvas images HTTP passed: actual controller, default-off permissions, exact version/token, CSRF, owner/Agent/Chat isolation, idempotency, strict fields, cap429 and private status.');
}catch(error){console.error(logs.slice(-4000));throw error;}
finally{server?.kill('SIGTERM');if(server&&server.exitCode===null)await new Promise(resolve=>server.once('exit',resolve));await fs.rm(root,{recursive:true,force:true});}
