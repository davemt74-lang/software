<?php
declare(strict_types=1);

// Canonical visitor admission, consent and owner replies feed the ordinary
// coordination scheduler, leased worker, receipt and private Chat delivery.
// Mail callbacks are local fixtures; a saved Profile review must never infer.
$fixtureRoot=sys_get_temp_dir().'/vp3-reply-pipeline-'.bin2hex(random_bytes(8));
mkdir($fixtureRoot,0700,true);
$oldConfig=getenv('VP3_PA3_CONFIG');
if(!getenv('VP3_TEST_MYSQL_DSN')){
    file_put_contents($fixtureRoot.'/config.json',json_encode(['dsn'=>'sqlite:'.$fixtureRoot.'/pipeline.sqlite'],JSON_THROW_ON_ERROR));
    putenv('VP3_PA3_CONFIG='.$fixtureRoot.'/config.json');
}else putenv('VP3_PA3_CONFIG');
register_shutdown_function(static function()use($fixtureRoot,$oldConfig):void{
    putenv($oldConfig===false?'VP3_PA3_CONFIG':'VP3_PA3_CONFIG='.$oldConfig);
    foreach(glob($fixtureRoot.'/*')?:[] as $file)unlink($file);
    rmdir($fixtureRoot);
});
require_once __DIR__.'/fixtures/profile-specialist-workspace-v1.php';
require_once __DIR__.'/fixtures/profile-reply-followthrough-data-v1.php';
$workspaceSeed=pws_reset();$seed=profile_reply_followthrough_fixture_v1(db());

/** Dialect-only adaptations used by the existing Profile and pipeline fixtures. */
final class ProfileReplyPipelinePDO extends PDO
{
    public function prepare(string $sql,array $options=[]): PDOStatement|false
    {
        if($this->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'){
            $sql=str_replace([' FOR UPDATE','INSERT IGNORE'],['','INSERT OR IGNORE'],$sql);
            $sql=preg_replace('/SHOW INDEX FROM `?([a-z0-9_]+)`? WHERE Key_name=\?/i',"SELECT name FROM sqlite_master WHERE tbl_name='$1' AND type='index' AND name=?",$sql);
            $sql=preg_replace('/DATE_SUB\((?:UTC_TIMESTAMP|NOW)\(\),INTERVAL (\d+) (DAY|HOUR|MINUTE|SECOND)\)/i',"datetime('now','-$1 $2')",$sql);
            $sql=str_replace("JSON_UNQUOTE(JSON_EXTRACT(p.metadata_json,'$.enabled'))='true'","JSON_EXTRACT(p.metadata_json,'$.enabled')=1",$sql);
            if(str_contains($sql,'INSERT INTO agent_memory_items')&&str_contains($sql,'ON DUPLICATE KEY UPDATE')){
                [$sql]=explode('ON DUPLICATE KEY UPDATE',$sql,2);
                $sql.='ON CONFLICT(user_id,memory_hash) DO UPDATE SET memory_text=excluded.memory_text,confidence=excluded.confidence,last_seen_at=NOW(),is_active=1,metadata_json=excluded.metadata_json,memory_scope_version=410';
            }
            if(str_starts_with($sql,'INSERT INTO profile_visit_sessions ')){
                $sql=str_contains($sql,'VALUES (?,NULL,?,0,0)')
                    ?"INSERT INTO profile_visit_sessions(owner_user_id,visitor_user_id,session_key,identity_disclosed,view_count) VALUES (?,NULL,?,0,0) ON CONFLICT(owner_user_id,session_key) DO UPDATE SET last_seen_at=NOW()"
                    :"INSERT INTO profile_visit_sessions(owner_user_id,visitor_user_id,session_key,identity_disclosed,view_count) VALUES (?,?,?,?,?) ON CONFLICT(owner_user_id,session_key) DO UPDATE SET visitor_user_id=COALESCE(excluded.visitor_user_id,profile_visit_sessions.visitor_user_id),identity_disclosed=CASE WHEN excluded.visitor_user_id IS NULL THEN profile_visit_sessions.identity_disclosed ELSE excluded.identity_disclosed END,view_count=profile_visit_sessions.view_count+excluded.view_count,last_seen_at=NOW()";
            }
        }
        return parent::prepare($sql,$options);
    }
    public function exec(string $sql): int|false
    {
        if($this->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'){
            $sql=str_replace('BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY','INTEGER PRIMARY KEY AUTOINCREMENT',$sql);
            $sql=preg_replace('/\s+UNSIGNED\b|\s+ON UPDATE CURRENT_TIMESTAMP|\s+AFTER [a-z_]+/i','',$sql);
            $sql=preg_replace('/UNIQUE KEY [a-z0-9_]+\s*\(/i','UNIQUE (',$sql);
            $sql=preg_replace('/,\s*INDEX [a-z0-9_]+\s*\([^)]*\)/i','',$sql);
            $sql=preg_replace('/,\s*\)/',')',$sql);
            $sql=preg_replace('/\s+ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci/i','',$sql);
        }
        return parent::exec($sql);
    }
}
$config=$GLOBALS['pa3Config'];
$pdo=$GLOBALS['pdo']=new ProfileReplyPipelinePDO($config['dsn'],$config['user']??null,$config['password']??null,
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
if(!$mysql){
    foreach(['NOW','UTC_TIMESTAMP'] as $clock)$pdo->sqliteCreateFunction($clock,static fn()=>gmdate('Y-m-d H:i:s'));
    $pdo->sqliteCreateFunction('DATABASE',static fn()=>'main');
    $pdo->sqliteCreateFunction('IF',static fn($condition,$yes,$no)=>$condition?$yes:$no);
    $pdo->exec("ATTACH DATABASE ':memory:' AS information_schema; CREATE TABLE information_schema.statistics AS SELECT 'main' table_schema,tbl_name table_name,name index_name FROM main.sqlite_master WHERE type='index'");
}else{$pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES,false);$pdo->exec("SET time_zone='+00:00'");}

