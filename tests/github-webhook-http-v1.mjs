import assert from 'node:assert/strict';
import {spawn} from 'node:child_process';
import {createHmac,randomUUID} from 'node:crypto';
import fs from 'node:fs/promises';
import os from 'node:os';
import path from 'node:path';
import {fileURLToPath} from 'node:url';
import {localPort} from './fixtures/phone-site-v1.mjs';
const source=fileURLToPath(new URL('..',import.meta.url));
const root=await fs.mkdtemp(path.join(os.tmpdir(),'vp3-webhook-http-'));
const env={...process.env,VP3_PR_HTTP_SOURCE:source,VP3_PR_FIXTURE_ROOT:path.join(root,'private'),VP3_PR_FIXTURE_DB:path.join(root,'fixture.sqlite')};
delete env.VP3_TEST_MYSQL_DSN;
let server,logs='',checks=0;
try{
  await fs.mkdir(path.join(root,'api'));await fs.mkdir(path.join(root,'includes'));
  await fs.copyFile(path.join(source,'api/github-webhook-v1.php'),path.join(root,'api/github-webhook-v1.php'));
  await fs.copyFile(path.join(source,'tests/fixtures/github-webhook-http-v1.php'),path.join(root,'includes/bootstrap.php'));
  await fs.writeFile(path.join(root,'includes/agent-github-webhooks-v1.php'),'<?php require_once getenv("VP3_PR_HTTP_SOURCE")."/includes/agent-github-webhooks-v1.php";');
  await fs.writeFile(path.join(root,'ready.txt'),'ready');
  const port=await localPort(),base='http://127.0.0.1:'+port,endpoint=base+'/api/github-webhook-v1.php';
  server=spawn(process.env.VP3_PHP_BINARY||'php',['-d','display_errors=0','-S','127.0.0.1:'+port,'-t',root],{env,stdio:['ignore','ignore','pipe']});
  server.stderr.on('data',b=>logs+=b);
  for(let i=0;;i++){try{if((await fetch(base+'/ready.txt')).ok)break;}catch{}if(i>100)throw Error('Webhook fixture did not start');await new Promise(r=>setTimeout(r,40));}
  const body=JSON.stringify({installation:{id:5},repository:{id:1357596172},pull_request:{number:1008,title:'Private résumé'}});
  const sign=text=>'sha256='+createHmac('sha256','fixture-secret-'.repeat(4)).update(text).digest('hex');
  const headers={'Content-Type':'application/json','X-GitHub-Event':'pull_request','X-GitHub-Delivery':randomUUID(),'X-Hub-Signature-256':sign(body),'X-Test-User':'0'};
  async function request(expected,options){const response=await fetch(endpoint,options),raw=await response.text();assert.equal(response.status,expected,raw);assert.match(response.headers.get('cache-control'),/no-store/);assert.equal(response.headers.get('x-content-type-options'),'nosniff');assert.ok(!raw.includes('Private')&&!raw.includes('fixture-secret-')&&!raw.includes('ghu_'));const data=JSON.parse(raw);assert.equal(data.ok,expected===202);checks++;return data;}
  await request(405,{method:'GET'});
  await request(415,{method:'POST',headers:{'Content-Type':'text/plain'},body});
  await request(403,{method:'POST',headers:{'Content-Type':'application/json'},body});
  assert.equal((await request(202,{method:'POST',headers,body})).duplicate,false);checks++;
  assert.equal((await request(202,{method:'POST',headers,body})).duplicate,true);checks++;
  await request(403,{method:'POST',headers,body:body+' '});
  await request(409,{method:'POST',headers:{...headers,'X-GitHub-Event':'status'},body});
  const bad='{broken';await request(422,{method:'POST',headers:{...headers,'X-Hub-Signature-256':sign(bad),'X-GitHub-Delivery':randomUUID()},body:bad});
  const ping=JSON.stringify({zen:'fixture'});await request(202,{method:'POST',headers:{...headers,'X-GitHub-Event':'ping','X-GitHub-Delivery':randomUUID(),'X-Hub-Signature-256':sign(ping)},body:ping});
  await request(413,{method:'POST',headers,body:'x'.repeat(1048577)});
  console.log('GITHUB_WEBHOOK_HTTP_V1=PASS ('+checks+' cases)');
}catch(error){console.error(logs.slice(-5000));throw error;}finally{server?.kill();}
