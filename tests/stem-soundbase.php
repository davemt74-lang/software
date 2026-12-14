<?php
declare(strict_types=1);
require_once __DIR__.'/../includes/stem-soundbase.php';
require_once __DIR__.'/../includes/music-workspace-resources-v331.php';
require_once __DIR__.'/../includes/stem-soundbase-report.php';
require_once __DIR__.'/../includes/ai-service-policy-v1.php';
require_once __DIR__.'/../includes/ai-service-usage-v1.php';

function check_sound(bool $ok,string $test): void{if(!$ok)throw new RuntimeException($test);}
function sound_denied(callable $test,int $status): void{
    try{$test();}catch(DomainException $e){check_sound($e->getCode()===$status,'Wrong denial '.$e->getMessage());return;}
    throw new RuntimeException('Missing access check '.$status);
}
// Make every account an editor. That alone must never permit disclosure.
function table_exists(string $table): bool{return in_array($table,['tracks','track_projects','track_stems'],true);}
function column_exists(string $table,string $column): bool{return table_exists($table)&&$column==='workspace_id';}
function can_manage_track_production(array $track,array $user): bool{return true;}
function user_has_role(string $role,array $user): bool{return $role==='admin'&&$user['id']===9;}
function subscription_has_entitlement(array $user,string $key): bool{return true;}
function vp3_user_llm_v1_funding(PDO $pdo,array $user): string{return 'own_key';}
function vp3_user_llm_v1_saved_key(PDO $pdo,int $id,string $key): string{return 'test-only';}