require_once dirname(__DIR__).'/includes/agent-brain-v122.php';
require_once dirname(__DIR__).'/includes/agent-initiative-v1.php';
require_once dirname(__DIR__).'/includes/agent-initiative-runtime-v1.php';
require_once dirname(__DIR__).'/includes/agent-initiative-followthrough-v1.php';
require_once dirname(__DIR__).'/includes/agent-coordination-chat-v1.php';
require_once dirname(__DIR__).'/includes/agent-coordination-rules-v1.php';

if(!function_exists('agent_brain_schema_ready')){function agent_brain_schema_ready(): bool{return true;}}
if(!function_exists('agent_brain_normalize')){function agent_brain_normalize(string $value):string{return strtolower(trim($value));}}
if(!function_exists('agent_brain_sentences')){function agent_brain_sentences(string $value):array{return [$value];}}
function get_tracks():array{return [];}
function vp3_agent_runtime_plan_v420(PDO $pdo,array $user,int $agent,string $surface='chat',array $context=[]):array
{return ['route'=>'vp3_cloud','blocked'=>false,'effective_preference'=>'vp3_cloud','cloud'=>['ready'=>true],'home'=>['supported'=>false],'try_homeserver'=>false];}

foreach(['memory_hash'=>'VARCHAR(64)','source_archive_id'=>'INTEGER','confidence'=>'DOUBLE','occurrence_count'=>'INTEGER','first_seen_at'=>'DATETIME'] as $column=>$definition)
    profile_specialist_fixture_column_v1($pdo,'agent_memory_items',$column,$definition);
