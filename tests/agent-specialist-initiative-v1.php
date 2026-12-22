<?php
declare(strict_types=1);

require __DIR__.'/fixtures/initiative-scope-ready-v1.php';
require_once dirname(__DIR__).'/includes/subscription-entitlements-v340.php';
require_once dirname(__DIR__).'/includes/agent-media-stoneward-v1.php';
function subscription_schema_ready(?PDO $pdo=null):bool{return table_exists('subscription_packages');}
function subscription_is_internal_admin(?array $user=null):bool{return ($user['role']??'')==='admin';}
function subscription_current_for_user_id(int $owner,?PDO $pdo=null,bool $lock=false):?array{
    $q=($pdo??db())->prepare("SELECT s.*,p.name package_name FROM user_subscriptions s JOIN subscription_packages p ON p.id=s.package_id WHERE user_id=? AND status='active' AND starts_at<=CURRENT_TIMESTAMP AND (ends_at IS NULL OR ends_at>CURRENT_TIMESTAMP) ORDER BY s.id DESC LIMIT 1");$q->execute([$owner]);return $q->fetch()?:null;
}
function subscription_current(?array $user=null):?array{return $user?subscription_current_for_user_id((int)$user['id']):null;}
function subscription_entitlement_row(int $package,string $key):?array{$q=db()->prepare('SELECT is_enabled,limit_value,metadata_json FROM package_entitlements WHERE package_id=? AND capability_key=?');$q->execute([$package,$key]);return $q->fetch()?:null;}
function si_edit(string $id,array $changes):void{$state=vp3_specialist_management_state_v1(db(),$GLOBALS['one']);vp3_specialist_management_update_v1(db(),$GLOBALS['one'],$id,$state['revision'],$changes);}
if(!table_exists('settings'))$pdo->exec('CREATE TABLE settings(setting_key TEXT PRIMARY KEY,setting_value TEXT)');
$pdo->exec('CREATE TABLE subscription_packages(id INTEGER PRIMARY KEY,name TEXT)');
$pdo->exec("INSERT INTO subscription_packages VALUES(1,'Initiative fixture')");
$pdo->exec('CREATE TABLE package_entitlements(package_id INTEGER,capability_key TEXT,is_enabled INTEGER,limit_value INTEGER,metadata_json TEXT,PRIMARY KEY(package_id,capability_key))');
$pdo->exec('CREATE TABLE user_subscriptions(id INTEGER PRIMARY KEY,user_id INTEGER,package_id INTEGER,status TEXT,starts_at TEXT,ends_at TEXT)');
$pdo->exec("INSERT INTO user_subscriptions VALUES(1,1,1,'active','2020-01-01',NULL),(2,2,1,'active','2020-01-01',NULL)");
$pdo->exec('CREATE TABLE user_entitlement_grants(id INTEGER PRIMARY KEY,user_id INTEGER,capability_key TEXT,is_enabled INTEGER,limit_value INTEGER,status TEXT,starts_at TEXT,ends_at TEXT)');
$keys=['main_ai.access'=>true,'specialists.extra_slots'=>true,'profile_agent.access'=>true,'transcription.access'=>true];
foreach(vp3_specialist_catalog_v1() as $definition)if($definition['capability_key']!==null)$keys[$definition['capability_key']]=true;
foreach(array_keys($keys) as $key)$pdo->prepare('INSERT INTO package_entitlements VALUES(1,?,1,?,NULL)')->execute([$key,$key==='specialists.extra_slots'?30:null]);
$GLOBALS['profileSpecialistCapabilities']['profile_agent.access']=true;
vp3_specialist_management_ensure_schema_v1($pdo);
$binding=vp3_initiative_policy_v1($one,17);
$cases=[
    'tasks'=>['tool'=>'tasks.read'],
    'planning'=>['tool'=>'calendar.read'],
    'research'=>['tool'=>'topic.research'],
    'brainstorm'=>['tool'=>'brainstorm.explore'],
    'curiosity'=>['tool'=>'curiosity.analyze'],
    'profile'=>['tool'=>'work.prepare_private','primary'=>'specialist:profile:conversation:1'],
    'media'=>['tool'=>'playlist.prepare'],
    'coding'=>['tool'=>'canvas.prepare'],
    'app-suggestions'=>['opportunity_lane'=>'app_suggestions'],
    'canvas'=>['tool'=>'coordination.review','coordination_route'=>['specialist'=>'canvas']],
    'mission'=>['tool'=>'missions.prepare'],
    'marketing'=>['tool'=>'work.prepare_private','primary'=>'specialist:marketing:product-plan:1'],
    'commerce'=>['tool'=>'products.content.prepare'],
    'gmail'=>['tool'=>'gmail.prepare_reply'],
    'transcripts'=>['tool'=>'transcripts.read'],
    'connected-sites'=>['tool'=>'connected-sites.scan'],
    'eyes'=>['tool'=>'chat.check_in','primary'=>'eyes-visit:123e4567-e89b-42d3-a456-426614174000'],
    'location'=>['tool'=>'coordination.review','coordination_route'=>['specialist'=>'location']],
    'operator'=>['tool'=>'coordination.review','coordination_route'=>['specialist'=>'operator']],
];
foreach($cases as $id=>$goal){
    scope_check(vp3_initiative_goal_specialist_v1($goal)===$id,$id.' assignment resolves its canonical executor identity');
    si_edit($id,['enabled'=>false]);
    $before=(int)$pdo->query('SELECT COUNT(*) FROM agent_workflow_runs')->fetchColumn();
    $payload=['binding'=>$binding,'sources'=>[]]+$goal;
    $queued=vp3_initiative_enqueue_v1($pdo,$one,$id==='app-suggestions'?'initiative.plan':'initiative.prepare',$payload,hash('sha256','denied-'.$id));
    scope_check(!$queued&&(int)$pdo->query('SELECT COUNT(*) FROM agent_workflow_runs')->fetchColumn()===$before,
        $id.' is rejected by the actual Initiative enqueue adapter without creating a workflow');
    si_edit($id,['enabled'=>true,'activity_mode'=>'proactive']);
}
scope_check(vp3_initiative_goal_specialist_v1(['tool'=>'connected-sites.scan','connected_site_target'=>['provider'=>'stoneward']])==='media',
    'Stoneward listening analysis belongs to Media rather than a Connected Sites slot');
