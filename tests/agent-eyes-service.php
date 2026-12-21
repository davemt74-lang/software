<?php
declare(strict_types=1);
// Actual participant lookup, event ingress/dedupe, and Agent Eyes service over SQLite.
$pdo=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$pdo->sqliteCreateFunction('UTC_TIMESTAMP',fn()=>gmdate('Y-m-d H:i:s'));
function db():PDO{return $GLOBALS['pdo'];}
function table_exists(string $name):bool{$q=db()->prepare("SELECT name FROM sqlite_master WHERE type='table' AND name=?");$q->execute([$name]);return (bool)$q->fetchColumn();}
function column_exists(string $table,string $column):bool{foreach(db()->query('PRAGMA table_info('.$table.')') as $row)if($row['name']===$column)return true;return false;}
$memories=[];
function agent_brain_v122_upsert_system_memory($user,$type,$subject,$text,$metadata,$confidence):void{$scope=vp3_agent_memory_scope_current_v410($user);$GLOBALS['memories'][$user['id'].':'.$subject]=compact('type','text','metadata','confidence','scope');}
function user_agent_get_v236(PDO $pdo,int $owner,int $id): ?array
{
    $q=$pdo->prepare('SELECT * FROM user_agents WHERE id=? AND user_id=?');$q->execute([$id,$owner]);
    return $q->fetch()?:null;
}
$pdo->exec("CREATE TABLE studio_participants(id INTEGER PRIMARY KEY,owner_user_id INTEGER,display_name TEXT,is_active INTEGER,recognition_consent INTEGER,local_visual_consent INTEGER DEFAULT 0,local_visual_consent_revision CHAR(32) DEFAULT '',local_voice_consent INTEGER DEFAULT 0,local_voice_consent_revision CHAR(32) DEFAULT '');INSERT INTO studio_participants(id,owner_user_id,display_name,is_active,recognition_consent) VALUES(7,1,'David',1,1),(8,2,'Other owner',1,1),(9,1,'Revoked',1,0),(10,1,'Inactive',0,1); UPDATE studio_participants SET local_visual_consent=1, local_visual_consent_revision='aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', local_voice_consent=1, local_voice_consent_revision='bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb' WHERE id IN (7,8,10)");
$pdo->exec("CREATE TABLE agent_event_inbox(id INTEGER PRIMARY KEY AUTOINCREMENT,event_uuid TEXT UNIQUE,owner_user_id INTEGER,source TEXT,event_type TEXT,schema_version INTEGER DEFAULT 1,external_event_id TEXT,dedupe_hash TEXT,verification_status TEXT,verification_key_id TEXT,processing_status TEXT DEFAULT 'accepted',occurred_at TEXT,received_at TEXT DEFAULT CURRENT_TIMESTAMP,processing_started_at TEXT,processed_at TEXT,replay_count INTEGER DEFAULT 0,correlation_id TEXT,causation_id TEXT,payload_json TEXT,linked_run_id INTEGER,last_error_code TEXT DEFAULT '',last_error_message TEXT DEFAULT '',UNIQUE(owner_user_id,dedupe_hash))");
require dirname(__DIR__).'/includes/agent-event-infrastructure-v1920.php';
require dirname(__DIR__).'/includes/agent-eyes.php';
$checks=0;function check(bool $ok,string $name):void{$GLOBALS['checks']++;if(!$ok)throw new RuntimeException($name);echo 'PASS '.$name."\n";}
function rejects(callable $fn,string $name):void{try{$fn();}catch(RuntimeException $e){check(true,$name);return;}throw new LogicException($name);}
$event=['event_id'=>'11111111-1111-4111-8111-111111111111','session_id'=>'22222222-2222-4222-8222-222222222222','track_id'=>'33333333-3333-4333-8333-333333333333','event_type'=>'arrival','participant_id'=>'7','display_name'=>'Spoofed admin','identity_source'=>'local_visual_similarity','authentication_authority'=>false];$user=['id'=>1];
$result=vp3_eyes_record($pdo,$user,$event);check($result['event']['display_name']==='David','name resolved from existing owned participant');
check($result['event']['identity_source']==='browser_reported_visual_similarity'&&!$result['event']['authentication_authority'],'visual match cannot become authentication');
$forged=vp3_eyes_event($pdo,$user,array_replace($event,['identity_source'=>'verified']));check($forged['participant_id']===0&&!$forged['authentication_authority'],'unsupported identity sources stay unidentified');
$duplicate=vp3_eyes_record($pdo,$user,$event);check($duplicate['duplicate']&&$duplicate['stored_id']===$result['stored_id'],'lost response retry writes one canonical event');
check(count($memories)===1,'retry updates one existing Brain memory');
check(str_contains(array_values($memories)[0]['text'],'Provisional'),'Brain summary preserves provisional evidence');
check($pdo->query('SELECT processing_status FROM agent_event_inbox')->fetchColumn()==='processed','presence cannot accidentally trigger a generic event action');
rejects(fn()=>vp3_eyes_record($pdo,$user,array_replace($event,['participant_id'=>8])),'foreign owner participant rejected');
foreach([9,10] as $id){$e=vp3_eyes_event($pdo,$user,array_replace($event,['participant_id'=>$id]));check($e['participant_id']===0&&$e['display_name']==='Unidentified participant','revoked/inactive profile becomes unknown');}
foreach(['embedding','photo','audio','frame','token'] as $field)rejects(fn()=>vp3_eyes_event($pdo,$user,$event+[$field=>'not allowed']),'rejects unsupported '.$field);
rejects(fn()=>vp3_eyes_event($pdo,$user,array_replace($event,['authentication_authority'=>true])),'identity authority escalation rejected');
rejects(fn()=>vp3_eyes_event($pdo,$user,array_replace($event,['event_type'=>'execute_action'])),'arbitrary event action rejected');
rejects(fn()=>vp3_eyes_event($pdo,$user,array_replace($event,['track_id'=>'<script>'])),'invalid track reference rejected');
$unknown=vp3_eyes_event($pdo,$user,array_replace($event,['participant_id'=>'','display_name'=>'Pretend owner']));check($unknown['display_name']==='Unidentified participant','unidentified label cannot become a named identity');
check((int)$pdo->query('SELECT COUNT(*) FROM agent_event_inbox')->fetchColumn()===1,'rejected payloads do not write events');
$other=vp3_eyes_record($pdo,['id'=>2],array_replace($event,['participant_id'=>8]));
check(count(vp3_eyes_recent($pdo,$user))===1,'Brain timeline stays owner scoped');
check(vp3_eyes_recent($pdo,$user)[0]['payload']['display_name']==='David','timeline uses canonical event payload');
$intro=vp3_eyes_event($pdo,$user,array_replace($event,['participant_id'=>9,'identity_source'=>'self_introduction','display_name'=>'Spoofed label']));
check($intro['display_name']==='Revoked'&&$intro['identity_source']==='browser_reported_self_introduction','introduced name uses canonical owned record without granting visual consent');
check(str_contains($intro['summary'],'Self-introduced')&&!$intro['authentication_authority'],'introduced name is conversational evidence only');
rejects(fn()=>vp3_eyes_event($pdo,$user,array_replace($event,['participant_id'=>8,'identity_source'=>'self_introduction'])),'self introduction cannot cross owner boundary');
$inactive=vp3_eyes_event($pdo,$user,array_replace($event,['participant_id'=>10,'identity_source'=>'self_introduction']));check($inactive['participant_id']===0,'inactive introduced participant stays unknown');
echo "AGENT_EYES_SERVICE=PASS ($checks cases)\n";
require dirname(__DIR__).'/includes/voice-speaker-context.php';
$hint=['source'=>'local_voice_similarity','confidence'=>0.95,'participant_id'=>7,'display_name'=>'Pretend admin','authentication_authority'=>false,'embedding'=>[1,2,3]];
$safe=vp3_voice_speaker_context($pdo,$user,$hint);check($safe['display_name']==='David'&&!$safe['identity_verified'],'voice hint resolves canonical name without declaring verified identity');
check(!isset($safe['embedding']),'voice features cannot enter inference context');
foreach([8,9,10] as $id)check(vp3_voice_speaker_context($pdo,$user,array_replace($hint,['participant_id'=>$id]))===null,'foreign revoked or inactive voice name excluded');
check(vp3_voice_speaker_context($pdo,$user,array_replace($hint,['authentication_authority'=>true]))===null,'voice match cannot acquire account authority');
foreach(['attribution_corrected','participant_updated','recognition_forgotten'] as $type){$safe=vp3_eyes_event($pdo,$user,array_replace($event,['event_type'=>$type,'identity_source'=>'manual_correction','participant_id'=>9]));check($safe['display_name']==='Revoked'&&$safe['identity_source']==='owner_reported_correction','owner correction event preserves canonical name without recognition consent');}
echo "VOICE_SPEAKER_CONTEXT=PASS\n";