if($mysql)$pdo->exec('ALTER TABLE agent_memory_items MODIFY id INTEGER NOT NULL AUTO_INCREMENT');
$pdo->exec('CREATE UNIQUE INDEX reply_pipeline_memory_hash ON agent_memory_items(user_id,memory_hash)');
$pdo->exec("CREATE TABLE agent_activity_state(user_id INTEGER PRIMARY KEY,surface VARCHAR(40),context_key VARCHAR(190),activity_state VARCHAR(40),last_heartbeat_at DATETIME,idle_since_at DATETIME,details_json TEXT)");
$pdo->exec("INSERT INTO agent_activity_state VALUES(1,'chat','chat:11','idle',CURRENT_TIMESTAMP,CURRENT_TIMESTAMP,'{\"visible\":true,\"conversation_id\":11,\"chat_focused\":true,\"chat_busy\":false}')");
$pdo->exec('CREATE TABLE agent_activity_events(id INTEGER PRIMARY KEY)');
$checks=0;$modelCalls=0;
function rpp_check(bool $ok,string $label):void
{if(!$ok)throw new RuntimeException('FAIL '.$label);echo 'PASS '.(++$GLOBALS['checks']).' '.$label.PHP_EOL;}
function rpp_reject(callable $run,string $label,?int $code=null):void
{try{$run();}catch(RuntimeException|InvalidArgumentException $error){rpp_check($code===null||$error->getCode()===$code,$label);return;}throw new RuntimeException('FAIL expected rejection: '.$label);}
function rpp_item(array $case,?int $now=null):?array
{return vp3_profile_reply_followthrough_item_v1(db(),1,$case['message_id'],$case['cid'],$now);}
function rpp_action(array $case,string $operation,?int $at=null):array
{
    pa3_login(1);$item=rpp_item($case);$user=pa3_owner();
    if(!$item)throw new RuntimeException('Missing current reply for fixture action.');
    $input=['action'=>'reply_followthrough_action','chat_agent_id'=>7,'chat_conversation_id'=>11,
        'public_conversation_id'=>$case['cid'],'reply_message_id'=>$case['message_id'],'operation'=>$operation,
        'revision'=>$item['revision'],'source_revision'=>$item['source_revision'],'request_id'=>bin2hex(random_bytes(16))]
        +($operation==='review_later'?['review_at_ms'=>$at??vp3_profile_reply_followthrough_now_v1()+120000]:[]);
    return vp3_profile_workspace_request_v1(db(),$user,'POST',$input,vp3_catch_up_page_binding_v1($user))['data'];
}
function rpp_runs(?string $ref=null):array
{
    $out=[];$q=db()->query("SELECT * FROM agent_workflow_runs WHERE owner_user_id=1 AND capability_key='initiative.prepare' ORDER BY id");
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){$goal=json_decode($row['goal'],true,32,JSON_THROW_ON_ERROR);
        // Other enabled specialists may offer onboarding during this same native scan.
        // Scope this pipeline's counts to actual Profile work, without suppressing that independent work.
        if(($goal['tool']??null)!=='coordination.review'||vp3_initiative_goal_specialist_v1($goal)!=='profile'
            ||($ref!==null&&($goal['primary']??null)!==$ref))continue;
        $out[]=['id'=>(int)$row['id'],'goal'=>$goal,'status'=>$row['status']];}
    return $out;
}
function rpp_scan():void
{
    db()->exec("DELETE FROM agent_memory_items WHERE user_id=1 AND user_agent_id=7 AND memory_type='initiative_sweep' AND subject='coordination-scan'");
    $outcome=null;$failure=null;
    $ok=vp3_initiative_schedule_coordination_v1(db(),$GLOBALS['owner'],$GLOBALS['binding'],false,$outcome,$failure);
    if(!$ok)throw new RuntimeException('Real coordination scan failed: '.json_encode($failure,JSON_THROW_ON_ERROR));
}
function rpp_receipt(int $id):array
{
    $q=db()->prepare("SELECT result_json FROM agent_workflow_receipts WHERE run_id=? AND status='completed' ORDER BY id DESC LIMIT 1");$q->execute([$id]);
    $raw=$q->fetchColumn();if(!is_string($raw))throw new RuntimeException('Expected completed receipt for '.$id);
    return json_decode($raw,true,32,JSON_THROW_ON_ERROR);
}
function rpp_prepare(string $ref):array
{
    rpp_scan();$runs=rpp_runs($ref);$run=$runs?end($runs):throw new RuntimeException('No scheduled run for '.$ref.': '.json_encode(vp3_coordination_scan_checkpoint_v1($GLOBALS['owner'],$GLOBALS['binding']),JSON_THROW_ON_ERROR));
    $claim=agent_job_claim_run_v1900(db(),$GLOBALS['owner'],$run['id'],'cloud',agent_worker_cloud_worker_id_v1910(1),180);
    if(!$claim)throw new RuntimeException('Expected real workflow lease for '.$ref);
    $model=static function():never{++$GLOBALS['modelCalls'];throw new LogicException('Saved Profile review invoked a provider.');};
    $result=vp3_initiative_execute_v1(db(),$GLOBALS['owner'],$claim,$model,null,false);
    if(($result['ok']??false)!==true)throw new RuntimeException('Native worker failed: '.json_encode($result,JSON_THROW_ON_ERROR));
    rpp_check(rpp_receipt($run['id'])['initiative_delivery']==='pending','leased native worker saves a pending exact reply review');
    return $run;
}
function rpp_message(int $id):array
{$q=db()->prepare('SELECT * FROM chat_messages WHERE id=?');$q->execute([$id]);return $q->fetch(PDO::FETCH_ASSOC)?:throw new RuntimeException('Missing saved Chat message.');}
function rpp_history(int $id):array
{return vp3_coordination_chat_history_v1(db(),$GLOBALS['owner'],7,11,[rpp_message($id)])[0];}
function rpp_profile_ledger():array
{
    $out=[];foreach(['profile_agent_messages','profile_visitor_reply_events_v1','profile_visitor_reply_subscriptions_v1','profile_visitor_reply_tokens_v1'] as $table)
        $out[$table]=db()->query('SELECT * FROM '.$table)->fetchAll(PDO::FETCH_ASSOC);
    return $out;
}