si_edit('media',['enabled'=>false]);$network=0;
try{vp3_stoneward_media_scan_v1($pdo,$one,new DateTimeImmutable('now',new DateTimeZone('UTC')),[],static function()use(&$network):array{$network++;return [];});
    throw new RuntimeException('Expected disabled Media denial');}
catch(Vp3SpecialistUnavailableV1){scope_check($network===0,'disabled Media stops the actual Stoneward scanner before any source request');}
si_edit('media',['enabled'=>true,'activity_mode'=>'proactive']);
scope_check(vp3_initiative_goal_specialist_v1(['tool'=>'chat.check_in','primary'=>'curiosity-finding:'.str_repeat('a',32)])==='curiosity',
    'a generic check-in cannot bypass Curiosity activation for its saved finding');
scope_check(vp3_initiative_goal_specialist_v1(['tool'=>'work.prepare_private','primary'=>'specialist:gmail:'.str_repeat('a',64)])==='gmail',
    'private-preparation delegation cannot hide the Gmail source behind the coordinator');

// A real queued task report must be fenced before reading sources or invoking a model.
$goal=['binding'=>$binding,'sources'=>['task:1002'=>str_repeat('a',64)],'tool'=>'tasks.read','primary'=>'task:1002',
    'focus'=>'Review the current task.','report'=>true];
