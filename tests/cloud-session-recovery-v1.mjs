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
      CREATE TABLE IF NOT EXISTS cognitive_presentation_state_v510(
        owner_user_id INTEGER NOT NULL,agent_namespace TEXT NOT NULL,last_meaningful_at TEXT NOT NULL,
        baseline_notification_id INTEGER NOT NULL DEFAULT 0,last_voice_notification_id INTEGER NOT NULL DEFAULT 0,
        last_seen_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY(owner_user_id,agent_namespace));
      CREATE TABLE IF NOT EXISTS cognitive_return_digests_v510(
        id INTEGER PRIMARY KEY,public_id TEXT NOT NULL UNIQUE,owner_user_id INTEGER NOT NULL,
        agent_namespace TEXT NOT NULL,start_notification_id INTEGER NOT NULL DEFAULT 0,
        end_notification_id INTEGER NOT NULL DEFAULT 0,idle_minutes INTEGER NOT NULL DEFAULT 0,
        summary TEXT NOT NULL,items_json TEXT NOT NULL,status TEXT NOT NULL DEFAULT 'presented',
        created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,acknowledged_at TEXT,dismissed_at TEXT,
        UNIQUE(owner_user_id,agent_namespace,end_notification_id))");
  `,join(temp,'data.sqlite')]);
  const httpOnly=process.argv.includes('--phase2-http');
  const phase2=httpOnly||process.argv.includes('--phase2');
  if(phase2){
    // Persist the actual owner and agent scope for the voice-candidate read.
    // The temporary site has no live presence, so the reader should defer.
    execFileSync(php,['-r',`
      require $argv[1].'/includes/agent-brain-v82.php';
      require $argv[1].'/includes/agent-brain-v122.php';
      require $argv[1].'/includes/agent-memory-scope-v410.php';
      $db=new PDO('sqlite:'.$argv[2]);
      $db->exec("ALTER TABLE agent_chat_archive ADD COLUMN source_message_id INTEGER;
        ALTER TABLE agent_chat_archive ADD COLUMN role TEXT;
        ALTER TABLE agent_chat_archive ADD COLUMN input_mode TEXT;
        ALTER TABLE agent_chat_archive ADD COLUMN message_text TEXT;
        ALTER TABLE agent_chat_archive ADD COLUMN archived_at TEXT;
        CREATE UNIQUE INDEX fixture_archive_source ON agent_chat_archive(user_id,source_message_id);
        ALTER TABLE team_user_presence ADD COLUMN presence_mode TEXT DEFAULT 'online';
        ALTER TABLE team_user_presence ADD COLUMN social_chat_enabled INTEGER DEFAULT 1;
        ALTER TABLE team_user_presence ADD COLUMN sound_enabled INTEGER DEFAULT 1;
        ALTER TABLE team_user_presence ADD COLUMN agent_voice_enabled INTEGER DEFAULT 1;
        ALTER TABLE team_user_presence ADD COLUMN auto_greet_enabled INTEGER DEFAULT 0;
        INSERT INTO team_user_presence(user_id,presence_mode,social_chat_enabled,sound_enabled,agent_voice_enabled,auto_greet_enabled)
        VALUES (1,'online',1,1,1,0)");
      $policy=['enabled'=>true,'owner_user_id'=>1,'agent_id'=>7,'conversation_id'=>8,'revision'=>str_repeat('a',32)];
      $hash=vp3_agent_memory_scope_hash_v410(7,agent_brain_v122_memory_hash('initiative_policy','owner-opt-in'));
      $db->prepare("INSERT INTO agent_memory_items
        (user_id,user_agent_id,subject,memory_text,memory_hash,memory_type,is_active,metadata_json,last_seen_at)
        VALUES (1,7,'owner-opt-in','Fixture policy',?,'initiative_policy',1,?,CURRENT_TIMESTAMP)")
        ->execute([$hash,json_encode($policy,JSON_THROW_ON_ERROR)]);
    `,root,join(temp,'data.sqlite')]);
    // A real policy enables the Brain archive during Chat bootstrap and Send.
    // Translate its three MySQL upserts on the disposable copy, retaining
    // the unique source and memory constraints and returning the written ID.
    for(const [file,count] of [['agent-brain-v82.php',2],['agent-brain-v122.php',1]]){
      const path=join(root,'includes',file),source=readFileSync(path,'utf8');
      let converted=0;
      const sql=source.replace(/'INSERT INTO (agent_chat_archive|agent_memory_items)\b[^']*?ON DUPLICATE KEY UPDATE[^']*'/g,query=>{
        converted++;
        return query.slice(0,-1).replaceAll('NOW()','CURRENT_TIMESTAMP')
          .replace('ON DUPLICATE KEY UPDATE','ON CONFLICT DO UPDATE SET')
          .replace('id=LAST_INSERT_ID(id),','').replaceAll('GREATEST(','MAX(')
          .replace(/VALUES\(([a-z_]+)\)/g,'excluded.$1')+" RETURNING id'";
      });
      assert.equal(converted,count,file);
      writeFileSync(path,sql.replaceAll('$pdo->lastInsertId()','$stmt->fetchColumn()'));
    }
    // Check the same table and index names against the SQLite catalogue.
    edit('includes/agent-memory-scope-v410.php',
      "'SELECT 1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name=? AND index_name=? LIMIT 1'",
      `"SELECT 1 FROM sqlite_master WHERE type='index' AND tbl_name=? AND name=? LIMIT 1"`);
    const presentation='api/cognitive-presentation-v510.php';
    edit(presentation,'$pdo=db();',"$pdo=db(); if($pdo)$pdo->sqliteCreateFunction('UTC_TIMESTAMP',static fn()=>gmdate('Y-m-d H:i:s'));");
    edit('includes/cognitive-presentation-v510.php','DATE_SUB(UTC_TIMESTAMP(),INTERVAL 5 MINUTE)',"datetime('now','-5 minutes')");
    edit(presentation,'    http_response_code($status);',`
      global $action,$e;
      if($status>=400){
        $code=$payload['error']??'';
        $where=($e??null) instanceof Throwable?basename($e->getFile()).':'.$e->getLine():'';
        file_put_contents(dirname(STONEFELLOW_ROOT).'/presentation-failure.log',
          json_encode([$status,$action??'',preg_match('/^[a-z_]+$/D',$code)?$code:'',$where]).PHP_EOL,FILE_APPEND);
      }
      http_response_code($status);`);
    const runtime='includes/agent-chat-runtime-v2160.php';
    edit('api/chat-v236.php',"$brainAllowed=personal_capability_has_v242(",
      "$pdo->sqliteCreateFunction('NOW',static fn()=>gmdate('Y-m-d H:i:s')); $brainAllowed=personal_capability_has_v242(");
    const calendarStart='$horizonDays=max(1,min(VP3_CALENDAR_SCHEDULE_AWARENESS_MAX_HORIZON_DAYS_V1330,$horizonDays));';
    edit('includes/calendar-schedule-awareness-v1330.php',calendarStart,
      "if(isset($_GET['stallCalendar'])&&$includeHomeServer){"+
      "if(session_status()===PHP_SESSION_ACTIVE||db()->inTransaction())throw new LogicException('Calendar under lock'); "+
      gate('calendar')+"}"+calendarStart);
    const route="$out=$model?$model($prompt):ai_generate_chat_response($prompt,[],[],$user,'main_ai',['surface'=>'tool_json','protocol'=>'vp3.capability-plan.v1']);";
    edit('includes/agent-capability-chat-v1.php',route,
      "if(session_status()===PHP_SESSION_ACTIVE||db()->inTransaction())throw new LogicException('Router under lock'); "+
      "if(isset($_GET['stallRoute'])){"+gate('route')+"}"+
      "$out=['ok'=>true,'answer'=>json_encode(['operation'=>'continue','ids'=>[]])];");
    const plan="$runtimePlan=vp3_agent_runtime_plan_v420($pdo,$user,$activeAgentId,'chat',$serviceContext);";
    edit(runtime,plan,plan+" $runtimePlan['try_homeserver']=false; $runtimePlan['route']='vp3_cloud'; $runtimePlan['cloud']['ready']=true;");
    edit(runtime,'$result=knowledge_retrieval_v162_generate_answer($query,',
      "if(session_status()===PHP_SESSION_ACTIVE||db()->inTransaction())throw new LogicException('Model under lock'); "+
      "return ['answer'=>'Offline acknowledgment 817','context'=>[]]; $result=knowledge_retrieval_v162_generate_answer($query,");
  }
  const sessionCases=[
    ['agent-activity-hub-v1','GET','',true],['agent-coordination-rules-v1','GET','',true],
    ['specialist-management-v1','GET','',true],['homeserver-status','GET','',true],
    ['specialist-management-v1','GET','save',false],
    ['agent-discovery-v1','GET','read',true],['agent-discovery-v1','GET','save',false],
    ['agent-page-engagement-v1','GET','state',true],['agent-page-engagement-v1','POST','pulse',true],
    ['agent-discovery-v1','POST','read',true],['agent-discovery-v1','POST','save',false],
    ['agent-page-engagement-v1','GET','pulse',false],['agent-page-engagement-v1','POST','state',false],
    ['specialist-management-v1','POST','save',false],['agent-coordination-rules-v1','POST','save',false],
    ['phone-test-mode-v1','POST','arm',false],['phone-test-mode-v1','POST','cancel',false],
    ['agent-task-controls-v1','POST','attention_execute',true],['agent-task-controls-v1','POST','save',false],
    ...['chat','chat-v236'].flatMap(name=>[['GET','load',false],['POST','load',true],['POST','send',false],
      ['POST','load',true,'form'],['POST','send',false,'form']].map(row=>[name,...row]))
  ];
  for(const [name] of sessionCases){
    const dest=join(root,'api',name+'.php');
    if(!existsSync(dest))cpSync(join(repo,'api',name+'.php'),dest);
  }
  // Delay only the user lookup, before authorization is handed to the API.
  edit('api/agent-task-controls-v1.php','    echo json_encode(vp3_task_controls_execute_v1(',
    `    if(isset($_GET['stallAttention'])){
       if(session_status()===PHP_SESSION_ACTIVE)throw new RuntimeException('Attention retained the session');
       ${gate('attention')} echo 'released';exit;
    }
    echo json_encode(vp3_task_controls_execute_v1(`);
  edit('includes/auth.php',"$pdo = db();",`
    if(isset($_GET['slowAccount'])){${gate('slowAccount')}}
    if(isset($_GET['switchedAccount'])){${gate('switchedAccount')}}
    $pdo = isset($_GET['storageOffline']) ? null : db();`);
  writeFileSync(join(root,'change-binding.php'),`<?php session_start(); $_SESSION['csrf_token']='changed'; session_write_close();`);
  // Even feature loading must not serialize simultaneous signed-in navigations.
  edit('includes/bootstrap.php', "require_once __DIR__.'/homeserver-vp3.php';", `
    // In the temporary site only, inspect the session at the exact feature-load boundary.
    if(isset($_SERVER['HTTP_X_FIXTURE_SESSION_PROBE'])){
        exit(empty($_SESSION['user_id'])?'anonymous':(session_status()===PHP_SESSION_ACTIVE?'held':'released'));
    }
    if(defined('STONEFELLOW_ROOT') && !empty($_SESSION['user_id']) &&
        ($_SERVER['REQUEST_METHOD']??'')==='GET' &&
        in_array(basename($_SERVER['SCRIPT_FILENAME']),['chat.php','upgrade.php','cognitive-presentation-v510.php'],true) &&
        session_status()===PHP_SESSION_ACTIVE)throw new RuntimeException('Lock held across feature loading');
    require_once __DIR__.'/homeserver-vp3.php';`);
  // The SQLite site has no job engine. Phase 2 uses the persisted policy
  // and the production principal, Chat and agent authorization checks.
  edit('includes/agent-initiative-runtime-v1.php','if(!agent_brain_schema_ready()||!agent_job_engine_schema_ready_v1900($pdo)){',
    phase2?'if(!agent_brain_schema_ready()){':`return ['user'=>$live,'policy'=>['enabled'=>true,'conversation_id'=>8,'revision'=>str_repeat('a',32)]];
     if(!agent_brain_schema_ready()||!agent_job_engine_schema_ready_v1900($pdo)){`);
  edit('api/agent-voice-v117.php','[$apiKey, $credentialState] = ai_elevenlabs_credential();',
    "[$apiKey, $credentialState] = ['fixture-only', 'ready'];");
  // Pause only the fake provider. A second PHP process must be able to
  // use the same session while the real warm controller waits.
  edit('includes/chat-settings-v237.php','if(!chat_settings_agent_voice_allowed_v237($user))return false;',
    'return true;');
  edit('api/agent-voice-v117.php','$verification = stonefellow_voice_v244_verify($apiKey, $voiceId);',
    `if(session_status()===PHP_SESSION_ACTIVE)throw new RuntimeException('Voice held the session');
     if(isset($_SERVER['HTTP_X_FIXTURE_STALL_VOICE'])){
       if($agentId===7){${gate('voice')}}else{${gate('revokedVoice')}}
     }else{file_put_contents(dirname(STONEFELLOW_ROOT).'/background-warm.log',"warm\n",FILE_APPEND);}
     $verification=['ready'=>true,'verified'=>true,'status'=>200];`);
  edit('api/agent-voice-v117.php',"$ticketSource=(string)($ticket['voice_source']??'elevenlabs');",
    "if(session_status()===PHP_SESSION_ACTIVE)throw new RuntimeException('Stream held the session'); http_response_code(204);exit;");
  edit('includes/bootstrap.php','agent_task_outcome_v314_boot();',
    "if(basename($_SERVER['SCRIPT_FILENAME'])==='agent-voice-v117.php')throw new RuntimeException('Voice ran unrelated task maintenance'); agent_task_outcome_v314_boot();");
  const queue='includes/agent-initiative-wake-v1.php';
  edit(queue,'$php=vp3_github_cron_php_v1(PHP_VERSION,PHP_BINDIR);',
    `$php=['detected'=>true,'path'=>PHP_BINARY];`);
  edit(queue,'$result=vp3_initiative_pump_v1(',
    `if(PHP_SAPI!=='cli'||session_status()===PHP_SESSION_ACTIVE)throw new RuntimeException('Worker boundary lost');
      ${gate('tick')} $result=['ok'=>true,'reason'=>'no_work']; if(false)$result=vp3_initiative_pump_v1(`);
  for(const path of ['api/phone-test-mode-v1.php','api/agent-reminders-v1.php']){
    const entry=path.endsWith('phone-test-mode-v1.php')?'tab':'claim';
    edit(path,"require dirname(__DIR__).'/includes/bootstrap.php';",
      `require dirname(__DIR__).'/includes/bootstrap.php';
       if(session_status()===PHP_SESSION_ACTIVE)throw new RuntimeException('Poll retained session');
       ${gate(entry)}`);
  }
  // The Phone POST used to run unrelated housekeeping during bootstrap while
  // still holding the session. Stall that stage on a separate PHP worker.
  const phonePath='api/phone-workspace-v1.php';
  cpSync(join(repo,phonePath),join(root,phonePath));
  edit('includes/bootstrap.php',"agent_runtime_v125_boot();",`
    if(basename($_SERVER['SCRIPT_FILENAME'])==='phone-workspace-v1.php' && isset($_GET['stallPhone'])){
      if(!$vp3SnapshotRead||session_status()===PHP_SESSION_ACTIVE)throw new RuntimeException('Phone retained session');
      ${gate('operator')}
    }
    agent_runtime_v125_boot();`);
  edit('upgrade.php','$complete=vp3_upgrade_complete();',gate('schema')+'$complete=vp3_upgrade_complete();');
  cpSync(join(repo,'api/agent-eyes.php'),join(root,'api/agent-eyes.php'));
  for(const [file,name] of [['studio-participants','profiles'],['chat-email-v1','emailStatus'],['agent-eyes','eyes']]){
    const boot=file==='studio-participants'?"require_once dirname(__DIR__) . '/includes/bootstrap.php';":"require_once dirname(__DIR__).'/includes/bootstrap.php';";
    edit('api/'+file+'.php',boot,boot+`
      if(isset($_GET['stallRead'])){
        if(session_status()===PHP_SESSION_ACTIVE||!request_performance_snapshot_v1())throw new RuntimeException('Read retained session');
        ${gate(name)} echo 'released';exit;
      }`);
  }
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
  // Track PHP entry and exit on the disposable workers. Record filenames
  // only, so failures show the active request without dumping private input.
  const fileProbe=join(temp,'browser-probe.php');
  if(phase2)writeFileSync(fileProbe,`<?php
    $route8=basename($_SERVER['SCRIPT_FILENAME']);
    file_put_contents(__DIR__.'/browser-probe.log','start '.$route8.PHP_EOL,FILE_APPEND);
    register_shutdown_function(static function()use($route8){
      file_put_contents(__DIR__.'/browser-probe.log','end '.$route8.PHP_EOL,FILE_APPEND);
      $last=error_get_last();
      if($last&&in_array($last['type'],[E_ERROR,E_PARSE,E_COMPILE_ERROR,E_CORE_ERROR],true)){
        preg_match('/no such (?:column|table|function): [a-z0-9_.]+|syntax error|database is locked|undefined function [a-z0-9_]+/i',$last['message'],$match);
        file_put_contents(__DIR__.'/browser-fatal.log',$route8.' '.basename($last['file']).':'.$last['line'].' '.($match[0]??'').PHP_EOL,FILE_APPEND);
      }
    });`);
  for(let i=0;i<4;i++){
    const port=await localPort();
    servers.push(spawn(php,['-d','session.save_path='+sessions,'-d','display_errors=0',...(phase2?['-d','auto_prepend_file='+fileProbe]:[]),'-S','127.0.0.1:'+port,'-t',root],{stdio:process.env.VP3_TEST_VERBOSE?'inherit':'ignore'}));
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
  assert.equal((await tick(1,{policy_revision:'b'.repeat(32)})).status,409);
  const phonePost=(params,csrf,action='operator_signal_claim')=>request(0,phonePath+params,{method:'POST',
    headers:{...headers,'Content-Type':'application/json'},body:JSON.stringify({action,agent_id:7,conversation_id:8,csrf_token:csrf})});
  const stalled=phonePost('?stallPhone=1','bad-csrf');
  await started('operator');
  const parallel=async(worker,path)=>{
    const before=Date.now(),r=await request(worker,path,nav()),body=await r.text();
    console.log('Phone blocked · '+path.split('?')[0]+' '+r.status+' · '+(Date.now()-before)+' ms');
    assert.equal(r.status,200);assert.match(r.headers.get('server-timing'),/vp3_held;dur=/);
    return body;
  };
  const duringPhone=async()=>{
    const [chat,admin,ddd]=await Promise.all([parallel(1,'chat.php'),parallel(2,'admin/process-debug-v1.php'),parallel(3,diagnostics)]);
    assert.match(chat,/id="chatThread"/);assert.match(admin,/class="active"[^>]*process-debug-v1.php/);
    assert.equal(JSON.parse(ddd).diagnostics.conversation_id,8);
  };
  await duringPhone();
  const replay=Number(process.env.VP3_PHONE_REPLAY_MS||0);
  if(replay){await wait(replay);await duringPhone();}
  release('operator');
  const invalid=await stalled;
  assert.equal(invalid.status,403);assert.equal((await invalid.json()).error,'csrf_failed');
  assert.equal(invalid.headers.get('x-vp3-operation'),'operator_signal_claim');
  const proc=(await (await request(1,diagnostics)).json()).diagnostics.processes;
  const phoneRow=proc.rows.find(row=>row.trace===invalid.headers.get('x-vp3-process'));
  assert.equal(phoneRow.action,'operator_signal_claim');assert.equal(phoneRow.status,403);
  assert.ok(phoneRow.held<phoneRow.setup);assert.equal(phoneRow.marks.maintenance_begin,undefined);
  assert.ok(!JSON.stringify(proc).includes('bad-csrf'));
  assert.equal((await phonePost('','invalid','PRIVATE_BRIEF')).headers.get('x-vp3-operation'),null);
  const slowAccount=request(0,diagnostics+'&slowAccount=1');
  await started('slowAccount');
  assert.equal((await request(1,diagnostics,{signal:AbortSignal.timeout(5000)})).status,200);
  release('slowAccount');assert.equal((await slowAccount).status,200);
  const offline=await request(1,diagnostics+'&storageOffline=1');
  assert.equal(offline.status,503);assert.equal(offline.headers.get('retry-after'),'3');
  assert.equal((await request(1,diagnostics)).status,200);
  console.log('PASS slow authentication does not block a parallel poll and storage failure preserves the session');
  const task=request(0,'api/agent-task-controls-v1.php?stallAttention=1',{method:'POST',headers:{...headers,'Content-Type':'application/json'},
    body:JSON.stringify({owner_key:'1',agent_id:7,conversation_id:8,action:'attention_execute',csrf_token:owner.csrf})});
  await started('attention');
  try{
    const start=Date.now();
    const [messages,info]=await Promise.all([
      request(1,'api/chat-v236.php?agent=7',{method:'POST',headers:{...headers,'Content-Type':'application/json'},
        body:JSON.stringify({conversation_id:8,action:'messages_after',after_id:102,csrf_token:owner.csrf}),signal:AbortSignal.timeout(5000)}),
      request(2,diagnostics,{signal:AbortSignal.timeout(5000)})]);
    assert.equal(messages.status,200);assert.ok((await messages.json()).messages.some(row=>Number(row.id)===103));
    assert.equal(info.status,200);assert.equal((await info.json()).diagnostics.conversation_id,8);
    console.log('PASS Chat sync and DDD during a stalled attention action · '+(Date.now()-start)+' ms');
  }finally{release('attention');}
  assert.equal(await (await task).text(),'released');
  const eyes=request(0,'api/agent-eyes.php?stallRead=1',{method:'POST',headers:{...headers,'Content-Type':'application/json'},
    body:JSON.stringify({csrf_token:owner.csrf})});
  await started('eyes');
  const overview=(await (await request(1,diagnostics+'&parts=overview',{signal:AbortSignal.timeout(5000)})).json()).diagnostics;
  assert.equal(overview.remaining,'extras');assert.ok(overview.initiative&&overview.engagement&&overview.processes);
  assert.ok(!('gmail' in overview));
  const extra=(await (await request(2,diagnostics+'&parts=extras')).json()).diagnostics;
  assert.equal(extra.revision,'a'.repeat(32));assert.ok(extra.gmail&&extra.learning&&extra.marketing);
  assert.ok(!('initiative' in extra));
  assert.equal((await request(3,diagnostics+'&parts=invalid')).status,422);
  release('eyes');assert.equal(await (await eyes).text(),'released');
  console.log('PASS independent scoped overview and optional diagnostics while camera work is blocked');
  const profiles=request(0,'api/studio-participants.php?stallRead=1&action=profiles');
  const emailStatus=request(1,'api/chat-email-v1.php?stallRead=1',{method:'POST',headers:{...headers,'Content-Type':'application/json'},
    body:JSON.stringify({action:'specialist_status',csrf_token:owner.csrf})});
  await Promise.all(['profiles','emailStatus'].map(started));
  assert.equal((await request(2,diagnostics,{signal:AbortSignal.timeout(5000)})).status,200);
  release('profiles');release('emailStatus');
  for(const response of await Promise.all([profiles,emailStatus]))assert.equal(await response.text(),'released');
  console.log('PASS slow participant and Gmail status reads do not serialize DDD');
  const accepted=await tick(0);
  assert.equal(accepted.status,202);
  assert.equal((await accepted.json()).reason,'queued');
  await started('tick');
  const stallStart=performance.now();
  const polls=['tab','claim'].map((action,index)=>request(index,'api/'+(index?'agent-reminders':'phone-test-mode')+'-v1.php',
    {method:'POST',headers:{...headers,'Content-Type':'application/json'},body:JSON.stringify({action,csrf_token:owner.csrf})}));
  await Promise.all(['tab','claim'].map(started));
  assert.match(await (await request(3,'chat.php',nav())).text(),/id="chatThread"/);
  release('tab');release('claim');await Promise.all(polls);
  for(const [name,method,action,released,encoding] of sessionCases){
    const form=encoding==='form';
    const uri='api/'+name+'.php'+(method==='GET'&&action?'?action='+action:'');
    const body=method==='GET'?undefined:form?new URLSearchParams({action}):JSON.stringify({action});
    const probe=await request(1,uri,{method,body,headers:{...headers,'X-Fixture-Session-Probe':'1',
      'Content-Type':form?'application/x-www-form-urlencoded':'application/json'}});
    assert.equal(await probe.text(),released?'released':'held',[uri,method,action,encoding].join(' '));
  }
  console.log('PASS authenticated pre-include session boundaries for '+sessionCases.length+' method/action pairs');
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
  // Check loadEventEnd separately. Saved history can look ready for many
  // seconds while optional styles and scripts are stuck behind background work.
  if(phase2){
    const {contention}=await import('./fixtures/specialist-performance-v8.mjs');
    // This site deliberately has no workflow tables yet. Exercise the fast
    // checkpoint directly even if a fast full report wins the browser race.
    const assessmentRead=await request(1,diagnostics+'&scope=assessment',nav());
    assert.equal(assessmentRead.status,200);
    const {checkpoint}=await assessmentRead.json();
    assert.equal(checkpoint.state,'unavailable');
    assert.equal(checkpoint.assessment_diagnostic.code,'storage_schema');
    assert.equal(checkpoint.run_id,null);
    assert.equal(checkpoint.verified_run_id,null);
    assert.doesNotMatch(JSON.stringify(checkpoint.assessment_diagnostic),/agent_workflow|SELECT|no such table/);
    console.log('PASS OB1 reports a missing workflow schema without an invented run or private SQL');
    const alternate='second'+owner.session;
    cpSync(join(sessions,'sess_'+owner.session),join(sessions,'sess_'+alternate));
    const changed=await request(1,'api/agent-activity-v94.php',{method:'POST',headers:{...headers,'Content-Type':'application/json'},
      body:JSON.stringify({action:'heartbeat',csrf_token:owner.csrf,context:{owner_user_id:2}})});
    assert.equal(changed.status,409);assert.equal((await changed.json()).code,'activity_changed');
    const voiceStall=request(0,'api/agent-voice-v117.php',{method:'POST',headers:{...headers,'X-Fixture-Stall-Voice':'1','Content-Type':'application/json'},
      body:JSON.stringify({action:'warm',agent:7,csrf_token:owner.csrf})});
    await started('voice');
    const failures=join(temp,'presentation-failure.log');
    rmSync(failures,{force:true});
    const began=performance.now();
    try{
      const snapshot=await request(3,endpoint+'?action=state&agent_id=7&conversation_id=8&include_return_digest=0&include_working_attention=0&include_live_context=1&include_initiative_runtime=1',nav());
      assert.equal(snapshot.status,200,'Full Chat state during voice verification');
      assert.ok((await snapshot.json()).state);
      const candidates=await request(1,endpoint,{method:'POST',headers:{...headers,'Content-Type':'application/json'},
        body:JSON.stringify({action:'voice_candidates',agent_id:7,conversation_id:8,working_attention_binding:owner.binding,
          activity_tab:'e'.repeat(32),csrf_token:owner.csrf})});
      assert.equal(candidates.status,200,'Authorized voice candidate check');
      const voiceResult=await candidates.json();
      assert.equal(voiceResult.owner_user_id,1);
      assert.equal(voiceResult.agent_id,7);
      assert.equal(voiceResult.conversation_id,8);
      assert.deepEqual(voiceResult.candidates,[]);
      console.log('PASS full Chat state and authorized voice check during the provider delay');
      await contention({origin:urls[3].slice(0,-1),owner,alternate,request,headers,php,temp,httpOnly});
      assert.ok(!existsSync(failures),'Presentation API failures on foreground pages');
      if(!httpOnly){
        const {autonomousColdStarts}=await import('./fixtures/autonomous-cold-v7.mjs');
        await autonomousColdStarts(urls[3].slice(0,-1),owner.session,read,diagnostics,began,true);
      }else{
        for(const at of [0,60000,125000]){
          await wait(Math.max(0,Math.ceil(at-(performance.now()-began))));
          for(const uri of ['upgrade.php',diagnostics]){
            const t=performance.now();
            const text=await (await read(uri)).text();
            if(uri===diagnostics)assert.equal(JSON.parse(text).diagnostics.conversation_id,8);
            else assert.match(text,/id="upgradeStatus"/);
            const ms=Math.ceil(performance.now()-t);
            console.log('PROBE8',uri===diagnostics?'DDD':'Upgrade',ms);
            assert.ok(ms<2000);
          }
        }
      }
      console.log('VOICE8',Math.floor(performance.now()-began));
      assert.ok(!existsSync(failures),'Presentation API failures on cold starts');
    }catch(error){
      const probe=join(temp,'browser-probe.log');
      if(existsSync(probe))console.log('BROWSER8',readFileSync(probe,'utf8').trim().split('\n').slice(-8));
      throw error;
    }finally{
      release('voice');
      if(existsSync(failures))console.log('PRESENTATION8 issues',[...new Set(readFileSync(failures,'utf8').trim().split('\n'))].slice(-10));
      const warmLog=join(temp,'background-warm.log');
      console.log('WARM8 additional browser checks',existsSync(warmLog)?readFileSync(warmLog,'utf8').trim().split('\n').length:0);
    }
    assert.equal((await voiceStall).status,200);
    rmSync(join(temp,'voice.started'));rmSync(join(temp,'voice.release'));
    // Separate sessions ensure each delayed operation starts with valid
    // credentials and must notice its own concurrent change.
    const calendarSession='calendar'+owner.session;
    cpSync(join(sessions,'sess_'+owner.session),join(sessions,'sess_'+calendarSession));
    for(const [stage,session,flag,message] of [
      ['route',alternate,'stallRoute','Synthetic stale route 818'],
      ['calendar',calendarSession,'stallCalendar','What is on my calendar next week?'],
    ]){
      const alternateBinding=execFileSync(php,['-d','session.save_path='+sessions,'-r',`
        require $argv[1].'/includes/functions.php';
        require $argv[1].'/includes/auth.php';
        require $argv[1].'/includes/agent-catch-up-v1.php';
        session_id($argv[2]);session_start();
        echo vp3_catch_up_page_binding_v1(['id'=>1]);session_write_close();
      `,root,session],{encoding:'utf8'});
      const oldHeaders={...headers,Cookie:'PHPSESSID='+session,'X-VP3-Working-Attention':alternateBinding,'Content-Type':'application/json'};
      const stale=request(0,'api/chat-v236.php?agent=7&'+flag+'=1',{method:'POST',headers:oldHeaders,
        body:JSON.stringify({action:'send',message,conversation_id:8,csrf_token:owner.csrf})});
      await started(stage);
      try{
        const switched=await request(1,'change-binding.php',{headers:oldHeaders,signal:AbortSignal.timeout(2000)});
        assert.equal(switched.status,200);
      }finally{release(stage);}
      assert.equal((await stale).status,403);
      console.log('PASS stale '+stage+' result rejected after a concurrent session change');
    }
  }
  if(!phase2&&process.argv.includes('--phase7')){
    const {autonomousColdStarts}=await import('./fixtures/autonomous-cold-v7.mjs');
    await autonomousColdStarts(urls[3].slice(0,-1),owner.session,read,diagnostics,stallStart);
  }else if(process.env.VP3_REPLAY_BROWSER){
    const {chromium}=await import('playwright');
    const browser=await chromium.launch({executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined});
    try{
      const origin=urls[3].slice(0,-1);
      const context=await browser.newContext({viewport:{width:1280,height:844},serviceWorkers:'block'});
      await context.addCookies([{name:'PHPSESSID',value:owner.session,url:origin,httpOnly:true,sameSite:'Lax'}]);
      const page=await context.newPage(),errors=[];
      page.on('pageerror',e=>errors.push(e.message));
      await page.route('**/*',route=>new URL(route.request().url()).origin===origin?route.continue():route.abort());
      for(let trial=1;trial<=3;trial++){
        await page.goto(origin+'/chat.php',{waitUntil:'commit',timeout:10000});
        await page.waitForFunction(()=>{
          const chat=window.STONEFELLOW_CHAT_CONTINUITY_V87,box=document.querySelector('#chatInput');
          const row=document.querySelector('[data-chat-message-id="103"]');
          const visible=el=>{const r=el?.getBoundingClientRect();return r?.width>0&&r.height>0&&r.bottom>0&&r.top<innerHeight;};
          if(chat?.conversationId?.()!==8||!chat.isReady()||chat.isRestoring()||!visible(row)
            ||!row.textContent.includes('Connected message')||!visible(box)||box.disabled||box.readOnly)return false;
          window.feedReadyAt??=Math.round(performance.now());return true;
        },null,{timeout:6000});
        await page.waitForLoadState('load',{timeout:6500});
        const stats=await page.evaluate(()=>{
          const nav=performance.getEntriesByType('navigation')[0];
          return {ready:window.feedReadyAt,state:document.readyState,load:Math.round(nav.loadEventEnd),
            session:nav.serverTiming.find(t=>t.name==='vp3_session')?.duration};
        });
        assert.equal(stats.state,'complete');
        assert.ok(stats.load>0&&stats.load<stats.ready+5000,'load event starved by background traffic');
        assert.equal((await (await tick(1)).json()).reason,'already_running');
        console.log('PASS repeated navigation while worker held',trial,JSON.stringify(stats));
      }
      assert.deepEqual(errors,[]);
      await context.close();
    }finally{await browser.close();}
    await fetch(urls[3]+'health.txt');
  }
  if(!process.argv.includes('--phase7') && process.env.VP3_REPLAY_SECONDS){
    await wait(Math.min(150,Number(process.env.VP3_REPLAY_SECONDS))*1000);
    assert.match(await (await read('chat.php')).text(),/id="chatThread"/);
    assert.equal((await (await read(diagnostics)).json()).diagnostics.conversation_id,8);
  }
  release('tick');
  const passFile=execFileSync(php,['-r','echo hash("sha256","1|7|8");'],{encoding:'utf8'});
  const status=()=>JSON.parse(readFileSync(join(root,'private/runtime-v125/chat-passes',passFile+'.status'),'utf8'));
  for(let i=0;i<100&&status().state==='running';i++)await wait(50);
  assert.equal(status().state,'no_work');
  const holder=request(0,'hold.php');await started('hold');
  const waiting=request(3,'upgrade.php',nav());await wait(2250);release('hold');
  const prior=await holder,delayed=await waiting;
  assert.equal(delayed.status,200);
  assert.equal(await (await request(1,'fault.php')).text(),'observed');
  const log=readFileSync(join(root,'private/runtime-v125/processes/requests.jsonl'),'utf8');
  const rows=log.trim().split('\n').map(l=>JSON.parse(l));
  const blocked=rows.find(r=>r.trace===delayed.headers.get('x-vp3-process'));
  assert.equal(blocked.prior,prior.headers.get('x-vp3-process'));
  assert.ok(blocked.timing.session>=2000);
  const reviewed=JSON.parse(execFileSync(php,['-r',`
    require $argv[1].'/includes/cloud-process-debug-v1.php';
    require $argv[1].'/includes/agent-specialist-delivery-v5.php';
    $sample=Vp3CloudProcessV1::recent(pageTimingsOnly:true);
    echo json_encode(array_values(vp3_delivery_timings_v5($sample)), JSON_THROW_ON_ERROR);
  `,root],{encoding:'utf8'}));
  const upgrade=reviewed.find(r=>r.page==='upgrade');
  assert.ok(upgrade && upgrade.peak_ms>=blocked.ms);
  assert.equal(Object.values(upgrade.phases).reduce((a,b)=>a+b,0),upgrade.peak_ms);
  assert.equal(upgrade.queue_ms,null);
  assert.equal(upgrade.deployed_revision,null);
  assert.ok(!JSON.stringify(reviewed).includes(blocked.trace));
  console.log('PASS a measured session wait contributes to one private diagnostic without disclosing a trace or inventing a queue delay');
  assert.doesNotMatch(log,/PRIVATE_BRIEF|csrf_token/);
  for(const secret of [owner.csrf,owner.binding,owner.session])assert.ok(!log.includes(secret));
  const admin=await (await request(1,'admin/process-debug-v1.php')).text();
  assert.match(admin,/Overlap · hold\.php/);
  assert.match(admin,/annotation · sample-fault\.php:\d+/);
  assert.match(admin,/image · sample-fault\.php:\d+/);
  assert.ok(!log.includes(temp));
  const report=(await (await request(1,diagnostics)).json()).diagnostics.processes;
  const receipt=report.rows.find(row=>row.trace===blocked.trace);
  assert.equal(receipt.overlap.route,'hold.php');assert.equal(receipt.overlap.trace,blocked.prior);
  assert.ok(receipt.overlap.ms>=250&&receipt.overlap.ms<=blocked.timing.session);
  assert.ok(receipt.overlap.minimum);assert.doesNotMatch(JSON.stringify(report),/PRIVATE_BRIEF|csrf_token|sample-fault/);
  execFileSync(php,['-r',String.raw`
    $db=new PDO('sqlite:'.$argv[1]);
    $db->exec("CREATE TABLE agent_workflow_runs(id INTEGER,status TEXT,updated_at TEXT,lease_expires_at TEXT,last_error_class TEXT);
      INSERT INTO agent_workflow_runs VALUES
        (1,'failed',datetime('now'),NULL,'assessment_sources_changed'),(2,'failed',datetime('now','-2 days'),NULL,'PRIVATE_BRIEF'),
        (3,'approved',datetime('now'),NULL,''),(4,'executing',datetime('now'),datetime('now','-1 hour'),''),
        (5,'failed',datetime('now'),NULL,'PRIVATE_BRIEF')");
  `,join(temp,'data.sqlite')]);
  const jobs=await (await request(1,'admin/process-debug-v1.php?trace='+blocked.trace)).text();
  assert.match(jobs,/3 retained failures/);assert.match(jobs,/2 failed runs updated in 24h/);
  assert.match(jobs,/1 queued or approved/);assert.match(jobs,/1 expired execution lease</);
  assert.match(jobs,/Source changes or validation · 1/);assert.doesNotMatch(jobs,/PRIVATE_BRIEF/);
  assert.ok(jobs.includes('value="'+blocked.trace+'"'));
  execFileSync(php,['-r',"(new PDO('sqlite:'.$argv[1]))->exec('DROP TABLE agent_workflow_runs');",join(temp,'data.sqlite')]);
  // A ticket must persist across requests, and be consumed exactly once.
  // Stop at the provider boundary in our temporary site without making an external request.
  const voiceEndpoint='api/agent-voice-v117.php';
  const ticket=await request(0,voiceEndpoint,{method:'POST',headers:{...headers,'Content-Type':'application/json'},
    body:JSON.stringify({action:'ticket',agent:7,text:'Fixture voice',csrf_token:owner.csrf})});
  assert.equal(ticket.status,200);
  const stream=voiceEndpoint+new URL((await ticket.json()).stream_url,urls[0]).search;
  const spoken=await request(1,stream);
  assert.equal(spoken.status,204);
  assert.equal((await request(1,stream)).status,404);
  console.log('PASS one-use voice ticket and playback skipped unrelated maintenance');
  const warm=agent=>request(0,'api/agent-voice-v117.php',{method:'POST',headers:{...headers,'X-Fixture-Stall-Voice':'1','Content-Type':'application/json'},
    body:JSON.stringify({action:'warm',agent,csrf_token:owner.csrf})});
  const voice=warm(7);
  await started('voice');
  const concurrent=await request(1,diagnostics,{signal:AbortSignal.timeout(5000)});
  assert.equal(concurrent.status,200);
  release('voice');
  const ready=await voice;assert.equal(ready.status,200);assert.equal((await ready.json()).ready,true);
  console.log('PASS authenticated DDD read completed before the gated voice check returned');
  // A concurrent binding change must fence the delayed API, even if the
  // database still returns the same active user.
  const shadow='vp3testchangedbinding';
  const file=join(sessions,'sess_'+shadow);
  cpSync(join(sessions,'sess_'+owner.session),file);
  const shadowHeaders={headers:{...headers,Cookie:'PHPSESSID='+shadow}};
  const changing=request(0,diagnostics+'&switchedAccount=1',shadowHeaders);
  await started('switchedAccount');
  assert.equal((await request(1,'change-binding.php',{...shadowHeaders,signal:AbortSignal.timeout(5000)})).status,200);
  release('switchedAccount');
  const denied=await changing;
  assert.equal(denied.status,403);assert.equal(denied.headers.get('set-cookie'),null);
  assert.ok(readFileSync(file,'utf8').includes('changed'));
  console.log('PASS a new binding wins during account lookup without a stale session write');
  // Revocation is persisted, even if the same account becomes active later.
  const enabled=value=>execFileSync(php,['-r',`
    (new PDO('sqlite:'.$argv[1]))->exec("UPDATE users SET is_active=".$argv[2]." WHERE id=1");
  `,join(temp,'data.sqlite'),String(value)]);
  const staleVoice=warm(8);
  await started('revokedVoice');
  enabled(0);
  release('revokedVoice');
  assert.equal((await staleVoice).status,419);
  enabled(1);
  assert.equal((await request(1,diagnostics)).status,403);
  assert.notEqual((await request(1,'upgrade.php',nav())).status,200);
  console.log('PASS session overlap attribution, access fences, duplicate prevention, release, read-only Upgrade and scoped DDD');
}finally{
  for(const s of servers)s.kill();
  const fatal=join(temp,'browser-fatal.log');
  if(existsSync(fatal))console.log('PHP8',Array.from(new Set(readFileSync(fatal,'utf8').trim().split('\n'))).slice(-6));
  rmSync(temp,{recursive:true,force:true});
}
