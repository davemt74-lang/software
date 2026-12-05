<?php
declare(strict_types=1);
// This isolated fixture supplies the application's fixed local URL helper.
function url($path){return $path;}
require dirname(__DIR__).'/includes/agent-task-lists-v1.php';
require dirname(__DIR__).'/includes/agent-memory-scope-v410.php';
require dirname(__DIR__).'/includes/agent-brain-v122.php';
require dirname(__DIR__).'/includes/participant-updates-v1.php';
require dirname(__DIR__).'/includes/participant-conversation-v2.php';
require_once dirname(__DIR__).'/includes/agent-task-controls-v1.php';
$dsn=(string)getenv('VP3_SECTION7_MYSQL_DSN');if(!$dsn)throw new RuntimeException('Explicit task-list fixture DSN required.');
$pdo=new PDO($dsn,'root',(string)getenv('VP3_SECTION7_MYSQL_PASSWORD'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$mode=$argv[1]??'';$name=(string)getenv('VP3_TASK_LIST_FIXTURE_DATABASE');
if($mode===''){$name='tasklists_'.bin2hex(random_bytes(6));$pdo->exec('CREATE DATABASE `'.$name.'`');putenv('VP3_TASK_LIST_FIXTURE_DATABASE='.$name);}
if(!preg_match('/^tasklists_[a-f0-9]{12}$/D',$name))throw new RuntimeException('Invalid fixture database.');$pdo->exec('USE `'.$name.'`');
function db(){return $GLOBALS['pdo'];}function table_exists($t){$q=db()->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?');$q->execute([$t]);return(bool)$q->fetchColumn();}function column_exists($t,$c){$q=db()->prepare('SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=? AND column_name=?');$q->execute([$t,$c]);return(bool)$q->fetchColumn();}
function has_permission(...$a){return true;}function personal_capability_has_v242(...$a){return true;}function knowledge_retrieval_v162_owner_session($u,$p){return $u['id']===($p['owner_user_id']??0);}function agent_brain_schema_ready(){return true;}function agent_brain_normalize($s){return mb_strtolower(trim($s));}function ck($ok,$why){if(!$ok)throw new RuntimeException($why);}
function vp3_capability_live_user_v1($pdo,$u,$p,$ctx,$authority){vp3_task_list_authorize_v1($pdo,$u,$p,(int)($ctx['conversation_id']??0));return $u;}
$u=['id'=>1,'is_active'=>1];$p=['kind'=>'user_agent','owner_user_id'=>1,'agent_id'=>7];$ctx=['conversation_id'=>1];
if($mode==='owner-share'){$input=json_decode((string)getenv('VP3_PARTICIPANT_SETUP_CONFIRM_V2'),true,16,JSON_THROW_ON_ERROR);echo json_encode(vp3_participant_confirm_v2($pdo,$u,$p,$input));exit;}
if($mode==='presence'){vp3_participant_observed_v1($pdo,$u,8,'heard');echo '{}';exit;}
if($mode==='offer'){echo json_encode(vp3_participant_offer_v1($pdo,$u,8));exit;}
if($mode==='shared-add'){$r=vp3_participant_with_scope_v1($pdo,$u,$p,8,true,fn()=>vp3_task_list_execute_v1($pdo,$u,$p,['action'=>'add','list_name'=>'Prep','title'=>'Shared flour'],$ctx));echo json_encode($r);exit;}
if($mode==='manual-control'){echo json_encode(vp3_task_controls_execute_v1($pdo,$u,$p,1,['action'=>'save','kind'=>'task','title'=>'Manual yeast','notes'=>'Canonical concurrent save','priority_rating'=>10,'list_id'=>1,'request_id'=>'mysql-manual-save']));exit;}
if($mode==='daily-bulk'){echo json_encode(vp3_task_controls_execute_v1($pdo,$u,$p,1,json_decode((string)getenv('VP3_TASK_DAILY_BULK_V2'),true,32,JSON_THROW_ON_ERROR)));exit;}
if($mode!==''){$r=vp3_task_list_execute_v1($pdo,$u,$p,$mode==='confirm'?['action'=>'confirm']:['action'=>'add','list_name'=>'Prep','title'=>'Sauce'],$ctx);if($r['tool_receipt']['status']==='failed'){fwrite(STDERR,json_encode($r));exit(1);}echo json_encode($r);exit;}
function workers($mode){$all=[];for($i=0;$i<4;$i++){$pipes=[];$proc=proc_open([PHP_BINARY,__FILE__,$mode],[1=>['pipe','w'],2=>['pipe','w']],$pipes);$all[]=[$proc,$pipes];}$results=[];foreach($all as [$proc,$pipes]){$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);ck(proc_close($proc)===0&&$err==='','Concurrent task worker failed: '.$err);$results[]=json_decode($out,true,32,JSON_THROW_ON_ERROR);}return $results;}
try{
 $pdo->exec("CREATE TABLE users(id INT UNSIGNED PRIMARY KEY,is_active TINYINT) ENGINE=InnoDB;INSERT INTO users VALUES(1,1);CREATE TABLE chat_conversations(id INT PRIMARY KEY,user_id INT,user_agent_id INT);INSERT INTO chat_conversations VALUES(1,1,7);CREATE TABLE chat_messages(id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,conversation_id INT,role VARCHAR(20),context_json LONGTEXT);CREATE TABLE agent_chat_archive(id BIGINT PRIMARY KEY,user_agent_id INT,INDEX idx_agent_archive_agent_created_v410(user_agent_id));CREATE TABLE agent_memory_items(id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,user_id INT UNSIGNED,user_agent_id INT NULL,memory_type VARCHAR(40),subject VARCHAR(190),memory_text LONGTEXT,memory_hash CHAR(40),memory_scope_version INT,source_archive_id BIGINT NULL,confidence FLOAT,occurrence_count INT,first_seen_at DATETIME,last_seen_at DATETIME,is_active TINYINT,metadata_json LONGTEXT,UNIQUE KEY uq_task_hash(user_id,memory_hash),INDEX idx_agent_memory_agent_type_v410(user_agent_id,memory_type),INDEX idx_agent_memory_agent_occurrence_v410(user_agent_id,occurrence_count)) ENGINE=InnoDB");
 vp3_task_lists_schema_v1($pdo);vp3_task_lists_schema_v1($pdo);ck(vp3_task_lists_ready_v1($pdo),'MySQL schema ready.');
 $r=vp3_task_list_execute_v1($pdo,$u,$p,['action'=>'add','list_name'=>'Prep','title'=>'Pizza dough'],$ctx);$q=$pdo->prepare("INSERT INTO chat_messages(conversation_id,role,context_json) VALUES(1,'assistant',?)");$q->execute([json_encode($r)]);
 $results=workers('confirm');ck(count(array_filter($results,fn($r)=>$r['tool_receipt']['changes_applied']))===1,'One of four concurrent confirmations changes records.');
 ck((int)$pdo->query('SELECT COUNT(*) FROM agent_task_lists_v1')->fetchColumn()===1&&(int)$pdo->query('SELECT COUNT(*) FROM agent_memory_items')->fetchColumn()===1&&(int)$pdo->query('SELECT COUNT(*) FROM agent_task_list_items_v1')->fetchColumn()===1,'Concurrent confirms save one list, task and reference.');
 $results=workers('add');ck(count(array_filter($results,fn($r)=>$r['tool_receipt']['changes_applied']))===1&&(int)$pdo->query('SELECT COUNT(*) FROM agent_memory_items')->fetchColumn()===2,'Four concurrent same-item adds save one canonical task.');
 $pdo->exec("CREATE TABLE studio_participants(id BIGINT PRIMARY KEY,owner_user_id INT UNSIGNED,display_name VARCHAR(120),is_active TINYINT,recognition_consent TINYINT,local_visual_consent INTEGER DEFAULT 0,local_visual_consent_revision CHAR(32) DEFAULT '',local_voice_consent INTEGER DEFAULT 0,local_voice_consent_revision CHAR(32) DEFAULT ''); INSERT INTO studio_participants(id,owner_user_id,display_name,is_active,recognition_consent) VALUES(7,1,'David',1,1),(8,1,'Alex',1,1); UPDATE studio_participants SET local_visual_consent=1, local_visual_consent_revision='aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', local_voice_consent=1, local_voice_consent_revision='bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb' WHERE id IN (7,8)");
 vp3_participant_updates_schema_v1($pdo);vp3_participant_updates_schema_v1($pdo);ck(vp3_participant_updates_ready_v1($pdo),'Participant MySQL schema is ready and idempotent.');
 $pdo->exec('INSERT INTO agent_participant_settings_v1(owner_user_id,enabled,self_participant_id,offer_updates) VALUES(1,1,7,1)');
 $list=(int)$pdo->query('SELECT id FROM agent_task_lists_v1 LIMIT 1')->fetchColumn();$pdo->exec("INSERT INTO agent_participant_grants_v1(owner_user_id,participant_id,agent_scope_id,resource_kind,resource_id,access_mode) VALUES(1,8,7,'task_list',$list,'edit')");
 $currentRead=vp3_participant_with_scope_v1($pdo,$u,$p,8,true,function()use($pdo,$u,$p,$list,$dsn,$name){
  $other=new PDO($dsn,'root',(string)getenv('VP3_SECTION7_MYSQL_PASSWORD'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);$other->exec('USE `'.$name.'`');$pdo->beginTransaction();
  try{$pdo->query('SELECT local_voice_consent FROM studio_participants WHERE id=8')->fetchColumn();$other->exec('UPDATE studio_participants SET local_voice_consent=0 WHERE id=8');
   try{vp3_participant_resource_v1($pdo,$u,$p,'task_list',$list,true);return false;}catch(RuntimeException $e){return $e->getCode()===403;}
  }finally{if($pdo->inTransaction())$pdo->rollBack();$other->exec('UPDATE studio_participants SET local_voice_consent=1 WHERE id=8');}
 });ck($currentRead,'A locking current read observes consent revoked after a repeatable-read snapshot.');
 $results=workers('shared-add');ck(count(array_filter($results,fn($r)=>$r['tool_receipt']['changes_applied']))===1,'Four concurrent shared adds save one canonical task.');
 workers('presence');ck((int)$pdo->query('SELECT COUNT(*) FROM agent_participant_presence_v1')->fetchColumn()===1,'Four simultaneous first voice events create one presence row.');
 $results=workers('offer');ck(count(array_filter($results))===1,'Only one tab claims an update offer for the visit.');
 $offer=array_values(array_filter($results))[0];vp3_participant_offer_v1($pdo,$u,8,$offer);ck(vp3_participant_offer_v1($pdo,$u,8)===null,'Acknowledged offer is not repeated.');
 $pdo->exec('ALTER TABLE chat_messages ADD user_id INT NULL,ADD message TEXT;ALTER TABLE chat_conversations ADD updated_at DATETIME NULL');
 $draft=vp3_participant_prepare_v2($pdo,$u,$p,['action'=>'share_list','participant_id'=>8,'list_id'=>$list,'access_mode'=>'read'],$ctx);$token=$draft['actions'][0]['token'];$review=vp3_participant_review_v2($pdo,$u,$p,$token,1);
 putenv('VP3_PARTICIPANT_SETUP_CONFIRM_V2='.json_encode(['token'=>$token,'conversation_id'=>1,'decision'=>'confirm','owner_confirmed'=>true,'revision'=>$review['revision'],'participant_id'=>8,'list_id'=>$list,'access_mode'=>'read']));
 $beforeMessages=(int)$pdo->query('SELECT COUNT(*) FROM chat_messages')->fetchColumn();$beforeRevision=vp3_participant_settings_v1($pdo,$u)['revision'];
 $results=workers('owner-share');ck(count(array_filter($results,fn($r)=>empty($r['replayed'])))===1,'Concurrent owner confirms apply once and replay one saved receipt.');
 ck((int)$pdo->query('SELECT COUNT(*) FROM chat_messages')->fetchColumn()===$beforeMessages+2&&vp3_participant_settings_v1($pdo,$u)['revision']===$beforeRevision+1,'Sharing confirmation logs one user choice and one assistant receipt atomically.');
 $pdo->exec('DELETE FROM agent_participant_grants_v1');$r=vp3_participant_with_scope_v1($pdo,$u,$p,8,true,fn()=>vp3_task_list_execute_v1($pdo,$u,$p,['action'=>'add','list_name'=>'Prep','title'=>'Revoked flour'],$ctx));ck($r['tool_receipt']['status']==='blocked','Revoked shared write is blocked on MySQL.');
 reminder_schema_v1($pdo);vp3_task_controls_schema_v1($pdo);vp3_task_controls_schema_v1($pdo);
 $before=(int)$pdo->query('SELECT COUNT(*) FROM agent_memory_items')->fetchColumn();$results=workers('manual-control');
 ck(count(array_unique(array_map(fn($r)=>$r['record']['id'],$results)))===1&&(int)$pdo->query('SELECT COUNT(*) FROM agent_memory_items')->fetchColumn()===$before+1,'Four concurrent manual saves produce one canonical task and receipt.');
 ck((int)$pdo->query('SELECT COUNT(*) FROM agent_task_control_requests_v1')->fetchColumn()===1,'MySQL manual idempotency receipt is unique.');
 vp3_task_daily_schema_v2($pdo);vp3_task_daily_schema_v2($pdo);
 $r=vp3_task_controls_record_v1($pdo,$u,$p,'task',(int)$results[0]['record']['id']);$revision=(int)$pdo->query('SELECT revision FROM agent_task_controls_v1 WHERE record_id='.(int)$r['id']." AND kind='task'")->fetchColumn();
 putenv('VP3_TASK_DAILY_BULK_V2='.json_encode(['action'=>'bulk','operation'=>'priority','items'=>[['kind'=>'task','id'=>$r['id'],'revision'=>$r['revision']]],'priority_rating'=>8,'request_id'=>'mysql-daily-bulk']));
 $batchResults=workers('daily-bulk');ck(count(array_filter($batchResults,fn($x)=>$x['count']===1))===4,'Concurrent daily bulk workers replay the same receipt.');
 ck((int)$pdo->query("SELECT revision FROM agent_task_controls_v1 WHERE kind='task' AND record_id=".(int)$r['id'])->fetchColumn()===$revision+1,'Four bulk requests apply one canonical state change.');
 ck((int)$pdo->query('SELECT COUNT(*) FROM agent_task_control_requests_v1')->fetchColumn()===2,'Daily bulk creates one durable parent receipt.');
 $pdo->exec('CREATE TABLE notifications(id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,user_id INT,type VARCHAR(40),title TEXT,body TEXT,target_url TEXT,source_type VARCHAR(40),source_id BIGINT,created_at DATETIME,is_read INT DEFAULT 0)');
 $r=vp3_task_controls_record_v1($pdo,$u,$p,'task',$r['id']);$scheduled=vp3_task_controls_execute_v1($pdo,$u,$p,1,['action'=>'remind','kind'=>'task','id'=>$r['id'],'revision'=>$r['revision'],'request_id'=>'mysql-daily-reminder','schedule'=>['days'=>1,'timezone'=>'America/Phoenix']])['record'];
 reminder_tick_v1($pdo,1,new DateTimeImmutable($scheduled['reminder']['next_at']));
 ck((int)$pdo->query('SELECT COUNT(*) FROM agent_reminder_delivery_events_v2')->fetchColumn()===1&&(int)$pdo->query('SELECT COUNT(*) FROM agent_reminder_followup_state_v2')->fetchColumn()===1,'Native MySQL due delivery records one event and bounded follow-up state.');
 $pdo->exec('DELETE FROM users WHERE id=1');foreach(['agent_reminder_followup_rules_v2','agent_reminder_delivery_events_v2','agent_reminder_followup_state_v2','agent_task_controls_v1','agent_task_reminder_links_v1','agent_task_control_requests_v1','agent_task_lists_v1','agent_task_list_items_v1','agent_task_list_actions_v1','agent_participant_settings_v1','agent_participant_grants_v1','agent_participant_presence_v1','agent_participant_observers_v1'] as $table)ck((int)$pdo->query('SELECT COUNT(*) FROM '.$table)->fetchColumn()===0,'Owner deletion cleans '.$table);
 echo "TASK_LISTS_MYSQL=PASS (real schema; concurrent confirms and owner/shared adds, voice presence, cross-tab offers, grant revocation and owner cleanup)\n";
}finally{$pdo->exec('DROP DATABASE `'.$name.'`');}