$run=null;
scope_check(vp3_initiative_enqueue_v1($pdo,$one,'initiative.prepare',$goal,hash('sha256','managed-task'),$run)&&is_int($run),
    'an allowed native Initiative task admission persists a real queued workflow');
$saved=$pdo->query('SELECT goal FROM agent_workflow_runs WHERE id='.$run)->fetchColumn();
scope_check(isset(json_decode($saved,true)['_specialist_management']['entitlement_revision']),
    'the persisted assignment contains user, admin and package policy fences');
si_edit('tasks',['enabled'=>false]);si_edit('tasks',['enabled'=>true]);$modelCalls=0;
$result=vp3_initiative_execute_v1($pdo,$one,scope_claim($one,$run),static function()use(&$modelCalls):string{$modelCalls++;return '{"draft":"Should not run"}';});
scope_check(!$result['ok']&&$result['reason']==='specialist_unavailable'&&$modelCalls===0,
    'the native Initiative worker rejects a pre-disable task after re-enable before source reads or model transport');
si_edit('brainstorm',['activity_mode'=>'on_request']);
scope_check(!vp3_initiative_enqueue_v1($pdo,$one,'initiative.prepare',['binding'=>$binding,'sources'=>[],'tool'=>'brainstorm.explore'],hash('sha256','on-request-auto')),
    'on-request Brainstorm prevents autonomous enqueue without changing its active selection');

// Duplicate detection reads semantic work, while the persisted management
// fence still governs whether an existing assignment is allowed to execute.
$eyesRef='eyes-visit:123e4567-e89b-42d3-a456-426614174000';
$eyesGoal=['binding'=>$binding,'sources'=>[$eyesRef=>hash('sha256','managed visit')],
    'eyes_visit_ref'=>$eyesRef,'reassessment_slot'=>100];
$eyesOriginal=$eyesGoal;$eyesRun=null;
scope_check(vp3_initiative_enqueue_v1($pdo,$one,'initiative.plan',$eyesGoal,hash('sha256','managed eyes assessment'),$eyesRun),
    'installed Eyes assessment is admitted through the actual shared enqueue adapter');
$eyesJson=$pdo->query('SELECT goal FROM agent_workflow_runs WHERE id='.$eyesRun)->fetchColumn();
$eyesSaved=json_decode($eyesJson,true,16,JSON_THROW_ON_ERROR);
$eyesStamp=$eyesSaved['_specialist_management']??null;
scope_check(is_array($eyesStamp)&&$eyesStamp['id']==='eyes'&&$eyesStamp['entitlement_revision']!==''
    &&vp3_specialist_runtime_assert_v1($pdo,$one,'eyes',true,$eyesStamp,true)['allowed'],
    'queued Eyes assessment retains its installed current authorization fence');
$eyesLater=array_replace($eyesGoal,['reassessment_slot'=>101]);
scope_check(vp3_initiative_brainstorm_pending_v1($pdo,$one,$eyesLater),
    'installed stamped Eyes assessment remains pending in a later reassessment slot');
scope_check(!vp3_initiative_brainstorm_pending_v1($pdo,$one,$eyesLater+['_other_internal_field'=>'different work'])
    &&!vp3_initiative_brainstorm_pending_v1($pdo,$one,array_replace($eyesLater,
        ['sources'=>[$eyesRef=>hash('sha256','changed managed visit')]])),
    'duplicate reader ignores only its named server field and preserves actual source changes');
scope_check($eyesGoal===$eyesOriginal
    &&$pdo->query('SELECT goal FROM agent_workflow_runs WHERE id='.$eyesRun)->fetchColumn()===$eyesJson,
    'duplicate reader preserves the caller payload and complete stored management fence byte for byte');
