// Real PHP sessions, request gates and controllers. Pause the provider boundary
// and the schema inspection only in a disposable copy, on independent workers.
import assert from 'node:assert/strict';
import {spawn,execFileSync} from 'node:child_process';
import {mkdtempSync,readFileSync,writeFileSync,cpSync,existsSync,rmSync} from 'node:fs';
import {fileURLToPath} from 'node:url';
import {tmpdir} from 'node:os';
import {join} from 'node:path';
import {prepareMainFeedSite} from './fixtures/main-feed-site-v1.mjs';
import {localPort} from './fixtures/phone-site-v1.mjs';
const repo=fileURLToPath(new URL('../',import.meta.url)), temp=mkdtempSync(join(tmpdir(),'vp3-session-'));
const root=join(temp,'web'),sessions=join(temp,'sessions'),php=process.env.VP3_PHP_BINARY||'php';
const servers=[],urls=[],wait=ms=>new Promise(r=>setTimeout(r,ms));
const edit=(name,needle,replace)=>{
  const file=join(root,name),s=readFileSync(file,'utf8');assert.ok(s.includes(needle));
  writeFileSync(file,s.replace(needle,replace));
};
const gate=name=>`
  $rootDir=dirname(STONEFELLOW_ROOT);
  touch($rootDir.'/${name}.started');
  for($i=0;$i<3400&&!is_file($rootDir.'/${name}.release');$i++)usleep(50000);
  if(!is_file($rootDir.'/${name}.release'))throw new RuntimeException('fixture timeout');
`;
const release=name=>writeFileSync(join(temp,name+'.release'),'');
const started=async name=>{
  for(let i=0;i<190;i++){if(existsSync(join(temp,name+'.started')))return;await wait(50)}
  assert.fail('did not reach '+name);
};
try{
  const owner=prepareMainFeedSite(repo,root,sessions,php,temp);
  cpSync(join(repo,'admin'),join(root,'admin'),{recursive:true});
  execFileSync(php,['-r',`
    $db=new PDO('sqlite:'.$argv[1]);
    $db->exec("UPDATE users SET role='admin' WHERE id=1;
      INSERT OR IGNORE INTO permissions VALUES ('admin.access'),('users.manage');
      INSERT OR IGNORE INTO role_permissions VALUES ('admin','admin.access'),('admin','chat.access'),('admin','account.access'),('admin','users.manage');
      CREATE TABLE IF NOT EXISTS cognitive_presentation_state_v510(test_id INTEGER);
      CREATE TABLE IF NOT EXISTS cognitive_return_digests_v510(test_id INTEGER)");
  `,join(temp,'data.sqlite')]);
  // Even feature loading must not serialize simultaneous signed-in navigations.
  edit('includes/bootstrap.php', "require_once __DIR__.'/homeserver-vp3.php';", `
    if(defined('STONEFELLOW_ROOT') && !empty($_SESSION['user_id']) &&
        ($_SERVER['REQUEST_METHOD']??'')==='GET' &&
        in_array(basename($_SERVER['SCRIPT_FILENAME']),['chat.php','upgrade.php','cognitive-presentation-v510.php'],true) &&
        session_status()===PHP_SESSION_ACTIVE)throw new RuntimeException('Lock held across feature loading');
    require_once __DIR__.'/homeserver-vp3.php';`);
  edit('api/cognitive-presentation-v510.php','$result=vp3_initiative_pump_v1(',
    `if(session_status()===PHP_SESSION_ACTIVE)throw new RuntimeException('Lock still held');
      ${gate('tick')} $result=['ok'=>true,'reason'=>'no_work']; if(false)$result=vp3_initiative_pump_v1(`);
  edit('upgrade.php','$complete=vp3_upgrade_complete();',gate('schema')+'$complete=vp3_upgrade_complete();');
  writeFileSync(join(root,'hold.php'),`<?php require __DIR__.'/includes/bootstrap.php';${gate('hold')}`);
  writeFileSync(join(root,'includes','sample-fault.php'),`<?php
    require_once __DIR__.'/agent-top-of-mind-v1.php';
    require_once __DIR__.'/agent-top-of-mind-specialists-v1.php';
    require_once __DIR__.'/agent-annotation-workspace-v1.php';
    try{vp3_annotation_item_v1(db(),[],['kind'=>'email','row'=>['capture_enc'=>'']]);}catch(Throwable){}
    if(!function_exists('agent_connection_email_chat_authority_v1')||!function_exists('agent_connection_gmail_id_v1'))exit('absent');
    $issues=[];
    foreach(['annotation','image'] as $part)
      vp3_work_projection_v1($part,static fn()=>throw new Error('PRIVATE_BRIEF'),$issues);
    echo 'observed';
  `);
  writeFileSync(join(root,'fault.php'),`<?php require __DIR__.'/includes/bootstrap.php';require __DIR__.'/includes/sample-fault.php';`);
  for(let i=0;i<4;i++){
    const port=await localPort();
    servers.push(spawn(php,['-d','session.save_path='+sessions,'-d','display_errors=0','-S','127.0.0.1:'+port,'-t',root],{stdio:process.env.VP3_TEST_VERBOSE?'inherit':'ignore'}));
    urls.push('http://127.0.0.1:'+port+'/');
  }
  await Promise.all(urls.map(async u=>{
    for(let i=0;i<60;i++){try{if((await fetch(u+'health.txt')).ok)return}catch{}await wait(60)}
    assert.fail('worker did not start');
  }));
  const headers={Cookie:'PHPSESSID='+owner.session,'X-VP3-Working-Attention':owner.binding,Accept:'application/json'};
  const request=(worker,uri,options={})=>fetch(urls[worker]+uri,{headers,redirect:'manual',signal:AbortSignal.timeout(186000),...options});
  const endpoint='api/cognitive-presentation-v510.php';
  const tick=(worker,extra={})=>request(worker,endpoint,{method:'POST',headers:{...headers,'Content-Type':'application/json'},
    body:JSON.stringify({action:'initiative_tick',agent_id:7,conversation_id:8,policy_revision:'a'.repeat(32),csrf_token:owner.csrf,...extra})});
  const diagnostics=endpoint+'?action=initiative_diagnostics&conversation_id=8&agent_id=7';
  const nav=()=>({headers:{...headers,Accept:'text/html'},signal:AbortSignal.timeout(7500)});
  assert.equal((await tick(1,{csrf_token:'invalid'})).status,419);
  assert.equal((await tick(1,{conversation_id:9})).status,404);
  assert.equal((await request(1,diagnostics,{headers:{...headers,'X-VP3-Working-Attention':'invalid'}})).status,403);
  assert.equal((await request(1,diagnostics,{headers:{}})).status,403);
  assert.notEqual((await request(1,'upgrade.php?check=1',{headers:{}})).status,200);
  const active=tick(0);await started('tick');
  const second=await tick(1);
  assert.equal((await second.json()).reason,'already_running');
  const check=request(2,'upgrade.php?check=1');await started('schema');
  const read=async uri=>{
    const r=await request(1,uri,nav());
    assert.equal(r.status,200,uri);
    const timing=r.headers.get('server-timing');
    assert.match(timing,/vp3_held;dur=/);
    console.log('PASS while work held',uri.split('?')[0],timing.replace(/vp3_trace;desc="[^"]+"/,'trace'));
    return r;
  };
  assert.match(await (await read('upgrade.php')).text(),/id="upgradeStatus"/);
  assert.match(await (await read('chat.php')).text(),/id="chatThread"/);
  assert.equal((await (await read(diagnostics)).json()).diagnostics.conversation_id,8);
  release('schema');assert.deepEqual(await (await check).json(),{complete:false});
  if(process.env.VP3_REPLAY_SECONDS){
    await wait(Math.min(150,Number(process.env.VP3_REPLAY_SECONDS))*1000);
    assert.match(await (await read('chat.php')).text(),/id="chatThread"/);
    assert.equal((await (await read(diagnostics)).json()).diagnostics.conversation_id,8);
  }
  release('tick');assert.equal((await active).status,200);
  assert.equal((await (await tick(1)).json()).reason,'no_work');
  const holder=request(0,'hold.php');await started('hold');
  const waiting=request(3,'upgrade.php',nav());await wait(850);release('hold');
  const prior=await holder,delayed=await waiting;
  assert.equal(delayed.status,200);
  assert.equal(await (await request(1,'fault.php')).text(),'observed');
  const log=readFileSync(join(root,'private/runtime-v125/processes/requests.jsonl'),'utf8');
  const rows=log.trim().split('\n').map(l=>JSON.parse(l));
  const blocked=rows.find(r=>r.trace===delayed.headers.get('x-vp3-process'));
  assert.equal(blocked.prior,prior.headers.get('x-vp3-process'));
  assert.ok(blocked.timing.session>=250);
  assert.doesNotMatch(log,/PRIVATE_BRIEF|csrf_token/);
  for(const secret of [owner.csrf,owner.binding,owner.session])assert.ok(!log.includes(secret));
  const admin=await (await request(1,'admin/process-debug-v1.php')).text();
  assert.match(admin,/Overlap · hold\.php/);
  assert.match(admin,/annotation · sample-fault\.php:\d+/);
  assert.match(admin,/image · sample-fault\.php:\d+/);
  assert.ok(!log.includes(temp));
  // Revocation is persisted, even if the same account becomes active later.
  const enabled=value=>execFileSync(php,['-r',`
    (new PDO('sqlite:'.$argv[1]))->exec("UPDATE users SET is_active=".$argv[2]." WHERE id=1");
  `,join(temp,'data.sqlite'),String(value)]);
  enabled(0);
  assert.equal((await request(1,diagnostics)).status,403);
  enabled(1);
  assert.equal((await request(1,diagnostics)).status,403);
  assert.notEqual((await request(1,'upgrade.php',nav())).status,200);
  console.log('PASS session overlap attribution, access fences, duplicate prevention, release, read-only Upgrade and scoped DDD');
}finally{
  for(const s of servers)s.kill();
  rmSync(temp,{recursive:true,force:true});
}
