<?php
declare(strict_types=1);

function url(string $path=''): string{return '/vp3'.$path;}
function has_permission(string $permission,array $user): bool{return !in_array($permission,$user['denied']??[],true);}
function personal_capability_has_v242(string $permission,array $user): bool{return has_permission($permission,$user);}
function user_agent_get_v236(PDO $pdo,int $owner,int $agent): ?array{return $owner===1&&$agent===7?['id'=>7,'is_active'=>1]:null;}
function user_agent_principal_v236(array $user,?array $agent): array{return ['owner_user_id'=>$user['id'],'kind'=>$agent?'user_agent':'system','agent_id'=>$agent['id']??0];}
function user_data_policy_can_use_v236(PDO $pdo,array $principal,int $owner,string $kind,string $id,bool $legacy=false): bool{return $kind!=='knowledge'||$id!=='brain:77';}
function user_calendar_schema_ready_v1300(PDO $pdo): bool{return true;}
function user_calendar_default_timezone_v1300(PDO $pdo,array $user): string{return 'America/Phoenix';}
function user_calendar_timezone_v1300(string $zone,string $fallback): string{return $zone;}
function user_calendar_events_v1300(PDO $pdo,array $user,string $from,string $to,bool $includeHomeServer=true): array
{
    $GLOBALS['briefCalendarIncludesHomeServer']=$includeHomeServer;
    return $GLOBALS['calendar_rows'][$user['id']]??[];
}
function agent_commerce_schema_ready_v800(PDO $pdo): bool{return table_exists('agent_commerce_orders_v800');}
function campaigns_rewards_journey_operations_schema_ready_v124(PDO $pdo): bool{return table_exists('campaign_journey_instances');}
function campaigns_rewards_v110_schema_ready(PDO $pdo): bool{return table_exists('reward_issuances');}
function campaigns_rewards_accessible_merchants_v100(PDO $pdo,array $user): array{return $user['id']===1?[['id'=>10,'status'=>'active','sandbox_mode'=>0],['id'=>20,'status'=>'active','sandbox_mode'=>0]]:[];}
function campaigns_rewards_platform_can_v100(PDO $pdo,int $merchant,int $uid,string $capability): bool{return $merchant===10&&$uid===1&&$capability==='campaigns.view';}
function campaigns_rewards_owner_plugin_enabled_v100(PDO $pdo,int $owner): bool{return $owner===1;}
function db(): PDO{return $GLOBALS['pdo'];}
function table_exists(string $table): bool
{
    $q=db()->prepare("SELECT 1 FROM sqlite_master WHERE type='table' AND name=?");$q->execute([$table]);
    return (bool)$q->fetchColumn();
}
function column_exists(string $table,string $column): bool
{
    return in_array($column,array_column(db()->query('PRAGMA table_info('.$table.')')->fetchAll(PDO::FETCH_ASSOC),'name'),true);
}
function fixture_memory_scope(PDO $pdo): void
{
    $pdo->sqliteCreateFunction('DATABASE',static fn()=>'main');
    $pdo->exec("ALTER TABLE agent_memory_items ADD COLUMN memory_scope_version INTEGER NOT NULL DEFAULT 410;
        CREATE TABLE agent_chat_archive(user_agent_id INTEGER,created_at TEXT);
        CREATE INDEX idx_agent_memory_agent_type_v410 ON agent_memory_items(user_agent_id,memory_type);
        CREATE INDEX idx_agent_memory_agent_occurrence_v410 ON agent_memory_items(user_agent_id,last_seen_at);
        CREATE INDEX idx_agent_archive_agent_created_v410 ON agent_chat_archive(user_agent_id,created_at);
        ATTACH DATABASE ':memory:' AS information_schema;
        CREATE TABLE information_schema.statistics AS SELECT 'main' AS table_schema,tbl_name AS table_name,name AS index_name
            FROM main.sqlite_master WHERE type='index'");
}
function expect(bool $condition,string $name): void
{
    if(!$condition)throw new RuntimeException($name);
    echo 'PASS '.$name."\n";
}
function ids(array $result): array{return array_column($result['items'],'id');}
function blocked(callable $read): bool{try{$read();return false;}catch(RuntimeException $e){return true;}}

$root=dirname(__DIR__);
require $root.'/includes/agent-chat-boundary-v380.php';
require $root.'/includes/agent-reminders-v1.php';
require $root.'/includes/calendar-schedule-awareness-v1330.php';
require $root.'/includes/agent-commerce-v800-part2.php';
require_once $root.'/includes/agent-capability-chat-v1.php';
require_once $root.'/includes/knowledge-retrieval-v162.php';
require_once $root.'/includes/agent-memory-scope-v410.php';
require_once $root.'/includes/agent-brain-v82.php';
require_once $root.'/includes/video-meetings-v1800.php';
require_once $root.'/includes/cognitive-presentation-firewall-v2590.php';
require_once $root.'/includes/cognitive-presentation-v510.php';
require_once $root.'/includes/agent-working-context-v1.php';
require_once $root.'/includes/agent-initiative-v1.php';

$parseZone=new DateTimeZone('America/Phoenix');
foreach([
    ['2024-02-29',1709190000],
    ['2024-02-29 12:34',1709235240],
    ['2024-02-29 12:34:56',1709235296],
    ['2024-02-29T12:34:56Z',1709210096],
    ['2024-02-29T12:34:56+02:00',1709202896],
    ['2024-03-10T01:30:00-05:00',1710052200],
    ['2024-03-10T03:30:00-04:00',1710055800],
] as [$dateValue,$timestamp]){
    expect(vp3_catch_up_timestamp_v1($dateValue,$parseZone)===$timestamp,
        'clean calendar timestamps retain their exact timezone on every supported PHP version: '.$dateValue);
}
foreach(['2023-02-29','2024-02-30','2024-13-01','2024-02-29 25:00:00',
    '2024-02-29 12:60:00','2024-02-29 12:34:60','2024-02-29T12:34:56Z trailing',
    'tomorrow','',null,1709190000,[]] as $dateValue){
    expect(vp3_catch_up_timestamp_v1($dateValue,$parseZone)===null,
        'invalid, rolled-over or noncanonical calendar timestamps remain rejected: '.json_encode($dateValue));
}

$pdo=$GLOBALS['pdo']=new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE,PDO::FETCH_ASSOC);
$pdo->exec("CREATE TABLE users(id INTEGER PRIMARY KEY,is_active INTEGER);
    INSERT INTO users VALUES(1,1),(2,1),(3,0);
    CREATE TABLE chat_conversations(id INTEGER PRIMARY KEY,user_id INTEGER,user_agent_id INTEGER);
    INSERT INTO chat_conversations VALUES(50,1,NULL),(51,2,NULL);
    CREATE TABLE video_meetings(id INTEGER PRIMARY KEY,owner_user_id INTEGER,public_id TEXT,room_name TEXT,agent_mode TEXT);
    INSERT INTO video_meetings(id,owner_user_id,public_id) VALUES(42,1,'meeting-42');
    CREATE TABLE video_meeting_participants(invite_token TEXT);
    CREATE TABLE video_meeting_transcript_segments(id INTEGER);
    CREATE TABLE video_meeting_artifacts(id INTEGER);
    CREATE TABLE agent_memory_items(id INTEGER PRIMARY KEY,user_id INTEGER,user_agent_id INTEGER,subject TEXT,metadata_json TEXT,is_active INTEGER,memory_type TEXT,last_seen_at TEXT);
    CREATE TABLE agent_commerce_orders_v800(id INTEGER PRIMARY KEY,owner_user_id INTEGER,workspace_owner_user_id INTEGER,order_number TEXT,payment_status TEXT,order_status TEXT,amount_paid_cents INTEGER,amount_refunded_cents INTEGER,metadata_json TEXT,created_at TEXT,updated_at TEXT);
    CREATE TABLE merchant_accounts(id INTEGER PRIMARY KEY,owner_user_id INTEGER,status TEXT,sandbox_mode INTEGER);
    INSERT INTO merchant_accounts VALUES(10,1,'active',0),(20,2,'active',0),(30,1,'active',1);
    CREATE TABLE campaigns(id INTEGER PRIMARY KEY,name TEXT,merchant_id INTEGER,status TEXT,environment TEXT);
    INSERT INTO campaigns VALUES(10,'A live campaign',10,'active','production'),(20,'Denied campaign',20,'active','production'),(30,'Test campaign',10,'active','sandbox'),(40,'Ended campaign',10,'completed','production');
    CREATE TABLE campaign_journeys(id INTEGER PRIMARY KEY,campaign_id INTEGER);
    INSERT INTO campaign_journeys VALUES(100,10),(200,20),(300,30),(400,40);
    CREATE TABLE campaign_journey_instances(id INTEGER PRIMARY KEY,campaign_id INTEGER,journey_id INTEGER,status TEXT,last_activity_at TEXT);
    INSERT INTO campaign_journey_instances VALUES(1,10,100,'needs_attention','2026-01-01 10:00:00'),(2,10,100,'needs_attention','2026-01-01 11:00:00'),(3,20,200,'needs_attention','2026-01-01 09:00:00'),(4,30,300,'needs_attention','2026-01-01 09:00:00'),(5,40,400,'needs_attention','2026-01-01 09:00:00');
    CREATE TABLE reward_products(id INTEGER PRIMARY KEY,name TEXT);
    INSERT INTO reward_products VALUES(1,'My reward');
    CREATE TABLE crm_contacts(id INTEGER PRIMARY KEY);
    INSERT INTO crm_contacts VALUES(1);
    CREATE TABLE reward_issuances(id INTEGER PRIMARY KEY,recipient_user_id INTEGER,recipient_contact_id INTEGER,reward_product_id INTEGER,campaign_id INTEGER,merchant_id INTEGER,status TEXT,remaining_quantity INTEGER,expires_at TEXT)");
reminder_schema_v1($pdo);

$user=['id'=>1];$now=new DateTimeImmutable('now',new DateTimeZone('UTC'));
$overdue=$now->modify('-2 minutes');$future=$now->modify('+1 hour');$sqlTime=$now->format('Y-m-d H:i:s');
$GLOBALS['calendar_rows'][1]=array_map(static fn(array $row):array=>[
    'id'=>$row[0],'title'=>$row[1],'status'=>'active','kind'=>'event','occurrence_id'=>'event:'.$row[0],
    'start_at_utc'=>$now->modify($row[2])->format('Y-m-d H:i:s'),
    'end_at_utc'=>$now->modify($row[3])->format('Y-m-d H:i:s'),
],[[1,'Client call','+10 minutes','+50 minutes'],[2,'Team check-in','+20 minutes','+40 minutes']]);
$q=$pdo->prepare('INSERT INTO agent_reminders_v1(id,owner_user_id,title,timezone,start_local,recurrence,delivery,next_at,status,conversation_id,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?)');
foreach([[1,1,'Due reminder',$overdue,'active',50],[2,1,'Snoozed reminder',$overdue,'active',50],[3,2,'Other reminder',$overdue,'active',51],[4,1,'Cancelled reminder',$overdue,'cancelled',50]] as [$id,$owner,$title,$at,$status,$conversation]){
    $q->execute([$id,$owner,$title,'UTC',$at->format('Y-m-d H:i:s'),'once','chat',reminder_utc_v1($at),$status,$conversation,reminder_utc_v1($now),reminder_utc_v1($now)]);
}
$pdo->prepare("INSERT INTO agent_reminder_occurrences_v1(reminder_id,owner_user_id,scheduled_at,wake_at,status) VALUES(2,1,?,?,'pending')")->execute([reminder_utc_v1($overdue),reminder_utc_v1($future)]);
$q=$pdo->prepare('INSERT INTO agent_memory_items VALUES(?,?,?,?,?,1,\'task\',?)');
$task=['task_status'=>'open','due_at'=>reminder_utc_v1($overdue)];
foreach([[1,1,null,'Due task',$task],[2,1,7,'Named Agent task',$task],[3,1,null,'No explicit due date',['task_status'=>'open']],[4,1,null,'Completed task',array_replace($task,['task_status'=>'completed'])],[5,2,null,'Other owner task',$task],[6,1,null,'Meeting action',['task_status'=>'open','source_kind'=>'video_meeting_intelligence','review_state'=>'approved','video_meeting_id'=>42,'due_date'=>$now->setTimezone(new DateTimeZone('America/Phoenix'))->format('Y-m-d')]],[77,1,7,'Task policy denied',$task]] as [$id,$owner,$agent,$title,$meta]){
    $q->execute([$id,$owner,$agent,$title,json_encode($meta,JSON_THROW_ON_ERROR),$sqlTime]);
}
fixture_memory_scope($pdo);
$profile=['source'=>'profile_commerce_v900'];$refund=$profile+['customer_refund_request'=>['status'=>'pending','requested_at'=>reminder_utc_v1($overdue),'reason'=>'PRIVATE REFUND TEXT']];
$q=$pdo->prepare('INSERT INTO agent_commerce_orders_v800 VALUES(?,?,?,?,?,?,?,?,?,?,?)');
foreach([[1,1,null,'PAID-1','paid','payment_review',1000,0,$refund],[2,1,null,'PAID-2','paid','payment_review',1000,0,$profile],[3,2,1,'FOREIGN-3','paid','payment_review',1000,0,$refund],[4,1,null,'SETTLED-4','refunded','refunded',1000,1000,$refund],[5,1,null,'UNVERIFIED-5','awaiting_payment','payment_review',0,0,$profile],[6,1,null,'BOOKING-6','paid','payment_review',1000,0,[]]] as $row){
    $row[8]=json_encode($row[8],JSON_THROW_ON_ERROR);$q->execute([...$row,$sqlTime,$sqlTime]);
}
$q=$pdo->prepare('INSERT INTO reward_issuances VALUES(?,?,1,1,?,?,?,?,?)');
foreach([[1,1,10,10,'issued',1,$future],[2,2,10,10,'issued',1,$future],[3,1,10,10,'claimed',1,$future],[4,1,10,10,'issued',1,$overdue],[5,1,20,20,'issued',1,$future],[6,1,30,10,'issued',1,$future]] as [$id,$uid,$campaign,$merchant,$state,$quantity,$expires]){
    $q->execute([$id,$uid,$campaign,$merchant,$state,$quantity,$expires->format('Y-m-d H:i:s')]);
}

$before=(int)$pdo->query('SELECT total_changes()')->fetchColumn();
$brief=vp3_agent_catch_up_v1($pdo,$user);
expect(count($brief['items'])===3&&str_starts_with($brief['items'][0]['id'],'calendar-conflict:')&&array_slice(ids($brief),1)===['reminder:1','order:1'],'calendar, reminder and seller priorities share one three-item budget');
expect($GLOBALS['briefCalendarIncludesHomeServer']===false,'calendar briefing excludes paired remote calls and observation writes');
expect($brief['items'][1]['url']==='/vp3/chat.php?agent=system&conversation_id=50','reminder links to an owned system Chat thread');
expect(!str_contains(json_encode($brief,JSON_THROW_ON_ERROR),'PRIVATE REFUND TEXT'),'customer free-text refund reasons remain private');
expect(ids($brief)===ids(vp3_agent_catch_up_v1($pdo,$user)),'stable current-source item identifiers and ordering');
$commerce=vp3_agent_catch_up_v1($pdo,$user,'commerce');
expect(ids($commerce)===['order:1','order:2','campaign-journey:100'],'Commerce uses owner state, dedupes the same order and groups a production journey');
expect(!isset($commerce['coverage']['calendar']),'unselected sources are not in coverage');
$candidates=vp3_catch_up_candidates_v1($pdo,$user,now:$now);
expect(array_slice(ids($candidates),0,3)===ids($brief)&&count($candidates['items'])>3
    &&$candidates['source_kinds']['task:1']==='tasks'&&$candidates['source_kinds']['campaign-journey:100']==='campaigns',
    'Chat and Initiative share current candidates before the Chat presentation budget');
$initiativeEvidence=vp3_initiative_evidence_v1($pdo,$user,$now);
expect(!array_diff(['reminder:1','task:1','task:6','order:1','order:2','campaign-journey:100','reward:1'],array_keys($initiativeEvidence))
    &&$initiativeEvidence['task:1']['kind']==='task'&&$initiativeEvidence['order:1']['kind']==='order'
    &&$initiativeEvidence['campaign-journey:100']['kind']==='campaign'&&$initiativeEvidence['reward:1']['kind']==='reward',
    'independent reminder, task, commerce, campaign and reward work remains available below the top three');
$laterEvidence=vp3_initiative_evidence_v1($pdo,$user,$now->modify('+15 seconds'));
expect(array_column($initiativeEvidence,'revision','ref')===array_column($laterEvidence,'revision','ref')
    &&!str_contains(json_encode($initiativeEvidence,JSON_THROW_ON_ERROR),'PRIVATE REFUND TEXT')
    &&!str_contains(json_encode($initiativeEvidence,JSON_THROW_ON_ERROR),'_source_revision'),
    'unchanged evidence keeps stable source revisions across polling and excludes private source metadata');
$otherEvidence=vp3_initiative_evidence_v1($pdo,['id'=>2],$now);
expect(isset($otherEvidence['reminder:3'],$otherEvidence['task:5'])
    &&!array_intersect(array_keys($initiativeEvidence),array_keys($otherEvidence)),
    'shared Initiative collection rechecks the live owner and isolates another account');
$idle=['last_meaningful_at'=>$now->modify('-31 minutes')->format('Y-m-d H:i:s')];
$initiative=['state'=>'off'];
$foreground=vp3_cognitive_presentation_live_context_v510($user,0,50,$idle,$brief,false,$now,$initiative);
expect($foreground['state']==='current'&&$foreground['opening']&&$foreground['initiative']===$initiative
    &&$foreground['attention']['title']===$brief['items'][0]['title']
    &&$foreground['attention']['key']===vp3_working_context_key_v1(1,0,50,$brief['items'][0])
    &&array_keys($foreground['attention'])===['key','title','summary','action_label','href'],
    'foreground Chat projects only the winning verified owner record and its exact follow-up key');
$commerceForeground=vp3_cognitive_presentation_live_context_v510($user,0,50,$idle,$commerce,false,$now,$initiative);
expect($commerceForeground['opening']&&$commerceForeground['attention']['title']==='Order PAID-1'
    &&!str_contains(json_encode($commerceForeground,JSON_THROW_ON_ERROR),'PRIVATE REFUND TEXT'),
    'a verified commerce priority can open an idle Chat without exposing customer text');
expect(!vp3_cognitive_presentation_live_context_v510($user,0,50,$idle,$brief,true,$now,$initiative)['opening']
    &&!vp3_cognitive_presentation_live_context_v510($user,0,50,[],$brief,false,$now,$initiative)['opening']
    &&!vp3_cognitive_presentation_live_context_v510($user,0,50,['last_meaningful_at'=>$sqlTime],$brief,false,$now,$initiative)['opening'],
    'working, unverified idle or recent activity can show a suggestion without an opening');
$checked=vp3_cognitive_presentation_live_context_v510($user,0,50,$idle,['items'=>[],'coverage'=>['calendar'=>'ready']],false,$now,$initiative);
$limited=vp3_cognitive_presentation_live_context_v510($user,0,50,$idle,['items'=>[],'coverage'=>['calendar'=>'ready','tasks'=>'limited']],false,$now,$initiative);
$missing=vp3_cognitive_presentation_live_context_v510($user,0,50,$idle,['items'=>[],'coverage'=>['calendar'=>'ready','tasks'=>'unavailable']],false,$now,$initiative);
expect($checked===['state'=>'quiet','attention'=>null,'opening'=>false,'initiative'=>$initiative]
    &&$limited['state']==='unavailable'&&$missing['state']==='unavailable'&&!$missing['opening'],
    'an empty foreground projection distinguishes verified quiet from incomplete source checks');
expect(ids(['items'=>vp3_catch_up_rewards_v1($pdo,$user,$now)[1]])===['reward:1'],'only current, unexpired holder rewards from enabled merchants are surfaced');
$taskRows=vp3_catch_up_tasks_v1($pdo,$user,user_agent_principal_v236($user,null),$now)[1];
$taskLinks=array_column($taskRows,'url','id');
expect(count($taskLinks)===2&&isset($taskLinks['task:1'])&&$taskLinks['task:6']==='/vp3/meeting.php?meeting=meeting-42&review=1','due open tasks and approved follow-ups reuse canonical records and source links');
$named=vp3_agent_catch_up_v1($pdo,$user,'commerce',7);
expect($named['items']===[]&&array_unique(array_values($named['coverage']))===['forbidden'],'named Agent Commerce scope is explicitly blocked');
$namedTaskRows=vp3_catch_up_tasks_v1($pdo,$user,user_agent_principal_v236($user,['id'=>7]),$now)[1];
expect(array_column($namedTaskRows,'id')===['task:2'],'named Agent tasks honor scope and per-record policy');
expect(blocked(fn()=>vp3_agent_catch_up_v1($pdo,$user,'all',55))&&blocked(fn()=>vp3_agent_catch_up_v1($pdo,['id'=>3])),'foreign Agent and inactive owner fail closed');
$GLOBALS['VP3_PARTICIPANT_RESOURCE_SCOPE_V1']=['participant'=>1];
expect(blocked(fn()=>vp3_agent_catch_up_v1($pdo,$user)),'participant view cannot inherit owner briefing access');
unset($GLOBALS['VP3_PARTICIPANT_RESOURCE_SCOPE_V1']);
expect((int)$pdo->query('SELECT total_changes()')->fetchColumn()===$before,'brief reads do not change any source, receipt or delivery record');
$originalReminder=array_values(array_filter($candidates['items'],static fn(array $row):bool=>$row['id']==='reminder:1'))[0];
$originalReference=vp3_working_context_key_v1(1,0,50,$originalReminder);
$pdo->exec('SAVEPOINT source_revisions');
$pdo->exec('UPDATE agent_reminders_v1 SET revision=revision+1 WHERE id=1');
$changedCandidates=vp3_catch_up_candidates_v1($pdo,$user,now:$now);
$changedReminder=array_values(array_filter($changedCandidates['items'],static fn(array $row):bool=>$row['id']==='reminder:1'))[0];
$changedEvidence=vp3_initiative_evidence_v1($pdo,$user,$now);
expect($changedReminder['source_revision']===$originalReminder['source_revision']
    &&vp3_working_context_key_v1(1,0,50,$changedReminder)===$originalReference,
    'delivery bookkeeping does not invalidate a still-current reminder occurrence');
$pdo->exec("UPDATE agent_reminders_v1 SET delivery='notification' WHERE id=1");
$changedCandidates=vp3_catch_up_candidates_v1($pdo,$user,now:$now);
$changedReminder=array_values(array_filter($changedCandidates['items'],static fn(array $row):bool=>$row['id']==='reminder:1'))[0];
$changedEvidence=vp3_initiative_evidence_v1($pdo,$user,$now);
expect($changedReminder['title']===$originalReminder['title']&&$changedReminder['reason']===$originalReminder['reason']
    &&$changedReminder['source_revision']!==$originalReminder['source_revision']
    &&vp3_working_context_key_v1(1,0,50,$changedReminder)!==$originalReference
    &&$changedEvidence['reminder:1']['revision']!==$initiativeEvidence['reminder:1']['revision'],
    'a meaningful reminder delivery change fences Chat and queued work even when its summary is unchanged');
$pdo->exec("UPDATE agent_memory_items SET metadata_json=json_set(metadata_json,'$.task_status','in_progress') WHERE id=1;
    UPDATE agent_commerce_orders_v800 SET amount_paid_cents=1100 WHERE id=1");
$changedEvidence=vp3_initiative_evidence_v1($pdo,$user,$now);
expect($changedEvidence['task:1']['revision']!==$initiativeEvidence['task:1']['revision']
    &&$changedEvidence['order:1']['revision']!==$initiativeEvidence['order:1']['revision'],
    'task state and verified payment changes fence preparation even within the same timestamp');
$reminderInsert=$pdo->prepare('INSERT INTO agent_reminders_v1(id,owner_user_id,title,timezone,start_local,recurrence,delivery,next_at,status,conversation_id,created_at,updated_at) VALUES(?,1,?,\'UTC\',?,\'once\',\'chat\',?,\'active\',50,?,?)');
for($i=10;$i<16;$i++)$reminderInsert->execute([$i,'Earlier reminder '.$i,$overdue->format('Y-m-d H:i:s'),reminder_utc_v1($now->modify('-3 minutes')),$sqlTime,$sqlTime]);
$boundedEvidence=vp3_initiative_evidence_v1($pdo,$user,$now);
$coverage=[];
$selectedEvidence=vp3_initiative_evidence_v1($pdo,$user,$now,false,[],$coverage,['reminder:1']);
expect(count(array_filter($boundedEvidence,static fn(array $row):bool=>$row['kind']==='reminder'))===4
    &&!isset($boundedEvidence['reminder:1'])&&isset($selectedEvidence['reminder:1'])&&$coverage['reminders']==='ready',
    'planning is bounded per domain while exact source revalidation survives unrelated higher-ranked work');
$pdo->exec('ROLLBACK TO source_revisions; RELEASE source_revisions');
$pdo->exec('INSERT INTO chat_conversations VALUES(52,1,7); UPDATE agent_reminders_v1 SET conversation_id=52 WHERE id=1');
$namedReminders=vp3_catch_up_reminders_v1($pdo,$user,user_agent_principal_v236($user,['id'=>7]),$now)[1];
expect($namedReminders[0]['url']==='/vp3/chat.php?agent=7&conversation_id=52','named Agent reminder links use the Chat Agent selector');
$pdo->exec('DROP TABLE reward_issuances');
expect(vp3_agent_catch_up_v1($pdo,$user,'commerce')['coverage']['rewards']==='unavailable','missing source remains explicitly unavailable');

// A fresh owner workspace with the same records the domain services actually read.
require $root.'/tests/fixtures/profile-public-authority-pa1.php';
require $root.'/tests/fixtures/workflow-agent-schema-v1.php';
require_once $root.'/includes/cloud-missions-v1.php';
$pdo=$GLOBALS['pdo']=new class('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]) extends PDO{
    public function prepare(string $query,array $options=[]): PDOStatement|false{return parent::prepare(str_replace('INSERT IGNORE','INSERT OR IGNORE',$query),$options);}
};
workflow_agent_fixture_v1($pdo);
$pdo->exec('DROP TABLE users'); // Replace the workflow fixture's minimal identity rows with the Profile fixture's full owner records.
profile_public_authority_fixture_pa1($pdo);
cloud_mission_schema_v1($pdo);
reminder_schema_v1($pdo);
vp3_profile_call_ensure_schema_pa3c($pdo);
vp3_profile_call_activity_ensure_schema_pa3c($pdo);
$pdo->exec("ALTER TABLE agent_memory_items ADD COLUMN user_agent_id INTEGER;
    CREATE TABLE chat_conversations(id INTEGER PRIMARY KEY,user_id INTEGER,user_agent_id INTEGER);
    INSERT INTO chat_conversations VALUES(50,1,NULL);
    CREATE TABLE agent_workflow_run_dependencies(id INTEGER PRIMARY KEY,owner_user_id INTEGER,run_id INTEGER,depends_on_run_id INTEGER);
    INSERT INTO agent_workflow_run_dependencies VALUES(1,1,100,101);
    CREATE TABLE artist_transcript_sessions_v172(id INTEGER PRIMARY KEY,created_by_user_id INTEGER,conversation_id INTEGER,status TEXT,metadata_json TEXT,discarded_at TEXT);
    INSERT INTO profile_visit_sessions(id,owner_user_id,session_key) VALUES(31,1,'private-browser-session');
    INSERT INTO profile_agent_conversations(id,owner_user_id,profile_agent_id,profile_session_id) VALUES(32,1,7,31)");
fixture_memory_scope($pdo);
$now=new DateTimeImmutable('now',new DateTimeZone('UTC'));
$sqlTime=$now->format('Y-m-d H:i:s');
$mission=cloud_mission_uuid_v1('catch-up-fixture-blocked-mission');
$pdo->prepare("INSERT INTO agent_cloud_missions_v1(mission_id,owner_user_id,agent_id,request_id,request_hash,run_id,config_json,created_at)
    VALUES(?,1,0,'catch-up-fixture','fixture',100,'{}',?)")->execute([$mission,$sqlTime]);
$pdo->prepare("INSERT INTO agent_workflow_runs(id,owner_user_id,agent_id,source_kind,source_key,execution_target,title,status,updated_at)
    VALUES(100,1,NULL,'cloud_mission',?,'cloud','Prepare launch research','approved',?),
          (101,1,NULL,'agent_next_action','','cloud','Prerequisite workflow','executing',?)")->execute([$mission,$sqlTime,$sqlTime]);

$credential=str_repeat('a',64);
$pdo->beginTransaction();
vp3_profile_agent_conversation_bind_v1($pdo,['id'=>32,'owner_user_id'=>1,'profile_agent_id'=>7,'profile_session_id'=>31],
    ['contract'=>'vp3.profile-conversation-authority.v1','transport'=>'native','owner_user_id'=>1,'visitor_user_id'=>0,'credential_hash'=>$credential]);
$pdo->commit();
$authority=vp3_profile_call_context_pa3c($pdo,1,32)['snapshot'];
$callPublicId=str_repeat('b',32);
$callTime=$now->modify('-1 hour')->getTimestamp()*1000;
$pdo->prepare("INSERT INTO profile_calls_pa3c(id,owner_user_id,profile_agent_id,profile_session_id,conversation_id,credential_hash,authority_json,public_id,
    room_name,owner_identity,visitor_identity,provider_snapshot,provider_config_fingerprint,mode,offered_by,state,assisted,
    offer_expires_at_ms,accepted_at_ms,created_at_ms,updated_at_ms)
    VALUES(33,1,7,31,32,?,?,?,'private-fixture-room','private-owner','private-visitor','private-provider','fixture','audio','visitor','ended',1,?,?,?,?)")
    ->execute([$credential,json_encode($authority,JSON_THROW_ON_ERROR),$callPublicId,$callTime+60000,$callTime+10000,$callTime,$callTime+600000]);
$pdo->prepare('INSERT INTO profile_call_assistance_pa3c(call_id,transcript_session_id) VALUES(?,34)')->execute([$callPublicId]);
$pdo->prepare("INSERT INTO artist_transcript_sessions_v172 VALUES(34,1,50,'draft',?,NULL)")
    ->execute([json_encode(['source'=>'profile_call_pa3c','profile_call_id'=>$callPublicId],JSON_THROW_ON_ERROR)]);
$q=$pdo->prepare("INSERT INTO agent_memory_items(id,user_id,user_agent_id,subject,metadata_json,is_active,memory_type,last_seen_at) VALUES(?,1,NULL,?,?,1,'task',?)");
foreach([
    [101,'Send the agreed quote',['source_kind'=>'transcription_intelligence','source_session_id'=>34,'created_from_reviewed_item'=>true,'task_status'=>'open','due_at'=>reminder_utc_v1($now->modify('-2 hours'))]],
    [102,'Review the draft',['task_status'=>'open','due_at'=>reminder_utc_v1($now->modify('-1 hour'))]],
] as [$id,$title,$metadata])$q->execute([$id,$title,json_encode($metadata,JSON_THROW_ON_ERROR),$sqlTime]);
$calendarStart=static function(string $offset)use($now): void{
    $start=$now->modify($offset);
    $GLOBALS['calendar_rows'][1]=[['id'=>55,'title'=>'Partner meeting','status'=>'active','kind'=>'event','occurrence_id'=>'event:55',
        'start_at_utc'=>$start->format('Y-m-d H:i:s'),'end_at_utc'=>$start->modify('+30 minutes')->format('Y-m-d H:i:s')]];
};
$calendarStart('+10 minutes');
$before=(int)$pdo->query('SELECT total_changes()')->fetchColumn();
$pdo->exec('PRAGMA query_only=ON');
$brief=vp3_agent_catch_up_v1($pdo,$user,'office');
expect(ids($brief)===['calendar:event:55','mission:'.$mission,'task:101'],'a meeting about to start, blocked Mission and reviewed Profile call share the same ranking');
expect(array_unique(array_values(array_diff_key($brief['coverage'],['meeting_prep'=>true])))===['ready']
    &&$brief['coverage']['meeting_prep']==='unavailable','office context stays read-only and reports missing meeting continuity separately');
expect($brief['items'][1]['status']==='blocked'&&$brief['items'][1]['url']==='/vp3/chat.php?agent=system&mission='.$mission,
    'the blocked Mission points to its exact canonical owner Chat assignment');
expect($brief['items'][2]['source_label']==='Profile call follow-up'&&$brief['items'][2]['url']==='/vp3/artist-listening.php?session=34'
    &&!str_contains(json_encode($brief,JSON_THROW_ON_ERROR),'private-'),'the reviewed task links to the exact owned recording without private call bindings');
$workingEvidence=vp3_initiative_evidence_v1($pdo,$user,$now);
expect(isset($workingEvidence['mission:'.$mission],$workingEvidence['task:101'],$workingEvidence['task:102'])
    &&$workingEvidence['task:101']['kind']==='profile_call'
    &&count(array_filter($workingEvidence,static fn(array $row):bool=>$row['ref']==='task:101'))===1
    &&!str_contains(json_encode($workingEvidence,JSON_THROW_ON_ERROR),'private-'),
    'the same authorized Mission and reviewed call task reach Initiative with one record per situation and no private call bindings');
$attention=vp3_cognitive_presentation_working_attention_v510($brief['items'][0]);
expect(($attention['type']??null)==='working_attention'&&$attention['title']===$brief['items'][0]['title']
    &&$attention['summary']===$brief['items'][0]['reason']&&$attention['href']===$brief['items'][0]['url']
    &&!array_key_exists('priority',$attention)&&!array_key_exists('time',$attention),
    'the owner attention presentation picks the same winning evidence without exposing internal ranking');
$previewNow=new DateTimeImmutable('2026-11-04T19:00:00Z');
$previewState=['last_meaningful_at'=>'2026-11-04 18:29:00'];
$prep=['items'=>[['id'=>'meeting-prep:fixture','title'=>'Private follow-up','status'=>'open','starts_at'=>'2026-11-04T19:15:00Z']],
    'coverage'=>['meeting_prep'=>'ready']];
expect(vp3_cognitive_presentation_greeting_preview_v510($previewState,$prep,false,$previewNow)
    ===['decision'=>'would_mention','reason'=>'linked_meeting_followup'],
    'after a quiet interval a verified linked follow-up yields a preview decision without source content');
expect(vp3_cognitive_presentation_greeting_preview_v510(['last_meaningful_at'=>'2026-11-04 18:31:00'],$prep,false,$previewNow)['reason']==='recent_interaction'
    &&vp3_cognitive_presentation_greeting_preview_v510($previewState,$prep,true,$previewNow)['reason']==='agent_busy',
    'recent interaction or active Agent work keeps a greeting quiet');
expect(vp3_cognitive_presentation_greeting_preview_v510($previewState,['items'=>$brief['items'],'coverage'=>['meeting_prep'=>'ready']],false,$previewNow)['reason']==='no_candidate'
    &&vp3_cognitive_presentation_greeting_preview_v510($previewState,$prep,false,$previewNow->modify('+15 minutes'))['reason']==='no_candidate'
    &&vp3_cognitive_presentation_greeting_preview_v510($previewState,null,false,$previewNow)['reason']==='source_unavailable',
    'ordinary priorities, expired meetings and unavailable data do not trigger this greeting experiment');
$chat=vp3_capability_chat_v1($pdo,$user,user_agent_principal_v236($user,null),'What should I focus on right now?',[],null,[],
    static fn()=>throw new RuntimeException('An explicit catch-up request must not invoke inference.'));
expect($chat['handled']&&array_column($chat['sources'],'url')===array_column($brief['items'],'url')
    &&$chat['tool_receipt']['capability']==='brief.attention.read'&&!$chat['tool_receipt']['changes_applied'],
    'the explicit Chat request uses the same ordered evidence and stays read only');
$current=vp3_agent_catch_up_v1($pdo,$user);
foreach([
    'What did I miss while I was away?'=>'verified record of what changed while you were away',
    'Has anything changed since this morning?'=>'verified comparison for that time window',
    'What needs my attention before my next meeting?'=>'next meeting’s start time',
] as $request=>$limit){
    $chat=vp3_capability_chat_v1($pdo,$user,user_agent_principal_v236($user,null),$request,[],null,[],
        static fn()=>throw new RuntimeException('A natural catch-up request must not invoke inference.'));
    expect($chat['handled']&&array_column($chat['sources'],'url')===array_column($current['items'],'url')
        &&str_contains($chat['answer'],$limit)&&str_contains($chat['answer'],'what needs your attention now')
        &&$chat['tool_receipt']['capability']==='brief.attention.read'&&!$chat['tool_receipt']['changes_applied']&&$chat['actions']===[],
        'natural catch-up shows the current authorized records and qualifies the requested time scope: '.$request);
}
$calendarStart('+60 minutes');
$brief=vp3_agent_catch_up_v1($pdo,$user,'office');
expect(ids($brief)===['mission:'.$mission,'task:101','task:102'],'the Mission leads outside the meeting attention window and the call follow-up consumes only one slot');
expect(vp3_agent_catch_up_v1($pdo,['id'=>2],'office')['items']===[],'account switching does not reuse the first owner’s situation');
$system=user_agent_principal_v236($user,null);
$all=vp3_agent_catch_up_v1($pdo,$user,'all');
$missionItem=$all['items'][0];
$callItem=$all['items'][1];
$missionRef=vp3_working_context_key_v1(1,0,50,$missionItem);
$callRef=vp3_working_context_key_v1(1,0,50,$callItem);
expect(vp3_working_context_request_v1('Please help me with that.',$missionRef)===$missionRef
    &&vp3_working_context_request_v1('Send an email',$missionRef)===null
    &&vp3_working_context_request_v1('Help me with that',[])==='',
    'a reference is used for an explicit contextual follow-up only');
$follow=vp3_working_context_chat_v1($pdo,$user,$system,50,$callRef);
expect($follow['handled']===false&&$follow['answer']===''&&$follow['working_context']['reference']===$callRef,
    'a current working-context follow-up continues to the main Agent rather than returning a title/reason template');
expect(str_contains((string)vp3_working_context_model_item_v1($pdo,$user,50,$callRef)['text'],$callItem['title'])
    &&vp3_working_context_model_item_v1($pdo,['id'=>2],50,$callRef)===null,
    'model context reconstructs only the exact current owner-authorized source');
expect($follow['tool_receipt']['status']==='read_complete'&&!$follow['tool_receipt']['changes_applied']
    &&array_column($follow['sources'],'source')===['agent-catch-up:'.$callItem['id']]
    &&!str_contains($follow['answer'],$missionItem['title']),
    'the exact Profile call follow-up stays selected when a Mission ranks above it');
$calendarStart('+10 minutes');
$follow=vp3_working_context_chat_v1($pdo,$user,$system,50,$missionRef);
expect(array_column($follow['sources'],'source')===['agent-catch-up:mission:'.$mission]
    &&!str_contains($follow['answer'],'Partner meeting'),
    'a new leading calendar item does not change which Mission the owner asked about');
$changedItem=array_replace($missionItem,['reason'=>'Earlier stale source state']);
$staleRef=vp3_working_context_key_v1(1,0,50,$changedItem);
foreach([
    vp3_working_context_chat_v1($pdo,$user,$system,50,$staleRef),
    vp3_working_context_chat_v1($pdo,$user,$system,51,$missionRef),
    vp3_working_context_chat_v1($pdo,['id'=>2],user_agent_principal_v236(['id'=>2],null),50,$missionRef),
] as $unavailable){
    expect($unavailable['tool_receipt']['status']!=='read_complete'&&$unavailable['sources']===[],
        'stale, wrong Chat and wrong account references reveal no candidate or substitute');
}

expect((int)$pdo->query('SELECT total_changes()')->fetchColumn()===$before,'cross-source context does not acknowledge, schedule or mutate records');
$pdo->exec('PRAGMA query_only=OFF');
$pdo->exec('SAVEPOINT reviewed_task_housekeeping');
$originalTask=array_values(array_filter(vp3_catch_up_candidates_v1($pdo,$user,now:$now)['items'],static fn(array $row):bool=>$row['id']==='task:101'))[0];
$pdo->prepare('UPDATE agent_memory_items SET last_seen_at=? WHERE id=101')->execute([$now->modify('-1 minute')->format('Y-m-d H:i:s')]);
$seenTask=array_values(array_filter(vp3_catch_up_candidates_v1($pdo,$user,now:$now)['items'],static fn(array $row):bool=>$row['id']==='task:101'))[0];
expect($seenTask['source_updated_at']!==$originalTask['source_updated_at']
    &&$seenTask['source_revision']===$originalTask['source_revision']
    &&vp3_working_context_key_v1(1,0,50,$seenTask)===vp3_working_context_key_v1(1,0,50,$originalTask),
    'reviewed Profile call task housekeeping updates presentation time without reopening unchanged work or changing its exact reference');
$pdo->exec('ROLLBACK TO reviewed_task_housekeeping; RELEASE reviewed_task_housekeeping');
$pdo->exec('SAVEPOINT active_mission_clock');
$pdo->prepare("UPDATE agent_workflow_runs SET status='executing',updated_at=? WHERE id=100")
    ->execute([$now->modify('-30 seconds')->format('Y-m-d H:i:s')]);
$activeEvidence=vp3_initiative_evidence_v1($pdo,$user,$now);
$pdo->prepare('UPDATE agent_workflow_runs SET updated_at=? WHERE id=100')
    ->execute([$now->modify('-15 seconds')->format('Y-m-d H:i:s')]);
$activeLater=vp3_initiative_evidence_v1($pdo,$user,$now->modify('+15 seconds'));
expect($activeEvidence['mission:'.$mission]['revision']===$activeLater['mission:'.$mission]['revision']
    &&$activeLater['mission:'.$mission]['detail']==='A Mission already owns this work.'
    &&!in_array('mission:'.$mission,ids(vp3_agent_catch_up_v1($pdo,$user)),true),
    'active Missions remain context for distinct preparation without lease timestamps repeatedly creating new work');
$pdo->exec('ROLLBACK TO active_mission_clock; RELEASE active_mission_clock');
$pdo->exec('DROP TABLE profile_calls_pa3c');
$calendarStart('+10 minutes');
$brief=vp3_agent_catch_up_v1($pdo,$user,'office');
expect($brief['coverage']['profile_calls']==='unavailable'&&$brief['coverage']['missions']==='ready'&&$brief['coverage']['calendar']==='ready'
    &&ids($brief)===['calendar:event:55','mission:'.$mission,'task:101']&&$brief['items'][2]['source_label']==='Agent Brain tasks',
    'a Profile call source outage preserves the meeting, Mission and independently authorized due task');
echo "AGENT_CATCH_UP_V1=PASS\n";