pa3_login(1);$owner=$GLOBALS['owner']=pa3_owner();
$principal=vp3_agent_chat_principal_v380($owner,vp3_agent_chat_resolve_agent_v380($pdo,$owner,7));
$binding=$GLOBALS['binding']=vp3_initiative_chat_v1($pdo,$owner,$principal,['conversation_id'=>11],'on',null)['initiative_policy'];
require_once dirname(__DIR__).'/includes/agent-morning-brief-v1.php';
$day=vp3_morning_brief_local_v1($pdo,$owner,new DateTimeImmutable('now',new DateTimeZone('UTC')))->format('Y-m-d');
vp3_initiative_in_scope_v1($owner,7,static fn()=>agent_brain_v122_upsert_system_memory($owner,'initiative_sweep','morning-brief:'.$day,'Prior daily brief fixture assessment',['local_day'=>$day]));
$initial=vp3_coordination_rule_settings_v1($pdo,$owner,7,11);$quiet=[];
foreach($initial['rules'] as $family=>$rules)$quiet[$family]=array_fill_keys(array_keys($rules),'watch');
$quiet['profile']['reply_followthrough']='ask';
vp3_coordination_rule_settings_v1($pdo,$owner,7,11,$initial['revision'],$quiet);
$ref=static fn(array $case):string=>'profile:reply:'.$case['message_id'];
$failedRef=$ref($seed['failed']);$uncertainRef=$ref($seed['uncertain']);
$snapshot=vp3_coordination_sources_v1($pdo,$owner,$binding,[$failedRef,$uncertainRef,$ref($seed['sent']),$ref($seed['viewed']),$ref($seed['no_consent']),$ref($seed['obsolete'])]);
rpp_check(array_keys($snapshot['items'])===[$failedRef,$uncertainRef],'exact adapter admits only current failed and unconfirmed outcomes');
rpp_check($snapshot['items'][$failedRef]['trigger']==='reply_followthrough'
    &&$snapshot['items'][$failedRef]['profile_presentation_owned']===false
    &&str_contains($snapshot['items'][$failedRef]['url'],'reply_message_id='.$seed['failed']['message_id']),
    'exact reply identity reaches the existing Profile route and source URL');
$future=new DateTimeImmutable('@'.(time()+7*86400));
$aged=vp3_coordination_sources_v1($pdo,$owner,$binding,[$ref($seed['sent']),$ref($seed['viewed']),$ref($seed['no_consent'])],$future);
rpp_check($aged['items']===[],'age without view acknowledgement never creates automatic reply attention');
$ledger=rpp_profile_ledger();$mail=$GLOBALS['vrMail'];$chatCount=pa3_count('chat_messages','conversation_id=11');
$run=rpp_prepare($failedRef);
rpp_check($run['goal']['sources']===[$failedRef=>$snapshot['items'][$failedRef]['revision']]
    &&$run['goal']['coordination_route']===['specialist'=>'profile','trigger'=>'reply_followthrough','action'=>'ask']
    &&$run['goal']['coordination_saved']===true,'normal scheduler pins one exact source under the saved Profile Ask rule');