$pdo=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$pdo->exec("PRAGMA foreign_keys=ON;
    CREATE TABLE users (id INTEGER PRIMARY KEY, is_active INTEGER);
    INSERT INTO users VALUES(1,1),(2,1),(3,1),(9,1);
    CREATE TABLE artist_workspaces_v181(id INTEGER PRIMARY KEY,artist_user_id INTEGER);
    INSERT INTO artist_workspaces_v181 VALUES(10,1),(20,2);
    CREATE TABLE tracks(id INTEGER PRIMARY KEY,workspace_id INTEGER,owner_user_id INTEGER,producer_user_id INTEGER,title TEXT);
    INSERT INTO tracks VALUES(11,10,1,3,'Private title'),(22,20,2,1,'Foreign'),(33,NULL,1,1,'Unscoped');
    CREATE TABLE track_projects(id INTEGER PRIMARY KEY,track_id INTEGER,workspace_id INTEGER);
    INSERT INTO track_projects VALUES(101,11,10),(102,22,20);
    CREATE TABLE track_stems(id INTEGER PRIMARY KEY,track_id INTEGER,workspace_id INTEGER,project_id INTEGER,
        file_path TEXT,updated_at TEXT,rpp_fx_summary TEXT,is_active INTEGER);
    INSERT INTO track_stems VALUES(111,11,10,101,'Secret filename','now','',1),(222,22,20,102,'Foreign filename','now','',1);
    CREATE TABLE settings(setting_key TEXT PRIMARY KEY,setting_value TEXT);
    CREATE TABLE ai_execution_ledger (id INTEGER PRIMARY KEY AUTOINCREMENT,user_id INTEGER,agent_id INTEGER,
        conversation_id INTEGER,run_id INTEGER,trace_id VARCHAR(120),source VARCHAR(80),provider VARCHAR(80),model VARCHAR(160),
        created_at DATETIME,input_tokens INTEGER,output_tokens INTEGER,total_tokens INTEGER,latency_ms INTEGER,
        estimated_cost_micros BIGINT,cost_rate_source VARCHAR(40),cloud_ledger_id INTEGER,cloud_tokens_charged INTEGER,
        failure_class VARCHAR(80));
    CREATE TABLE ai_token_reservations (id INTEGER PRIMARY KEY,user_id INTEGER)");
vp3_ai_service_usage_ensure_schema_v1($pdo);
check_sound(!stem_soundbase_ready($pdo),'upgrade needed');
stem_soundbase_install($pdo);stem_soundbase_install($pdo);
check_sound(stem_soundbase_ready($pdo),'idempotent upgrade');
$owner=['id'=>1];$other=['id'=>2];$admin=['id'=>9];$calls=0;
$wav=stem_soundbase_header(96000).str_repeat(pack('vv',27001,-30000),24000);
$revision=stem_soundbase_revision($pdo,11,$owner);
$input=['request'=>bin2hex(random_bytes(16)),'version'=>1,'revision'=>$revision,'from_ms'=>3250,
    'variant'=>'B','confirmed'=>true,'track_title'=>'Private title','chat'=>'Private history','agent_id'=>17];
$recipe='center';
$transport=static function($key,$payload)use(&$calls,$wav,&$recipe){
    ++$calls;
    check_sound($key==='test-only'&&$payload['model']==='gpt-6.3-astra'&&$payload['store']===false,'fixed route');
    check_sound(array_keys($payload)===['model','store','max_output_tokens','input','text'],'only the listed API fields');
    $parts=$payload['input'][0]['content'];
    check_sound(count($parts)===2&&count($payload['input'])===1&&$parts[0]===['type'=>'input_audio','audio_url'=>'data:audio/wav;base64,'.base64_encode($wav)],'only selected samples');
    foreach(['Private title','Private history','Secret filename','test-only','agent_id','track_id','from_ms'] as $secret)
        check_sound(!str_contains(json_encode($payload),$secret),'exposed '.$secret);
    $analysis=['family'=>'vocal','energy'=>'medium','concern'=>'balance','recipe'=>$recipe,'assessment'=>'Private assessment of the lead.'];
    return [200,['status'=>'completed','usage'=>['input_tokens'=>98,'output_tokens'=>56,'total_tokens'=>154],
        'id'=>'resp_mock','output'=>[['type'=>'message','role'=>'assistant','content'=>[['type'=>'output_text','text'=>json_encode($analysis)]]]]]];
};
$submit=static fn($data,$bytes,$handler)=>stem_soundbase_submit($pdo,$owner,11,$data,$bytes,$handler);
check_sound(stem_soundbase_consent($pdo,1)===['enabled'=>false,'version'=>0],'off at first visit');
sound_denied(fn()=>$submit($input,$wav,$transport),409);
stem_soundbase_switch($pdo,1,0,true);
sound_denied(fn()=>stem_soundbase_switch($pdo,1,0,true),409);
foreach([2,3,9] as $uid){
    stem_soundbase_switch($pdo,$uid,0,true);
    sound_denied(fn()=>stem_soundbase_submit($pdo,['id'=>$uid],11,$input,$wav,$transport),403);
}
sound_denied(fn()=>stem_soundbase_revision($pdo,33,$owner),403);
$pdo->beginTransaction();
$pdo->exec("UPDATE track_stems SET workspace_id=NULL WHERE id=111; UPDATE track_projects SET workspace_id=NULL WHERE id=101");
sound_denied(fn()=>stem_soundbase_revision($pdo,11,$owner),403);
music_workspace_resources_v331_sync_track_graph($pdo,11);
check_sound(stem_soundbase_revision($pdo,11,$owner)===$revision,'new stem inherits its parent scope');
$pdo->rollBack();
foreach(["UPDATE track_stems SET workspace_id=20 WHERE id=111","UPDATE track_projects SET workspace_id=20 WHERE id=101",
    "UPDATE tracks SET owner_user_id=9 WHERE id=11","UPDATE artist_workspaces_v181 SET artist_user_id=2 WHERE id=10",
    "UPDATE track_stems SET rpp_fx_summary='Library tempo: 120 BPM' WHERE id=111"] as $sql){
    $pdo->beginTransaction();$pdo->exec($sql);
    music_workspace_resources_v331_sync_track_graph($pdo,11);
    sound_denied(fn()=>$submit($input,$wav,$transport),403);$pdo->rollBack();
}
sound_denied(fn()=>$submit(array_replace($input,['confirmed'=>false]),$wav,$transport),422);
sound_denied(fn()=>$submit(array_replace($input,['revision'=>'stale']),$wav,$transport),409);
sound_denied(fn()=>$submit($input,$wav.'metadata',$transport),422);
sound_denied(fn()=>stem_soundbase_frames(stem_soundbase_header(5760004).str_repeat("\x00",5760004)),422);
sound_denied(fn()=>stem_soundbase_frames(substr_replace($wav,'LIST',36,4)),422);
stem_soundbase_switch($pdo,1,1,false);stem_soundbase_switch($pdo,1,2,true);
sound_denied(fn()=>$submit($input,$wav,$transport),409);
check_sound($calls===0,'denial before any remote request');
$input['version']=3;
$id=$submit($input,$wav,$transport);
$first=stem_soundbase_history($pdo,1,11)['reviews'][0];
check_sound($first['state']==='completed'&&$first['assessment']==='Private assessment of the lead.'&&!$first['asset_id'],'private review only '.json_encode($first));
check_sound($submit($input,$wav,$transport)===$id&&$calls===1,'exactly once');
check_sound($pdo->query("SELECT total_tokens FROM ai_execution_ledger WHERE service_status='completed' AND service_key='stem_listening'")->fetchColumn()===154,'actual metering');
check_sound(stem_soundbase_history($pdo,2,11)['reviews']===[],'owner data separation');
$create=['review'=>$id,'plan'=>$first['plan']];
sound_denied(fn()=>stem_soundbase_generate($pdo,$owner,11,$create,substr_replace($wav,'X',200,1)),409);
sound_denied(fn()=>stem_soundbase_generate($pdo,$other,22,$create,$wav),409);
$asset=stem_soundbase_generate($pdo,$owner,11,$create,$wav);
$bytes=stem_soundbase_asset($pdo,1,11,$asset,'download');
check_sound($bytes!==$wav&&stem_soundbase_frames($bytes)===24000,'real generated audio');
check_sound($asset===stem_soundbase_generate($pdo,$owner,11,$create,$wav),'no duplicate uses');
sound_denied(fn()=>stem_soundbase_asset($pdo,9,11,$asset,'download'),404);
sound_denied(fn()=>stem_soundbase_asset($pdo,2,11,$asset,'vote',1),404);
stem_soundbase_asset($pdo,1,11,$asset,'vote',1);
$recipe='soften';$input['request']=bin2hex(random_bytes(16));
$id2=$submit($input,$wav,$transport);
$next=stem_soundbase_history($pdo,1,11)['reviews'][0];
check_sound($next['recipe']==='soften'&&$next['plan']===['recipe'=>'center','learned_from'=>$id],'local feedback adapts the next reference');
$second=stem_soundbase_generate($pdo,$owner,11,['review'=>$id2,'plan'=>$next['plan']],$wav);
check_sound($calls===2&&stem_soundbase_asset($pdo,1,11,$second,'download')===$bytes,'no additional provider calls');
sound_denied(fn()=>stem_soundbase_report($pdo,$owner),403);
$report=stem_soundbase_report($pdo,$admin);
check_sound($report['summary']['reviewed']===2&&$report['summary']['generated']===2&&$report['summary']['adapted']===1&&count($report['patterns'])===2,'accurate totals');
check_sound(!str_contains(json_encode($report),'Private')&&!str_contains(json_encode($report),hash('sha256',$wav)),'redacted admin results');
require __DIR__.'/stem-learning-references.php';
stem_soundbase_asset($pdo,1,11,$asset,'remove');
sound_denied(fn()=>stem_soundbase_asset($pdo,1,11,$asset,'download'),404);
check_sound(stem_soundbase_report($pdo,$admin)['summary']['generated']===2,'usage preserved after removal');
foreach(['unconfirmed'=>fn()=>throw new RuntimeException('Never expose'), 'rejected'=>fn()=>[429,[]], 'unusable'=>fn()=>[200,['status'=>'incomplete']]] as $status=>$handler){
    $input['request']=bin2hex(random_bytes(16));
    $submit($input,$wav,$handler);
    $latest=stem_soundbase_history($pdo,1,11)['reviews'][0];
    check_sound($latest['state']===$status&&!$latest['assessment']&&!$latest['asset_id'],'no invented output after '.$status);
}
check_sound(stem_soundbase_report($pdo,$admin)['summary']['reviewed']===2,'failures excluded');
// Simulate a transfer or a second tab revoking consent during the funding reservation.
foreach(["UPDATE artist_workspaces_v181 SET artist_user_id=2 WHERE id=10",
    "UPDATE stem_listening_consent SET enabled=0,version=version+1 WHERE user_id=1"] as $change){
    $pdo->exec("CREATE TRIGGER change_during_reservation AFTER INSERT ON ai_execution_ledger
        WHEN NEW.service_key='stem_listening' BEGIN $change; END");
    $input['request']=bin2hex(random_bytes(16));
    $submit($input,$wav,$transport);
    $last=stem_soundbase_history($pdo,1,11)['reviews'][0];
    check_sound($last['request_id']===$input['request']&&$last['state']==='not_sent'&&$last['sent_at']===null
        &&$calls===2,'revocation must precede dispatch');
    check_sound(!$pdo->query("SELECT COUNT(*) FROM ai_execution_ledger WHERE service_status='pending'")->fetchColumn(),'release reservation');
    $pdo->exec('DROP TRIGGER change_during_reservation; UPDATE artist_workspaces_v181 SET artist_user_id=1 WHERE id=10');
}
check_sound(!stem_soundbase_consent($pdo,1)['enabled'],'second tab switched listening off');
echo "STEM_SOUNDBASE=PASS owner only, consent, selected bytes, policy, meter, failures, per-user feedback, generated WAV and admin lineage\n";
