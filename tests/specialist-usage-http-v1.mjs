import assert from 'node:assert/strict';
import { randomBytes } from 'node:crypto';
import { execFileSync, spawn } from 'node:child_process';
import fs from 'node:fs/promises';
import net from 'node:net';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const source=path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const root=await fs.mkdtemp(path.join(os.tmpdir(),'vp3-sm2-http-'));
const mysql=process.argv.includes('mysql');
const php=process.env.PHP_BINARY||'php';
const suffix=randomBytes(6).toString('hex');
const fixture=path.join(source,'tests/fixtures/specialist-usage-http-v1.php');
const env={...process.env,VP3_USAGE_HTTP_ROOT:root,VP3_USAGE_HTTP_MYSQL:mysql?'1':'0',
  VP3_USAGE_HTTP_DATABASE:'vp3_usage_http_'+suffix,VP3_USAGE_HTTP_READER:'vp3uh_'+suffix,
  VP3_USAGE_HTTP_READER_PASSWORD:randomBytes(24).toString('hex')};
const run=(action,...args)=>{
  const out=execFileSync(php,[fixture,action,...args],{env,encoding:'utf8',maxBuffer:5*1024*1024});
  return out.trim()?JSON.parse(out):null;
};
let server=null,logs='',checks=0;
try{
  await fs.mkdir(path.join(root,'api'));
  await fs.cp(path.join(source,'includes'),path.join(root,'includes'),{recursive:true});
  await fs.copyFile(path.join(source,'api/specialist-usage-v1.php'),path.join(root,'api/specialist-usage-v1.php'));
  if(mysql){
    await fs.cp(path.join(source,'admin'),path.join(root,'admin'),{recursive:true});
    for(const asset of await fs.readdir(source)){
      if(/\.(js|css)$/.test(asset))await fs.copyFile(path.join(source,asset),path.join(root,asset));
    }
  }
  await fs.writeFile(path.join(root,'ready.txt'),'ready');
  await fs.writeFile(path.join(root,'router.php'),[
    '<?php',
    "$path=parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH);",
    "if($path==='/fixture-participant'){",
    "    require_once __DIR__.'/includes/participant-updates-v1.php';",
    "    $GLOBALS['VP3_PARTICIPANT_RESOURCE_SCOPE_V1']=['owner'=>1,'participant'=>9,'agent'=>0];",
    "    require __DIR__.'/api/specialist-usage-v1.php';",
    '    return true;',
    '}',
    'return false;',
  ].join('\n'));
  const setup=run('setup');
  assert.equal(setup.readonly_enforced,true);
  const sessions=setup.sessions;
  const probe=net.createServer();
  await new Promise(resolve=>probe.listen(0,'127.0.0.1',resolve));
  const port=probe.address().port;
  await new Promise(resolve=>probe.close(resolve));
  server=spawn(php,['-d','session.save_path='+path.join(root,'sessions'),'-d','display_errors=0',
    '-S','127.0.0.1:'+port,'-t',root,path.join(root,'router.php')],{env,stdio:['ignore','ignore','pipe']});
  server.stderr.on('data',chunk=>{logs+=chunk;});
  const base='http://127.0.0.1:'+port;
  let ready=false;
  for(let attempt=0;attempt<80;attempt++){
    try{if((await fetch(base+'/ready.txt')).ok){ready=true;break;}}catch{}
    await new Promise(resolve=>setTimeout(resolve,50));
  }
  assert.ok(ready,logs);
  const privatePattern=/private-(?:password|subscription-metadata|trace|stage|provider-request|soul|key|config)[^"]*|private-email-|password_hash|package_snapshot_json|metadata_json|provider_request_id|specialist_soul_revision|SQLSTATE/i;
  async function call(input={},status=200,{user=1,method='GET',binding=true,headers={},route='/api/specialist-usage-v1.php',body}={}){
    const url=base+route+(new URLSearchParams(input).size?'?'+new URLSearchParams(input):'');
    const requestHeaders={Accept:'application/json',...(user===null?{}:{Cookie:sessions[user].cookie}),
      ...(user!==null&&binding?{'X-VP3-Owner-Binding':sessions[user].binding}:{}),...headers};
    const response=await fetch(url,{method,headers:requestHeaders,...(body===undefined?{}:{body}),redirect:'manual'});
    const text=await response.text();
    assert.equal(response.status,status,text+'\n'+logs.slice(-4000));
    assert.match(response.headers.get('cache-control')??'',/no-store/);
    assert.match(response.headers.get('cache-control')??'',/private/);
    assert.equal(response.headers.get('x-content-type-options'),'nosniff');
    assert.doesNotMatch(text,privatePattern);
    const value=JSON.parse(text);
    assert.equal(value.ok,status===200);
    if(status===200){
      assert.equal(value.protocol,'specialist_usage_v1');
      assert.equal(value.ownerBinding,sessions[user].binding);
      assert.deepEqual(Object.keys(value).sort(),['ok','ownerBinding','protocol','report','subject']);
      assert.deepEqual(Object.keys(value.subject).sort(),['display_name','id']);
    }
    if(status===405)assert.equal(response.headers.get('allow'),'GET');
    checks++;
    return value;
  }
  const before=run('snapshot');
  assert.deepEqual(before,setup.snapshot);
  let owner=await call();
  assert.equal(owner.subject.id,1);
  assert.equal(owner.report.available,true);
  assert.equal(owner.report.period.kind,'subscription');
  assert.equal(owner.report.period.timezone,'UTC');
  assert.equal(owner.report.period.start,setup.window.start);
  assert.equal(owner.report.period.end,setup.window.end);
  assert.equal(owner.report.summary.executions,8);
  assert.equal(owner.report.summary.model_tokens,1240);
  assert.equal(owner.report.summary.cloud_tokens,225);
  assert.equal(owner.report.summary.package_tokens,200);
  assert.equal(owner.report.summary.credit_tokens,25);
  assert.equal(owner.report.summary.known_cost_micros,660);
  assert.equal(owner.report.summary.legacy_debit_entries,1);
  assert.equal(owner.report.summary.legacy_debit_model_tokens,60);
  assert.equal(owner.report.summary.legacy_debit_known_cost_micros,180);
  assert.equal(owner.report.summary.pending_requests,1);
  assert.equal(owner.report.summary.rejected_requests,1);
  assert.equal(owner.report.balance.package_allowance,1000);
  assert.equal(owner.report.balance.used,200);
  assert.equal(owner.report.balance.credits_remaining,150);
  assert.equal(owner.report.balance.reserved,50);
  assert.equal(owner.report.balance.remaining,900);
  assert.equal(owner.report.balance.subscription,undefined);
  assert.doesNotMatch(JSON.stringify(owner),/other-owner-only-model/);
  const funding=key=>owner.report.by_funding.find(row=>row.key===key).summary;
  assert.equal(funding('user_provider').model_tokens,60);
  assert.equal(funding('user_provider').known_cost_micros,180);
  assert.equal(funding('user_provider').cloud_tokens,0);
  assert.equal(funding('homeserver_local').model_tokens,1000);
  assert.equal(funding('homeserver_local').cloud_tokens,0);
  assert.equal(funding('homeserver_local').known_cost_requests,0);
  assert.equal(funding('vp3_cloud').known_cost_micros,480);
  const pending=owner.report.recent.find(row=>row.service_status==='pending');
  assert.equal(pending.model_tokens,null);
  assert.equal(pending.cost_micros,null);
  assert.equal(pending.cost_status,'pending');
  const unpriced=owner.report.recent.find(row=>row.model==='unpriced');
  assert.equal(unpriced.model_tokens,15);
  assert.equal(unpriced.cost_status,'unpriced');
  const recentKeys=['row_key','origin','created_at','specialist_id','source','provider','model','service_status',
    'usage_known','usage_split_known','model_tokens','cloud_tokens','cost_micros','cost_status','cost_currency','cost_basis','is_background'].sort();
  for(const row of owner.report.recent)assert.deepEqual(Object.keys(row).sort(),recentKeys);
  await call({},401,{user:null});
  await call({},401,{user:4});
  await call({},403,{user:5});
  await call({},403,{route:'/fixture-participant'});
  await call({},409,{binding:false});
  await call({},409,{headers:{'X-VP3-Owner-Binding':sessions[2].binding}});
  await call({ownerBinding:sessions[1].binding},200,{binding:false});
  await call({'ownerBinding[]':sessions[1].binding},409,{binding:false});
  for(const method of ['POST','PUT','PATCH','DELETE'])await call({},405,{method});
  for(const input of [
    {user:'2'},{user_id:'2'},{owner_user_id:'2'},{view:'soul'},{'view[]':'owner'},
    {period:'billing'},{'period[]':'subscription'},{specialist:'email'},{specialist:'../gmail'},
    {'specialist[]':'gmail'},{page:'0'},{page:'-1'},{page:'1.5'},{page:'01'},{page:'1000000'},
    {'page[]':'1'},{per_page:'0'},{per_page:'51'},{per_page:'1e2'},
    {api_key:'ignored'},{VP3_SPECIALIST_USAGE_READ_ONLY:'0'}
  ])await call(input,422);
  const gmail=await call({specialist:'gmail'});
  assert.equal(gmail.report.summary.executions,2);
  assert.equal(gmail.report.summary.model_tokens,60);
  assert.equal(gmail.report.summary.known_cost_micros,180);
  assert.equal(gmail.report.summary.cloud_tokens,0);
  assert.ok(gmail.report.recent.every(row=>row.specialist_id==='gmail'));
  const unattributed=await call({specialist:'unattributed'});
  assert.equal(unattributed.report.summary.cloud_tokens,100);
  assert.equal(unattributed.report.summary.legacy_debit_entries,1);
  const first=await call({per_page:'2',page:'1'});
  const second=await call({per_page:'2',page:'2'});
  assert.equal(first.report.recent.length,2);
  assert.equal(second.report.recent.length,2);
  assert.ok(!first.report.recent.some(row=>second.report.recent.some(other=>other.row_key===row.row_key)));
  assert.equal(first.report.pagination.total,9);
  assert.equal((await call({page:'999999'})).report.pagination.page,1);
  for(const period of ['today','month','all'])assert.equal((await call({period})).report.period.kind,period);
  const other=await call({},200,{user:2});
  assert.equal(other.subject.id,2);
  assert.equal(other.report.summary.model_tokens,777);
  assert.equal(other.report.summary.cloud_tokens,777);
  assert.equal(other.report.summary.executions,1);
  assert.equal(other.report.recent[0].model,'other-owner-only-model');
  await call({view:'admin',user:'2'},403);
  const admin=await call({view:'admin',user:'2'},200,{user:3});
  assert.equal(admin.subject.id,2);
  assert.deepEqual(admin.report.summary,other.report.summary);
  const delegated=await call({view:'admin',user:'2'},200,{user:6});
  assert.deepEqual(delegated.report.summary,other.report.summary);
  const inactive=await call({view:'admin',user:'4'},200,{user:3});
  assert.equal(inactive.subject.id,4);
  assert.equal(inactive.report.summary.cloud_tokens,321);
  assert.equal(inactive.report.summary.executions,1);
  await call({view:'admin',user:'999'},404,{user:3});
  for(const input of [{view:'admin'},{view:'admin',user:'0'},{view:'admin',user:'02'},
    {view:'admin','user[]':'2'},{view:'admin',user:'2.0'},{view:'admin',user:'2',owner_user_id:'1'}]){
    await call(input,422,{user:3});
  }
  await call({view:'admin',user:'2'},409,{user:3,headers:{'X-VP3-Owner-Binding':sessions[2].binding}});
  const due=await call({},200,{user:7});
  assert.equal(due.report.available,false);
  assert.equal(due.report.period.status,'renewal_due');
  assert.equal(due.report.balance.period_refresh_due,true);
  assert.equal(due.report.balance.period.end,setup.window.due_end);
  assert.equal(due.report.balance.package_allowance,0);
  assert.equal(due.report.balance.remaining,30);
  assert.equal(due.report.summary.executions,null);
  const dueHistory=await call({period:'all'},200,{user:7});
  assert.equal(dueHistory.report.summary.cloud_tokens,80);
  assert.equal(dueHistory.report.balance.period_refresh_due,true);
  const noSub=await call({},200,{user:8});
  assert.equal(noSub.report.period.status,'no_subscription');
  assert.equal(noSub.report.summary.executions,null);
  assert.equal(noSub.report.balance.remaining,0);
  assert.equal((await call({period:'all'},200,{user:8})).report.summary.model_tokens,10);
  const adminOwn=await call({},200,{user:3});
  assert.equal(adminOwn.report.balance.unlimited,true);
  assert.equal(adminOwn.report.balance.remaining,null);
  assert.equal(adminOwn.report.period.status,'no_subscription');
  assert.deepEqual(run('snapshot'),before,
    'All real bootstrap/controller reads, including overdue local periods, must leave every stored table unchanged.');

  if(mysql){
    for(const selected of [1,7]){
      const response=await fetch(base+'/admin/ai-data-usage-v236.php?user='+selected,{headers:{Cookie:sessions[3].cookie}});
      const html=await response.text();
      assert.equal(response.status,200,html+'\n'+logs.slice(-4000));
      assert.match(html,/<title>AI Data Usage \| VP3 Admin<\/title>/);
      assert.match(html,/data-specialist-usage-read-only/);
      for(const heading of ['Execution Mix','Recent AI Executions','Recent Data Retrievals','Shared Knowledge Index']){
        assert.ok(html.includes('<h2>'+heading+'</h2>'),'Missing retained admin panel: '+heading);
      }
      const executionMix=html.match(/<h2>Execution Mix<\/h2>([\s\S]*?)<h2>Recent AI Executions<\/h2>/)?.[1]??'';
      assert.match(executionMix,/HomeServer Local<\/span><\/td><td>1<\/td><td>1,000<\/td><td>0<\/td>/);
      assert.match(executionMix,/Connected Provider<\/span><\/td><td>3<\/td><td>70<\/td><td>0<\/td>/);
      assert.match(html,/Retained ledger agent/);
      assert.match(html,/Retained retrieval agent/);
      assert.match(html,/Retained knowledge reading/);
      assert.match(html,/fixture\.retained-ledger/);
      assert.match(html,/1 active pointer/);
      assert.match(html,/Stored header notice/);
      assert.match(html,/id="specialistUsageAdminReport"/);
      assert.match(html,new RegExp('"subjectId":'+selected+'\\b'));
      assert.doesNotMatch(html,/AI usage is unavailable|Check Database Upgrade|SQLSTATE|Fatal error|private-agent-instructions-canary|Unseen retained tool activity/);
      assert.doesNotMatch(html,/window\.VP3_AGENT_PHONE_SHELL_V1|window\.VP3_PHONE_WORKSPACE_V1|<script[^>]+agent-phone-shell-v1\.js/,
        'The read-only report page must not initialize automatic phone activity or workspace polling.');
      assert.deepEqual(run('snapshot'),before,
        'The real admin header, old ledgers and selected specialist report must not reconcile notifications or renew periods.');
      checks++;
    }
    assert.equal(run('sql',"SELECT COUNT(*) AS n FROM notifications WHERE source_type='agent_tool_history'")[0].n,0,
      'An unseen native tool-history row must not be promoted during a report page read.');
    async function revokeDuringProjection({input={},user=1,status,mutate,restore}){
      const lock=spawn(php,[fixture,'hold-ledger'],{env,stdio:['pipe','pipe','pipe']});
      let lockOutput='',lockErrors='',released=false,changed=false,outcome=null;
      lock.stderr.on('data',chunk=>{lockErrors+=chunk;});
      const unlock=async()=>{
        if(released)return;
        released=true;
        if(lock.exitCode!==null)return;
        lock.stdin.end('x');
        await new Promise(resolve=>lock.once('exit',resolve));
      };
      let pending;
      try{
        await new Promise((resolve,reject)=>{
          const timer=setTimeout(()=>reject(new Error('Ledger lock was not acquired: '+lockErrors)),10000);
          lock.stdout.on('data',chunk=>{
            lockOutput+=chunk;
            if(lockOutput.includes('locked\n')){clearTimeout(timer);resolve();}
          });
          lock.once('exit',code=>{clearTimeout(timer);if(!lockOutput.includes('locked\n'))reject(new Error('Ledger lock failed '+code+': '+lockErrors));});
        });
        // A ledger-only lock cannot block initial actor/administrator checks.
        // Observing the app connection waiting proves it entered the real report.
        pending=call(input,status,{user}).then(value=>(outcome={value}),error=>(outcome={error}));
        let blocked=false;
        for(let attempt=0;attempt<100;attempt++){
          if(run('blocked')){blocked=true;break;}
          if(outcome)break;
          await new Promise(resolve=>setTimeout(resolve,30));
        }
        assert.ok(blocked,'The authorized request did not enter its ledger projection: '+(outcome?.error?.message??logs.slice(-2000)));
        mutate();changed=true;
        await unlock();
        await pending;
        if(outcome.error)throw outcome.error;
        assert.deepEqual(Object.keys(outcome.value).sort(),['error','message','ok'],
          'Revocation after projection admission must return no private report data.');
      }finally{
        await unlock();
        if(pending)await pending;
        if(changed)restore();
      }
      assert.deepEqual(run('snapshot'),before,'The race fixture restores its explicit mutation; reporting itself stays read-only.');
    }
    await revokeDuringProjection({status:403,
      mutate:()=>run('sql','UPDATE users SET is_active=0 WHERE id=1'),
      restore:()=>run('sql','UPDATE users SET is_active=1 WHERE id=1')});
    await revokeDuringProjection({status:403,
      mutate:()=>run('sql',"DELETE FROM role_permissions WHERE role='fan' AND permission_key='account.access'"),
      restore:()=>run('sql',"INSERT INTO role_permissions VALUES('fan','account.access')")});
    await revokeDuringProjection({status:401,
      mutate:()=>run('sql',"UPDATE users SET password_hash='rotated-during-projection' WHERE id=1"),
      restore:()=>run('sql',"UPDATE users SET password_hash='private-password-canary-1' WHERE id=1")});
    await revokeDuringProjection({input:{view:'admin',user:'2'},user:6,status:403,
      mutate:()=>run('sql',"DELETE FROM role_permissions WHERE role='producer' AND permission_key='ai.manage'"),
      restore:()=>run('sql',"INSERT INTO role_permissions VALUES('producer','ai.manage')")});
    await revokeDuringProjection({input:{view:'admin',user:'2'},user:3,status:404,
      mutate:()=>run('sql','DELETE FROM users WHERE id=2'),
      restore:()=>run('sql',"INSERT INTO users VALUES(2,'private-email-2@example.test','Usage Owner 2','fan',1,'private-password-canary-2',NULL,'private-avatar-2')")});
  }

  // Real session fingerprints and fresh permissions, never fixture user headers.
  run('sql',"UPDATE users SET password_hash='rotated-private-password' WHERE id=2");
  let expected=run('snapshot');
  await call({},401,{user:2});
  assert.deepEqual(run('snapshot'),expected);
  sessions[2]=run('session','2');
  await call({},200,{user:2});
  run('sql',"DELETE FROM role_permissions WHERE role='producer' AND permission_key='ai.manage'");
  expected=run('snapshot');
  await call({view:'admin',user:'2'},403,{user:6});
  assert.deepEqual(run('snapshot'),expected);
  run('sql',"UPDATE users SET is_active=0 WHERE id=6");
  expected=run('snapshot');
  await call({},401,{user:6});
  assert.deepEqual(run('snapshot'),expected);

  // Incomplete storage returns an explicit unavailable projection, without
  // attempting the schema installation which the report credential forbids.
  run('sql','ALTER TABLE ai_execution_ledger RENAME TO saved_execution_ledger');
  expected=run('snapshot');
  const missing=await call({period:'all'});
  assert.equal(missing.report.available,false);
  assert.equal(missing.report.period.status,'usage_unavailable');
  assert.equal(missing.report.summary.executions,null);
  assert.deepEqual(run('snapshot'),expected);
  run('sql','ALTER TABLE saved_execution_ledger RENAME TO ai_execution_ledger');
  assert.doesNotMatch(logs,/Fatal error|SQLSTATE|command denied|attempt to write a readonly database|read.only transaction|Notification create failed|activity reconcile failed/i,
    'The production bootstrap must not even attempt incidental storage maintenance on the report lane.');
  console.log('PASS specialist usage HTTP '+(mysql?'MySQL':'SQLite')+': '+checks
    +' actual HTTP requests'+(mysql?' (70 API requests and two populated admin page reads)':'')
    +'; real bootstrap, sessions, current permissions, owner/admin isolation, bounded history, funding/cost privacy and enforced read-only database.');
}finally{
  if(server){
    if(server.exitCode===null){
      server.kill('SIGTERM');
      await new Promise(resolve=>server.once('exit',resolve));
    }
  }
  try{run('cleanup');}finally{await fs.rm(root,{recursive:true,force:true});}
}