rpp_check(vp3_initiative_deliver_pending_v1($pdo,$owner,7),'final delivery posts the source-verified review to bound private Chat');
$receipt=rpp_receipt($run['id']);$message=rpp_message((int)$receipt['initiative_message_id']);
rpp_check($receipt['initiative_delivery']==='delivered'&&(int)$message['conversation_id']===11
    &&pa3_count('chat_messages','conversation_id=11')===$chatCount+1
    &&rpp_history((int)$message['id'])['message']===$message['message'],'saved Chat history retains the current exact follow-through report');
rpp_scan();vp3_initiative_deliver_pending_v1($pdo,$owner,7);
rpp_check(count(rpp_runs($failedRef))===1&&pa3_count('chat_messages','conversation_id=11')===$chatCount+1,'ordinary rescans and final-delivery retries do not duplicate a reviewed source');
rpp_check(rpp_profile_ledger()===$ledger&&$GLOBALS['vrMail']===$mail&&$modelCalls===0,'scheduler, worker and Chat delivery never alter the public reply or retry mail or inference');

$otherAgent=vp3_coordination_sources_v1($pdo,$owner,['owner_user_id'=>1,'agent_id'=>8,'conversation_id'=>12],[$failedRef]);
rpp_check(isset($otherAgent['items'][$failedRef]),'an independently owned private Agent can read current owner evidence from the public Profile Agent');
rpp_reject(fn()=>vp3_coordination_sources_v1($pdo,$owner,['owner_user_id'=>1,'agent_id'=>8,'conversation_id'=>11],[$failedRef]),'another Agent cannot borrow this private Chat binding',403);
$foreign=vp3_coordination_sources_v1($pdo,pa3_owner(4),['owner_user_id'=>4,'agent_id'=>9,'conversation_id'=>13],[$failedRef]);
rpp_check($foreign['items']===[],'a foreign owner receives no exact reply evidence through an owned Chat');
$GLOBALS['VP3_PARTICIPANT_RESOURCE_SCOPE_V1']=['kind'=>'participant','owner_user_id'=>1,'participant_user_id'=>1,'conversation_id'=>11];
try{rpp_reject(fn()=>vp3_coordination_sources_v1($pdo,$owner,$binding,[$failedRef]),'participant context grants no private reply follow-through access',403);}
finally{unset($GLOBALS['VP3_PARTICIPANT_RESOURCE_SCOPE_V1']);}

rpp_action($seed['failed'],'reviewed');
rpp_reject(fn()=>vp3_coordination_read_v1($pdo,$owner,$binding,$run['goal']['sources']),'a reviewed source cannot verify its old saved work',409);
$stale=rpp_history((int)$message['id']);
rpp_check($stale['message']==='The information behind this Top of Mind finding is no longer available.'
    &&json_decode($stale['context_json'],true,32,JSON_THROW_ON_ERROR)===['source'=>'agent_initiative','skip_brain_archive'=>true],
    'reviewed saved Chat history removes old claims and structured action authority');
$runsBefore=count(rpp_runs($failedRef));rpp_scan();
rpp_check(count(rpp_runs($failedRef))===$runsBefore,'review acknowledgement stays quiet on later ordinary scans');

// Exercise the next delivery window after the five-minute question cooldown.
// The original message must remain saved, including its stale source evidence.
$pdo->prepare("UPDATE chat_messages SET created_at=? WHERE id=? AND conversation_id=11 AND role='assistant'")
    ->execute([gmdate('Y-m-d H:i:s',time()-301),(int)$message['id']]);