si_edit('eyes',['enabled'=>false]);si_edit('eyes',['enabled'=>true]);$modelCalls=0;
$result=vp3_initiative_execute_v1($pdo,$one,scope_claim($one,$eyesRun),static function()use(&$modelCalls):string{
    $modelCalls++;return '{"jobs":[]}';
});
scope_check(!$result['ok']&&$result['reason']==='specialist_unavailable'&&$modelCalls===0
    &&$pdo->query('SELECT goal FROM agent_workflow_runs WHERE id='.$eyesRun)->fetchColumn()===$eyesJson,
    'semantic duplicate detection cannot refresh or authorize an Eyes assignment after disable and re-enable');
// One owner, one queue, one frozen catalog. Exercise canonical specialist
// admissions, priority selection, duplicate claims and durable receipts across
// a queue longer than the 25-row page. Model results are controlled fixtures.
require_once dirname(__DIR__).'/includes/agent-initiative-response-v1.php';
scope_check(!vp3_specialist_runtime_access_v1($pdo,$one,'development')['allowed'],
    'an ordinary member cannot use the admin-only specialist');
$pdo->exec("ALTER TABLE users ADD COLUMN role TEXT; UPDATE users SET role='admin' WHERE id=1");
$all=vp3_specialist_catalog_v1();
scope_check(count($all)===28,'test every deployed specialist with OB1');
$batch=[];
$policy=vp3_initiative_policy_v1($one,18);
foreach(['ob1',...array_keys($all)] as $name){
    $hash=hash('sha256','combined-'.$name);
    $goal=['binding'=>$policy,'sources'=>[]];
    if($name!=='ob1'){
        si_edit($name,['enabled'=>true,'activity_mode'=>'proactive']);
        $goal+=['tool'=>'coordination.review','coordination_id'=>$hash,'coordination_route'=>['specialist'=>$name]];
    }
    $kind=$name==='ob1'?'initiative.plan':'initiative.prepare';
    scope_check(vp3_initiative_enqueue_v1($pdo,$one,$kind,$goal,$hash,$next)
        &&!vp3_initiative_enqueue_v1($pdo,$one,$kind,$goal,$hash),'unique admission for '.$name);
    $batch[$next]=$name;
}
$pending=$batch;
while($pending){
    $run=vp3_response_due_v1($pdo,1,18,$policy);
    scope_check(isset($pending[$run])&&!vp3_response_due_v1($pdo,1,17,$binding,$run)
        &&!vp3_response_due_v1($pdo,2,18,$policy,$run),'due selection stays within this Chat and owner');
    $name=$pending[$run];
    $claim=scope_claim($one,$run);
    scope_check(!agent_job_claim_run_v1900($pdo,$one,$run,'cloud','competing-worker')
        &&!vp3_response_due_v1($pdo,1,18,$policy,$run),'one lease for '.$name);
    $work=$name==='ob1'?['effect_state'=>'idle','jobs'=>0]:
        ['effect_state'=>'private_draft_ready','initiative_delivery'=>'private','initiative_message_id'=>0];
    agent_worker_cloud_result_v1910($pdo,$one,$claim,true,'Controlled result',$work);
    $row=agent_workflow_row_v1400($pdo,1,$run);
    $item=vp3_response_timeline_v1($pdo,1,18,180,[$row],time())[0];
    scope_check($item['receipt']&&$item['specialist']===$name&&$item['attempts']===1
        &&$item['state']==='completed'&&($name==='ob1'||$item['delivery']==='private'),
        'verified result and execution identity for '.$name);
    unset($pending[$run]);
}
$ids=implode(',',array_map('intval',array_keys($batch)));
scope_check(count($batch)===29&&!vp3_response_due_v1($pdo,1,18,$policy)
    &&(int)$pdo->query("SELECT COUNT(*) FROM agent_workflow_receipts WHERE run_id IN ($ids)")->fetchColumn()===29,
    'OB1 and all 28 specialists complete with exactly 29 durable receipts and an empty queue');
echo 'SPECIALIST_INITIATIVE_V1=PASS ('.$checks.' cases)'.PHP_EOL;
