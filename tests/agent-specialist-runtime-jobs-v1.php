<?php
declare(strict_types=1);

// Native workflow adapters run against SQLite with fake providers, never live credentials.
$nativeRoot=sys_get_temp_dir().'/vp3-specialist-native-'.bin2hex(random_bytes(8));
mkdir($nativeRoot,0700,true);define('STONEFELLOW_ROOT',$nativeRoot);
register_shutdown_function(static function()use($nativeRoot):void{
    $files=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($nativeRoot,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach($files as $file){if($file->isDir()&&!$file->isLink())rmdir($file->getPathname());else unlink($file->getPathname());}rmdir($nativeRoot);
});
require __DIR__.'/fixtures/initiative-ai-settings-v1.php';
require __DIR__.'/fixtures/image-generation-v1.php';
require_once dirname(__DIR__).'/includes/agent-brain-v82.php';
require_once dirname(__DIR__).'/includes/agent-memory-scope-v410.php';
require_once dirname(__DIR__).'/includes/coding-canvas-jobs-v1.php';
require_once dirname(__DIR__).'/includes/cloud-missions-v1.php';
require_once dirname(__DIR__).'/includes/agent-connection-gmail-thread-analysis-v1.php';
require_once dirname(__DIR__).'/includes/agent-connection-gmail-inbox-v1.php';
require_once dirname(__DIR__).'/includes/subscription-entitlements-v340.php';

function subscription_schema_ready(?PDO $pdo=null):bool{return table_exists('subscription_packages');}
function subscription_is_internal_admin(?array $user=null):bool{return ($user['role']??'')==='admin';}
function subscription_current_for_user_id(int $owner,?PDO $pdo=null,bool $lock=false):?array{
    $q=($pdo??db())->prepare("SELECT s.*,p.name package_name FROM user_subscriptions s JOIN subscription_packages p ON p.id=s.package_id WHERE user_id=? AND status='active' AND starts_at<=CURRENT_TIMESTAMP AND (ends_at IS NULL OR ends_at>CURRENT_TIMESTAMP) ORDER BY s.id DESC LIMIT 1");$q->execute([$owner]);return $q->fetch()?:null;
}
function subscription_current(?array $user=null):?array{return $user?subscription_current_for_user_id((int)$user['id']):null;}
function subscription_entitlement_row(int $package,string $key):?array{$q=db()->prepare('SELECT is_enabled,limit_value,metadata_json FROM package_entitlements WHERE package_id=? AND capability_key=?');$q->execute([$package,$key]);return $q->fetch()?:null;}
function native_check(bool $ok,string $label):void{if(!$ok)throw new RuntimeException($label);$GLOBALS['nativeChecks']=($GLOBALS['nativeChecks']??0)+1;echo 'PASS '.$label.PHP_EOL;}
function native_reject(callable $work,string $label):void{try{$work();}catch(Vp3SpecialistUnavailableV1){native_check(true,$label);return;}throw new RuntimeException('Expected specialist denial: '.$label);}
function native_edit(string $id,array $changes):void{$state=vp3_specialist_management_state_v1(db(),$GLOBALS['nativeUser']);vp3_specialist_management_update_v1(db(),$GLOBALS['nativeUser'],$id,$state['revision'],$changes);}
function native_claim(int $run):array{return agent_job_claim_run_v1900(db(),$GLOBALS['nativeUser'],$run,'cloud',agent_worker_cloud_worker_id_v1910(1),240)??throw new RuntimeException('No native claim');}

$GLOBALS['nativeUser']=$user=['id'=>1,'is_active'=>1];$GLOBALS['initiativeScreenAccess']=true;
$pdo->exec('DELETE FROM agent_workflow_runs');
$pdo->exec('CREATE TABLE settings(setting_key TEXT PRIMARY KEY,setting_value TEXT)');
$pdo->exec('CREATE TABLE subscription_packages(id INTEGER PRIMARY KEY,name TEXT)');
$pdo->exec("INSERT INTO subscription_packages VALUES(1,'Native worker fixture')");
$pdo->exec('CREATE TABLE package_entitlements(package_id INTEGER,capability_key TEXT,is_enabled INTEGER,limit_value INTEGER,metadata_json TEXT,PRIMARY KEY(package_id,capability_key))');
$pdo->exec('CREATE TABLE user_subscriptions(id INTEGER PRIMARY KEY,user_id INTEGER,package_id INTEGER,status TEXT,starts_at TEXT,ends_at TEXT)');
$pdo->exec("INSERT INTO user_subscriptions VALUES(1,1,1,'active','2020-01-01',NULL)");
$pdo->exec('CREATE TABLE user_entitlement_grants(id INTEGER PRIMARY KEY,user_id INTEGER,capability_key TEXT,is_enabled INTEGER,limit_value INTEGER,status TEXT,starts_at TEXT,ends_at TEXT)');
$keys=['main_ai.access'=>true,'specialists.extra_slots'=>true,'profile_agent.access'=>true,'transcription.access'=>true];
foreach(vp3_specialist_catalog_v1() as $definition)if($definition['capability_key']!==null)$keys[$definition['capability_key']]=true;
foreach(array_keys($keys) as $key)$pdo->prepare('INSERT INTO package_entitlements VALUES(1,?,1,?,NULL)')->execute([$key,$key==='specialists.extra_slots'?30:null]);
vp3_specialist_management_ensure_schema_v1($pdo);
$pdo->exec('CREATE TABLE artist_transcript_folders_v177(id INTEGER PRIMARY KEY,created_by_user_id INTEGER,folder_name TEXT,sort_order INTEGER,created_at TEXT DEFAULT CURRENT_TIMESTAMP,updated_at TEXT DEFAULT CURRENT_TIMESTAMP)');
$pdo->exec('CREATE TABLE knowledge_items(id INTEGER PRIMARY KEY,title TEXT,description TEXT,file_name TEXT,file_type TEXT,mime_type TEXT,file_size INTEGER,content_text TEXT,visibility TEXT,is_published INTEGER,created_by_user_id INTEGER,knowledge_scope TEXT,folder_id INTEGER,updated_at TEXT DEFAULT CURRENT_TIMESTAMP)');
$pdo->exec('CREATE TABLE ai_execution_ledger(id INTEGER PRIMARY KEY,user_id INTEGER,created_at TEXT)');
vp3_ai_service_usage_ensure_schema_v1($pdo);vp3_coding_canvas_schema_v1($pdo);
$selected=['provider'=>'openai','model'=>'gpt-coding-fixture-main'];
vp3_ai_service_save_model_v1($pdo,$selected['provider'],$selected['model'],'Fixture',['code_build','code_repair']);
vp3_coding_canvas_model_save_v1($pdo,$user,$selected);
$codingSoul=agent_brain_soul_profile_v1($user,'coding');
agent_brain_soul_update_v1($user,'coding',$codingSoul['revision'],'save',"Keep the owner’s indigo coding preference.\n");
$queueCoding=static fn():array=>vp3_coding_canvas_queue_v1($pdo,$user,7,11,agent_event_uuid_v1920(),'Build a private preparation board');
native_edit('coding',['enabled'=>false]);
native_reject($queueCoding,'disabled Coding is rejected by the actual native admission adapter');
native_edit('coding',['enabled'=>true]);$job=$queueCoding();
native_edit('coding',['enabled'=>false]);native_edit('coding',['enabled'=>true]);
$calls=0;$artifact=['html'=>'<button>Prepare</button>','css'=>'','js'=>''];
$generate=static function(...$args)use(&$calls,$artifact):array{$calls++;return ['title'=>'Board','artifact'=>$artifact];};
$result=vp3_coding_canvas_execute_v1($pdo,$user,native_claim($job['run_id']),$generate);
native_check(!$result['ok']&&$calls===0,'the real Coding worker rejects a pre-disable queued assignment after re-enable before generation');
$job=$queueCoding();
$generate=static function(...$args)use(&$calls,$artifact):array{
    $calls++;$attribution=$args[8];
    native_check($attribution['_specialist_runtime'] instanceof Vp3SpecialistRuntimeV1
        &&str_contains($attribution['_specialist_runtime']->instructions(),'indigo coding'),'native Coding receives the correct sealed private Soul');
    native_check($attribution['before_dispatch']()===true,'native Coding retains its source and lease dispatch callback');
    return ['title'=>'Board','artifact'=>$artifact];
};
$result=vp3_coding_canvas_execute_v1($pdo,$user,native_claim($job['run_id']),$generate);
native_check($result['ok']&&$calls===1,'a fresh authorized native Coding assignment saves a real private Canvas draft');
$saved=$pdo->query('SELECT result_json FROM agent_workflow_receipts ORDER BY id DESC LIMIT 1')->fetchColumn();
native_check(str_contains($saved,'specialist_soul_revision')&&str_contains($saved,'"specialist_key":"coding"')&&!str_contains($saved,'indigo coding'),
    'native Coding completion persists exact Soul metadata without private document contents');
$job=$queueCoding();
$generate=static function(...$args)use($artifact):array{native_edit('coding',['enabled'=>false]);return ['title'=>'Revoked board','artifact'=>$artifact];};
$result=vp3_coding_canvas_execute_v1($pdo,$user,native_claim($job['run_id']),$generate);
native_check(!$result['ok'],'revocation while Coding generates prevents the subsequent private draft commit');

// Legacy native image billing is covered by its own acceptance suite; this test exercises its actual dispatch fence.
$pdo->exec('DROP TABLE ai_execution_ledger');
$principal=['kind'=>'user_agent','owner_user_id'=>1,'agent_id'=>7];
$queueImage=static fn():array=>vp3_image_queue_v1($pdo,$user,$principal,image_fixture_plan_v1(),image_fixture_turn_v1());
native_edit('image-generator',['enabled'=>false]);
native_reject($queueImage,'disabled Images is rejected by actual private Chat image admission');
native_edit('image-generator',['enabled'=>true]);$image=$queueImage();
native_edit('image-generator',['enabled'=>false]);native_edit('image-generator',['enabled'=>true]);
$imageCalls=0;$imageTransport=static function($url,$body,$key)use(&$imageCalls):array{$imageCalls++;return image_fixture_response_v1($body['size'],$body['n']);};
$result=vp3_image_execute_v1($pdo,$user,native_claim($image['job_id']),$imageTransport);
native_check(!$result['ok']&&$result['reason']==='specialist_unavailable'&&$imageCalls===0,'the real image worker rejects stale generation before calling its provider');
$imageSoul=agent_brain_soul_profile_v1($user,'image-generator');
agent_brain_soul_update_v1($user,'image-generator',$imageSoul['revision'],'save',"Use the owner’s private cobalt image style.\n");
$image=$queueImage();
$imageTransport=static function($url,$body,$key)use(&$imageCalls):array{
    $imageCalls++;
    native_check(str_contains($body['prompt'],'private cobalt image style'),'native image provider receives its owning specialist’s private visual preferences');
    return image_fixture_response_v1($body['size'],$body['n']);
};
$result=vp3_image_execute_v1($pdo,$user,native_claim($image['job_id']),$imageTransport);
native_check($result['ok']&&$imageCalls===1,'a fresh Images assignment dispatches once and saves its actual provider output');
$image=$queueImage();$assetCount=(int)$pdo->query('SELECT COUNT(*) FROM user_media_assets')->fetchColumn();
$imageTransport=static function($url,$body,$key):array{native_edit('image-generator',['enabled'=>false]);return image_fixture_response_v1($body['size'],$body['n']);};
$result=vp3_image_execute_v1($pdo,$user,native_claim($image['job_id']),$imageTransport);
native_check(!$result['ok']&&(int)$pdo->query('SELECT COUNT(*) FROM user_media_assets')->fetchColumn()===$assetCount,
    'revocation during image generation prevents saving or presenting a late artifact');
native_edit('image-generator',['enabled'=>true]);
$image=$queueImage();$assetCount=(int)$pdo->query('SELECT COUNT(*) FROM user_media_assets')->fetchColumn();
$imageTransport=static function($url,$body,$key):array{
    $GLOBALS['imageFixtureTransactionObserver']=static function():void{
        unset($GLOBALS['imageFixtureTransactionObserver']);native_edit('image-generator',['enabled'=>false]);
    };
    return image_fixture_response_v1($body['size'],$body['n']);
};
try{$result=vp3_image_execute_v1($pdo,$user,native_claim($image['job_id']),$imageTransport);}
finally{unset($GLOBALS['imageFixtureTransactionObserver']);}
native_check(!$result['ok']&&$result['reason']==='specialist_unavailable'
    &&(int)$pdo->query('SELECT COUNT(*) FROM user_media_assets')->fetchColumn()===$assetCount,
    'revocation after provider verification and file creation is rechecked inside the final image transaction');
native_edit('image-generator',['enabled'=>false]);
$workspace=vp3_image_queue_workspace_v1($pdo,$user,image_fixture_plan_v1(),bin2hex(random_bytes(16)));
native_check($workspace['status']==='queued','manual workspace image creation keeps its existing product authorization when Images specialist is off');
foreach(['workspace','profile_owner_reference','canvas_app','canvas_icon'] as $mode){
    native_check(vp3_image_specialist_v1(['mode'=>$mode])===null,$mode.' remains a native product helper with its own grants');
}
native_check(vp3_image_specialist_v1(['mode'=>'marketing_scene'])==='marketing'
    &&vp3_image_specialist_v1(['mode'=>'marketing_reference'])==='marketing','Marketing image helpers belong to Marketing without demanding an Images specialist slot');

native_edit('gmail',['enabled'=>false]);$networkCalls=0;
$http=static function(...$args)use(&$networkCalls):array{$networkCalls++;throw new RuntimeException('Network must not run');};
native_check(agent_connection_gmail_inbox_run_due_v1($pdo,['owner_user_id'=>1],$http)===null&&$networkCalls===0,
    'disabled Gmail stops the native due inbox scanner before connection tokens or HTTP');
native_reject(fn()=>agent_connection_gmail_thread_analysis_v1($pdo,$user,'unused','abc123','def456',$http,static fn():bool=>true),
    'disabled Gmail stops direct native thread analysis even with an otherwise current claim');
native_check($networkCalls===0,'Gmail execution denials perform no network reads');
native_edit('mission',['enabled'=>false]);
native_reject(fn()=>cloud_mission_prepare_v1($pdo,$user,[]),'disabled Missions is rejected by native Mission admission before workflow creation');
native_edit('mission',['enabled'=>true]);cloud_mission_schema_v1($pdo);
$mission=cloud_mission_prepare_v1($pdo,$user,['objective'=>'Review this private objective','request_id'=>'specialist-mission-fixture','thread_id'=>11,'agent_id'=>7]);
$entries=[];
foreach($mission['tasks'] as $task)$entries[]=['task_id'=>$task['id'],'tools'=>[],'max_calls'=>0,'actions'=>[],'max_actions'=>0,'output'=>'analysis','browser_url'=>''];
cloud_mission_configure_v1($pdo,$user,['mission_id'=>$mission['id'],'request_id'=>agent_event_uuid_v1920(),'expected_revision'=>0,
    'confirmed'=>true,'assignments'=>['max_parallel'=>1,'assignments'=>$entries]]);
$missionRow=cloud_mission_row_v1($pdo,$user,$mission['id']);
agent_workflow_approve_v1400($pdo,$user,(int)$missionRow['run_id']);
native_edit('mission',['enabled'=>false]);native_edit('mission',['enabled'=>true]);$missionCalls=0;
$result=cloud_mission_execute_claim_v1($pdo,$user,native_claim((int)$missionRow['run_id']),static function()use(&$missionCalls):array{$missionCalls++;return ['ok'=>true,'answer'=>'Should not run'];});
native_check(!$result['ok']&&$missionCalls===0,'the actual Mission worker rejects an assignment reviewed before disable and re-enable');

echo 'SPECIALIST_RUNTIME_JOBS_V1=PASS ('.$GLOBALS['nativeChecks'].' cases)'.PHP_EOL;