$laterRun=rpp_prepare($uncertainRef);
rpp_action($seed['uncertain'],'review_later');
rpp_check(!vp3_initiative_deliver_pending_v1($pdo,$owner,7)
    &&rpp_receipt($laterRun['id'])['initiative_delivery']==='withheld'
    &&rpp_receipt($laterRun['id'])['initiative_delivery_reason']==='source_changed'
    &&pa3_count('chat_messages','conversation_id=11')===$chatCount+1,
    'owner review-later withdraws a prepared unconfirmed-notification finding before Chat');

$dueAt=(int)(ceil(vp3_profile_reply_followthrough_now_v1()/1000)*1000)+120000;
rpp_action($seed['no_consent'],'review_later',$dueAt);
$time=static fn(int $ms):DateTimeImmutable=>DateTimeImmutable::createFromFormat('U.u',sprintf('%d.%06d',intdiv($ms,1000),($ms%1000)*1000));
$noConsentRef=$ref($seed['no_consent']);
$beforeDue=vp3_coordination_sources_v1($pdo,$owner,$binding,[$noConsentRef],$time($dueAt-1));
$atDue=vp3_coordination_sources_v1($pdo,$owner,$binding,[$noConsentRef],$time($dueAt));
$afterDue=vp3_coordination_sources_v1($pdo,$owner,$binding,[$noConsentRef],$time($dueAt+3600000));
rpp_check($beforeDue['items']===[]&&isset($atDue['items'][$noConsentRef])
    &&$atDue['items'][$noConsentRef]['revision']===$afterDue['items'][$noConsentRef]['revision']
    &&$atDue['items'][$noConsentRef]['title']==='Profile reply review is due',
    'explicit internal review becomes eligible at its exact due boundary once, without email consent or clock churn');
profile_reply_followthrough_fixture_control_v1($pdo,$seed,'rpf_due','no_consent');
rpp_scan();$dueRuns=rpp_runs($noConsentRef);$queued=$dueRuns?end($dueRuns):null;
rpp_check(is_array($queued)&&$queued['status']==='approved','an owner-selected due review enters the same normal queue');
rpp_action($seed['no_consent'],'reviewed');
$claim=agent_job_claim_run_v1900($pdo,$owner,$queued['id'],'cloud',agent_worker_cloud_worker_id_v1910(1),180);
$rejected=vp3_initiative_execute_v1($pdo,$owner,$claim,static function():never{throw new LogicException('Stale reply invoked a provider.');},null,false);
rpp_check(($rejected['ok']??true)===false&&pa3_count('chat_messages','conversation_id=11')===$chatCount+1,
    'reviewing queued work before execution prevents a stale receipt from entering Chat');

// A later owner or visitor statement retires the old reply even when the owner
// selected a due review. These are native message actions, not state fixtures.
profile_reply_followthrough_fixture_control_v1($pdo,$seed,'rpf_due','uncertain');
$visitorRun=rpp_prepare($uncertainRef);
profile_reply_followthrough_fixture_control_v1($pdo,$seed,'rpf_new_visitor','uncertain');
rpp_check(vp3_coordination_sources_v1($pdo,$owner,$binding,[$uncertainRef])['items']===[],
    'a canonical newer visitor response retires the prior exact reply source');
rpp_check(!vp3_initiative_deliver_pending_v1($pdo,$owner,7)
    &&rpp_receipt($visitorRun['id'])['initiative_delivery_reason']==='source_changed',
    'a visitor response after preparation stops stale queued Chat follow-through');
rpp_action($seed['sent'],'review_later');profile_reply_followthrough_fixture_control_v1($pdo,$seed,'rpf_due','sent');
$ownerRun=rpp_prepare($ref($seed['sent']));
profile_reply_followthrough_fixture_control_v1($pdo,$seed,'rpf_new_owner','sent');
rpp_check(vp3_coordination_sources_v1($pdo,$owner,$binding,[$ref($seed['sent'])])['items']===[],
    'a canonical newer owner answer retires the prior selected review');
rpp_check(!vp3_initiative_deliver_pending_v1($pdo,$owner,7)
    &&rpp_receipt($ownerRun['id'])['initiative_delivery_reason']==='source_changed',
    'a newer owner answer after preparation stops the old private Chat finding');