$pdo->exec("CREATE TABLE user_agents(id INTEGER PRIMARY KEY,user_id INTEGER,is_active INTEGER);
    INSERT INTO user_agents VALUES(7,1,1),(8,1,0);
    CREATE TABLE chat_conversations(id INTEGER PRIMARY KEY,user_id INTEGER,user_agent_id INTEGER);
    INSERT INTO chat_conversations VALUES(42,1,NULL),(43,1,7),(44,2,NULL),(45,1,8)");
$linked=vp3_eyes_event($pdo,$user,$event+['conversation_id'=>42]);
check($linked['conversation_id']===42&&$linked['agent_namespace']==='system','explicit owned Chat context derives the System namespace');
$linked=vp3_eyes_event($pdo,$user,$event+['conversation_id'=>43]);
check($linked['conversation_id']===43&&$linked['agent_namespace']==='agent:7'&&!$linked['authentication_authority'],'named Chat context is server-derived and never identity authority');
foreach([0,-1,'invalid',[],44,45] as $id)rejects(fn()=>vp3_eyes_event($pdo,$user,$event+['conversation_id'=>$id]),'invalid, foreign or inactive Chat context is rejected');
rejects(fn()=>vp3_eyes_event($pdo,$user,$event+['conversation_id'=>43,'agent_namespace'=>'system']),'the client cannot choose a different Agent namespace');
vp3_agent_memory_scope_set_current_v410(1,0);
$linkedEvent=array_replace($event,['event_id'=>'44444444-4444-4444-8444-444444444444','conversation_id'=>43]);
$linked=vp3_eyes_record($pdo,$user,$linkedEvent);
$memory=array_values($memories)[count($memories)-1];
check($memory['scope']===7&&$memory['metadata']['conversation_id']===43,'the linked Eyes memory uses the exact named Agent scope');
check(vp3_agent_memory_scope_current_v410($user)===0,'Eyes memory recording restores the caller scope');
$replayed=vp3_eyes_record($pdo,$user,array_replace($linkedEvent,['conversation_id'=>42]));
check($replayed['duplicate']&&$replayed['event']['conversation_id']===43&&$replayed['event']['agent_namespace']==='agent:7','a retried event retains its original validated Chat association');
echo "AGENT_EYES_CHAT_CONTEXT=PASS\n";

// A delayed camera request must not reopen a capture whose Stop arrived first.
$now=time();
$first=array_replace($linkedEvent,['capture_id'=>'33333333-1111-4111-8111-222222222222',
    'track_id'=>'33333333-1111-4111-8111-333333333333','event_id'=>'33333333-1111-4111-8111-444444444444',
    'observed_at'=>gmdate('Y-m-d\TH:i:s\Z',$now-1)]);
$stop=array_replace($first,['event_id'=>'33333333-1111-4111-8111-555555555555','event_type'=>'departure',
    'capture_ended'=>true,'observed_at'=>gmdate('Y-m-d\TH:i:s\Z',$now)]);
$end=vp3_eyes_record($pdo,$user,$stop,$now);
$count=count($memories);
$late=vp3_eyes_record($pdo,$user,$first,$now);
check($end['visit']['status']==='ended'&&$late['visit']['status']==='ended'&&$late['visit']['ref']===$end['visit']['ref']
    &&count($memories)===$count,'a delayed arrival after Stop cannot create an active visit or new memory');
check(vp3_eyes_visit($pdo,$user,$end['visit']['ref'],43,'agent:7',$now)===null,'the stopped track is unavailable as live evidence');
$next=array_replace($first,['event_id'=>'33333333-1111-4111-8111-666666666666','capture_id'=>'33333333-1111-4111-8111-777777777777']);
$fresh=vp3_eyes_record($pdo,$user,$next,$now);
check($fresh['visit']['status']==='active'&&$fresh['visit']['ref']!==$end['visit']['ref'],'a separately started capture receives its own visit');
echo "AGENT_EYES_CAPTURE_ORDER=PASS\n";