rpp_check($GLOBALS['vrMail']===$mail&&$modelCalls===0,'all review retirement paths keep mail and model transports untouched');

rpp_action($seed['viewed'],'review_later');profile_reply_followthrough_fixture_control_v1($pdo,$seed,'rpf_due','viewed');
$viewedRef=$ref($seed['viewed']);$outageRun=rpp_prepare($viewedRef);
rpp_check(rpp_item($seed['viewed'])['reason']==='owner_review_due','viewed acknowledgement preserves an explicit internal owner reminder');
$mixedRef='profile:conversation:'.$workspaceSeed['legacy'];
$mixedSource=vp3_coordination_sources_v1($pdo,$owner,$binding,[$mixedRef]);
if(!isset($mixedSource['items'][$mixedRef]))throw new RuntimeException('Missing current native conversation for mixed-source proof.');
$mixedRevisions=$outageRun['goal']['sources']+[$mixedRef=>$mixedSource['items'][$mixedRef]['revision']];
$pdo->exec('ALTER TABLE profile_reply_followthrough_v1 RENAME COLUMN source_identity TO fixture_source_identity');
try{
    try{vp3_coordination_read_v1($pdo,$owner,$binding,$outageRun['goal']['sources']);throw new LogicException('Expected unavailable exact source.');}
    catch(Vp3InitiativeSourceProofUnavailableV1 $error){rpp_check($error->family==='profile'&&$error->coverage==='unavailable','missing optional review storage is unavailable proof, not a changed source');}
    try{vp3_coordination_read_v1($pdo,$owner,$binding,$mixedRevisions);throw new LogicException('Expected unavailable mixed-source proof.');}
    catch(Vp3InitiativeSourceProofUnavailableV1 $error){rpp_check($error->family==='profile','an unrelated verified Profile source cannot turn missing exact reply proof into a source change');}
    rpp_check(!vp3_initiative_deliver_pending_v1($pdo,$owner,7)
        &&rpp_receipt($outageRun['id'])['initiative_delivery']==='pending'
        &&rpp_receipt($outageRun['id'])['initiative_delivery_reason']==='result_unavailable',
        'temporary review storage failure holds an already prepared receipt for re-verification');
}finally{$pdo->exec('ALTER TABLE profile_reply_followthrough_v1 RENAME COLUMN fixture_source_identity TO source_identity');}
$pdo->prepare("UPDATE agent_workflow_actions SET updated_at='2000-01-01 00:00:00' WHERE run_id=?")->execute([$outageRun['id']]);
rpp_check(vp3_initiative_deliver_pending_v1($pdo,$owner,7)
    &&rpp_receipt($outageRun['id'])['initiative_delivery']==='delivered','restored exact source proof delivers the original due review once');
$dueMessage=(int)rpp_receipt($outageRun['id'])['initiative_message_id'];
rpp_action($seed['viewed'],'review_later');
rpp_check(rpp_history($dueMessage)['message']!==rpp_message($dueMessage)['message'],
    'rescheduling a delivered owner reminder removes its stale saved Chat action authority');

// Install the existing specialist manager against real entitlement tables.
// Its current off/on-request choices must gate this new trigger too.
require_once dirname(__DIR__).'/includes/subscription-schema.php';
require_once dirname(__DIR__).'/includes/subscription-entitlements-v340.php';
require_once dirname(__DIR__).'/includes/subscription-access.php';
$auto=$mysql?'INTEGER PRIMARY KEY AUTO_INCREMENT':'INTEGER PRIMARY KEY AUTOINCREMENT';
$pdo->exec('CREATE TABLE subscription_packages(id INTEGER PRIMARY KEY,slug VARCHAR(80),name VARCHAR(120),description TEXT,ai_tokens_monthly INTEGER,trial_tokens INTEGER,trial_days INTEGER,is_trial INTEGER,is_public INTEGER,is_active INTEGER)');
$pdo->exec("INSERT INTO subscription_packages VALUES(1,'reply-pipeline','Reply pipeline fixture','Reply pipeline fixture',1000,0,0,0,1,1)");
$pdo->exec('CREATE TABLE package_entitlements(package_id INTEGER,capability_key VARCHAR(120),is_enabled INTEGER,limit_value INTEGER,metadata_json TEXT,PRIMARY KEY(package_id,capability_key))');
$pdo->exec('CREATE TABLE user_subscriptions(id '.$auto.',user_id INTEGER,package_id INTEGER,status VARCHAR(30),starts_at DATETIME,ends_at DATETIME)');
$pdo->exec('CREATE TABLE user_entitlement_grants(id '.$auto.',user_id INTEGER,capability_key VARCHAR(120),is_enabled INTEGER,limit_value INTEGER,status VARCHAR(30),starts_at DATETIME,ends_at DATETIME)');
foreach(['ai_token_credits','ai_usage_ledger','ai_token_reservations','subscription_audit_log'] as $table)$pdo->exec('CREATE TABLE '.$table.'(id INTEGER PRIMARY KEY)');
foreach(['main_ai.access','profile_agent.access'] as $key)$pdo->prepare('INSERT INTO package_entitlements VALUES(1,?,1,NULL,NULL)')->execute([$key]);
$pdo->exec("INSERT INTO user_subscriptions(user_id,package_id,status,starts_at) VALUES(1,1,'active','2020-01-01')");
vp3_specialist_management_ensure_schema_v1($pdo);
$settings=vp3_specialist_management_state_v1($pdo,$owner);
vp3_specialist_management_update_v1($pdo,$owner,'profile',$settings['revision'],['enabled'=>false]);
rpp_action($seed['failed'],'reopen');
$beforeDisabled=count(rpp_runs());rpp_scan();
rpp_check(count(rpp_runs())===$beforeDisabled
    &&vp3_specialist_runtime_access_v1($pdo,$owner,'profile',true)['reason']==='user_disabled',
    'disabled Profile specialist cannot queue the new reply follow-through trigger');
$manual=pws_request('conversation',['public_conversation_id'=>$seed['failed']['cid']])['data'];
rpp_check($manual['conversation']['can_manual_reply']&&$manual['reply_followthrough']['items'][0]['can_review'],
    'disabling the specialist preserves canonical manual reply and internal review controls');
$settings=vp3_specialist_management_state_v1($pdo,$owner);
vp3_specialist_management_update_v1($pdo,$owner,'profile',$settings['revision'],['enabled'=>true,'activity_mode'=>'on_request']);
rpp_scan();
rpp_check(count(rpp_runs())===$beforeDisabled
    &&vp3_specialist_runtime_access_v1($pdo,$owner,'profile',true)['reason']==='on_request_only'
    &&vp3_specialist_runtime_access_v1($pdo,$owner,'profile',false)['allowed'],
    'on-request mode allows explicit Profile work while suppressing automated reply follow-through');
$settings=vp3_specialist_management_state_v1($pdo,$owner);
vp3_specialist_management_update_v1($pdo,$owner,'profile',$settings['revision'],['activity_mode'=>'proactive']);
rpp_scan();$managed=rpp_runs($failedRef);$managed=end($managed);
rpp_check(count(rpp_runs())===$beforeDisabled+1&&$managed['goal']['_specialist_management']['id']==='profile'
    &&$managed['goal']['_specialist_management']['generation']>0
    &&$managed['goal']['_specialist_management']['entitlement_revision']!=='',
    'fresh proactive admission carries the current specialist generation and entitlement fence');
$settings=vp3_specialist_management_state_v1($pdo,$owner);
vp3_specialist_management_update_v1($pdo,$owner,'profile',$settings['revision'],['enabled'=>false]);
$claim=agent_job_claim_run_v1900($pdo,$owner,$managed['id'],'cloud',agent_worker_cloud_worker_id_v1910(1),180);
$revoked=vp3_initiative_execute_v1($pdo,$owner,$claim,static function():never{throw new LogicException('Disabled specialist invoked inference.');},null,false);
rpp_check(($revoked['ok']??true)===false&&$modelCalls===0,'specialist revocation also stops a previously queued exact reply assignment');

echo 'PROFILE_REPLY_FOLLOWTHROUGH_PIPELINE=PASS ('.$checks.' assertions, '.($mysql?'mysql':'sqlite').")\n";
