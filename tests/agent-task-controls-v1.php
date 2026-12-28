<?php
declare(strict_types=1);
require dirname(__DIR__).'/includes/agent-task-controls-v1.php';
require dirname(__DIR__).'/includes/agent-memory-scope-v410.php';
require dirname(__DIR__).'/includes/agent-brain-v122.php';
require dirname(__DIR__).'/includes/agent-memory-lifecycle-v123.php';
require dirname(__DIR__).'/includes/agent-task-lifecycle-v123.php';
class ListTestPDO extends PDO {
 public bool $rejectWrite=false;
 public function prepare(string $s,array $o=[]):PDOStatement|false {
  if($this->rejectWrite&&str_contains($s,'INSERT INTO agent_task_list_items_v1'))throw new PDOException('Injected failure');
  if(str_contains($s,'information_schema.statistics'))$s="SELECT 1 FROM sqlite_master WHERE type='index' AND tbl_name=? AND name=?";
  $s=preg_replace('/ON DUPLICATE KEY UPDATE/i','ON CONFLICT DO UPDATE SET',$s);$s=preg_replace('/VALUES\((\w+)\)/i','excluded.$1',$s);return parent::prepare($s,$o);
 }
}
$pdo=new ListTestPDO('sqlite::memory:');$pdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE,PDO::FETCH_ASSOC);$pdo->sqliteCreateFunction('NOW',fn()=>gmdate('Y-m-d H:i:s'));$pdo->sqliteCreateFunction('LAST_INSERT_ID',fn($n)=>$n);
function db(){return $GLOBALS['pdo'];}function table_exists($t){$q=db()->prepare("SELECT 1 FROM sqlite_master WHERE type='table' AND name=?");$q->execute([$t]);return(bool)$q->fetchColumn();}function column_exists($t,$c){foreach(db()->query('PRAGMA table_info('.$t.')') as $r)if($r['name']===$c)return true;return false;}
function has_permission($p,$u){return !isset($GLOBALS['denied'][$p]);}function personal_capability_has_v242($p,$u){return has_permission($p,$u);}function agent_brain_schema_ready(){return table_exists('agent_memory_items');}function agent_brain_normalize($s){return mb_strtolower(trim($s));}
function knowledge_retrieval_v162_owner_session($u,$p){return ($p['kind']??'')==='system'||(($p['kind']??'')==='user_agent'&&($p['owner_user_id']??0)===$u['id']);}
function user_data_policy_can_use_v236($pdo,$p,$uid,$domain,$id,$public){return !isset($GLOBALS['denied'][$id]);}
$pdo->exec("CREATE TABLE users(id INTEGER PRIMARY KEY,is_active INTEGER);INSERT INTO users VALUES(1,1),(2,1);CREATE TABLE chat_conversations(id INTEGER PRIMARY KEY,user_id INTEGER,user_agent_id INTEGER,updated_at TEXT);INSERT INTO chat_conversations VALUES(10,1,7,''),(11,1,8,''),(12,2,9,'');CREATE TABLE chat_messages(id INTEGER PRIMARY KEY AUTOINCREMENT,conversation_id INTEGER,user_id INTEGER,role TEXT,message TEXT,context_json TEXT);CREATE TABLE agent_chat_archive(id INTEGER,user_agent_id INTEGER);CREATE INDEX idx_agent_archive_agent_created_v410 ON agent_chat_archive(user_agent_id);CREATE TABLE agent_memory_items(id INTEGER PRIMARY KEY AUTOINCREMENT,user_id INTEGER,user_agent_id INTEGER,memory_type TEXT,subject TEXT,memory_text TEXT,memory_hash TEXT UNIQUE,memory_scope_version INTEGER,source_archive_id INTEGER,confidence REAL,occurrence_count INTEGER,first_seen_at TEXT,last_seen_at TEXT,is_active INTEGER,metadata_json TEXT);CREATE INDEX idx_agent_memory_agent_type_v410 ON agent_memory_items(user_agent_id,memory_type);CREATE INDEX idx_agent_memory_agent_occurrence_v410 ON agent_memory_items(user_agent_id,occurrence_count)");
vp3_task_lists_schema_v1($pdo);vp3_task_lists_schema_v1($pdo);

$pdo->exec("CREATE TABLE notifications(id INTEGER PRIMARY KEY AUTOINCREMENT,user_id INTEGER,type TEXT,title TEXT,body TEXT,target_url TEXT,source_type TEXT,source_id INTEGER,is_read INTEGER DEFAULT 0,created_at TEXT)");
function url($path){return $path;}
reminder_schema_v1($pdo);vp3_task_controls_schema_v1($pdo);vp3_task_controls_schema_v1($pdo);
vp3_task_daily_schema_v2($pdo);vp3_task_daily_schema_v2($pdo);
if(defined('VP3_TASK_CONTROLS_FIXTURE_ONLY_V2'))return;
$u=['id'=>1,'is_active'=>1];$p=['kind'=>'user_agent','owner_user_id'=>1,'agent_id'=>7];$now=new DateTimeImmutable('2026-12-03T01:00:00Z');$checks=0;
function ck($ok,$why){if(!$ok)throw new RuntimeException($why);$GLOBALS['checks']++;echo "PASS $why\n";}
function runControl($input,$principal=null,$user=null){return vp3_task_controls_execute_v1($GLOBALS['pdo'],$user??$GLOBALS['u'],$principal??$GLOBALS['p'],10,$input,$GLOBALS['now']);}
function command($action,$record,$extra=[]){return runControl(['action'=>$action,'kind'=>$record['kind'],'id'=>$record['id'],'revision'=>$record['revision'],'request_id'=>bin2hex(random_bytes(12))]+$extra);}
function rejects($fn,$why,$code=null){try{$fn();}catch(Throwable $e){ck($code===null||$e->getCode()===$code,$why.' ('.$e->getMessage().')');return;}throw new RuntimeException('Expected rejection: '.$why);}
$list=runControl(['action'=>'save','kind'=>'list','title'=>'Prep','priority_rating'=>7,'request_id'=>'create-list-first'])['record'];
ck($list['title']==='Prep'&&$list['priority_rating']===7,'manual list save uses canonical list without a Chat confirmation loop');
$payload=['action'=>'save','kind'=>'task','title'=>'Pizza dough','notes'=>'Mix before lunch','list_id'=>$list['id'],'priority_rating'=>10,'due_at'=>'2026-12-04','request_id'=>'create-task-first'];
$task=runControl($payload)['record'];
ck($task['title']==='Pizza dough'&&$task['notes']==='Mix before lunch'&&$task['priority_rating']===10&&count($task['lists'])===1,'task title notes due date priority and canonical membership save together');
$again=runControl($payload);ck($again['record']['id']===$task['id']&&(int)$pdo->query('SELECT COUNT(*) FROM agent_memory_items')->fetchColumn()===1,'retried request cannot duplicate task');
rejects(fn()=>runControl([...$payload,'title'=>'Changed']),'same save key cannot change its payload',409);
rejects(fn()=>runControl([...$payload,'request_id'=>'invalid-rating','priority_rating'=>11]),'out-of-range priority rejected');
rejects(fn()=>command('status',$task,['status'=>'fabricated']),'invalid status rejected');
$earlier=$task;
rejects(fn()=>command('reschedule',$task,['due_at'=>'2026-02-30']),'invalid due date cannot change a task');
$task=command('reschedule',$task,['due_at'=>'2026-12-08'])['record'];
ck($task['due_at']==='2026-12-08'&&$task['notes']===$earlier['notes']&&$task['lists']===$earlier['lists']
    &&$task['priority_rating']===$earlier['priority_rating'],'rescheduling changes only the due date');
rejects(fn()=>command('reschedule',$earlier,['due_at'=>'2026-12-09']),'another device cannot overwrite a new due date',409);
$r=command('remind',$task,['schedule'=>['days'=>30,'timezone'=>'America/Phoenix']]);$task=$r['record'];$rid=(int)$task['reminder']['id'];
ck($task['reminder']['next_at']==='2027-01-02T01:00:00Z','Remind in 30 days uses local calendar time');
ck((int)$pdo->query('SELECT COUNT(*) FROM agent_reminders_v1')->fetchColumn()===1,'linked reminder uses canonical ledger');
foreach([0,31,'2',1.5] as $bad)rejects(fn()=>command('remind',$task,['schedule'=>['days'=>$bad,'timezone'=>'America/Phoenix']]),'day selector validates integer 1 through 30');
$task=command('remind',$task,['schedule'=>['start_local'=>'2026-12-04T08:00','timezone'=>'America/Phoenix','recurrence'=>'daily']])['record'];
ck($task['reminder']['recurrence']==='daily'&&(int)$task['reminder']['id']===$rid,'editing schedule keeps one linked reminder identity');
$old=$task;$task=command('archive',$task)['record'];
ck($task['archived_at']!==null&&$task['reminder']['status']==='paused'&&$task['status']==='open','archive retains task status and pauses linked reminders');
rejects(fn()=>command('status',$old,['status'=>'completed']),'stale revision cannot mutate an archived task',409);
ck(runControl(['action'=>'list','collection'=>'tasks','filter'=>'active'])['items']===[],'archived task disappears from active inventory');
ck(count(runControl(['action'=>'list','collection'=>'tasks','filter'=>'archived'])['items'])===1,'archived task has recoverable inventory');
$task=command('restore',$task)['record'];ck($task['archived_at']===null&&$task['reminder']['status']==='paused','restore keeps reminders paused until explicitly resumed');
$task=command('resume',$task)['record'];ck($task['reminder']['status']==='active'&&$task['reminder']['next_at']>$now->format('Y-m-d\TH:i:s\Z'),'resume repeating reminder selects a future occurrence');
$task=command('status',$task,['status'=>'completed'])['record'];ck($task['status']==='completed'&&$task['reminder']['status']==='paused','complete task pauses its linked repeating reminder');
$task=command('status',$task,['status'=>'open'])['record'];$task=command('resume',$task)['record'];
$foreign=['kind'=>'user_agent','owner_user_id'=>1,'agent_id'=>8];rejects(fn()=>runControl(['action'=>'read','kind'=>'task','id'=>$task['id']],$foreign),'Agent namespace cannot read foreign task');
$GLOBALS['denied']['brain:'.$task['id']]=true;rejects(fn()=>runControl($payload),'idempotent cached receipt rechecks record policy',403);unset($GLOBALS['denied']['brain:'.$task['id']]);
$before=(int)$pdo->query('SELECT COUNT(*) FROM agent_memory_items')->fetchColumn();$pdo->rejectWrite=true;
rejects(fn()=>runControl([...$payload,'title'=>'Rollback','request_id'=>'rollback-task']),'membership failure aborts entire save');$pdo->rejectWrite=false;
ck((int)$pdo->query('SELECT COUNT(*) FROM agent_memory_items')->fetchColumn()===$before,'failed membership leaves no orphan task');
$list=runControl(['action'=>'read','kind'=>'list','id'=>$list['id']])['record'];$list=command('archive',$list)['record'];
ck($task['status']==='open'&&vp3_task_controls_record_v1($pdo,$u,$p,'task',$task['id'])['archived_at']===null,'archiving list never globally archives referenced tasks');
rejects(fn()=>runControl([...$payload,'title'=>'Archived add','request_id'=>'archived-list-add']),'archived list cannot receive new items',409);
$list=command('restore',$list)['record'];
for($i=0;$i<16;$i++)runControl(['action'=>'save','kind'=>'task','title'=>'Item '.$i,'priority_rating'=>($i%10)+1,'request_id'=>'pagination-item-'.$i]);
$page=runControl(['action'=>'list','collection'=>'tasks']);$next=runControl(['action'=>'list','collection'=>'tasks','cursor'=>$page['next_cursor']]);
ck(count($page['items'])===12&&count($next['items'])===5&&count(array_unique(array_column([...$page['items'],...$next['items']],'id')))===17,'priority-sorted Load more has stable compound cursor without duplicates');
ck($page['items'][0]['priority_rating']===10&&$next['items'][0]['priority_rating']<=$page['items'][11]['priority_rating'],'priority ordering persists across pages');
ck(count(runControl(['action'=>'list','collection'=>'tasks','search'=>'Pizza'])['items'])===1,'search reads saved task details');
rejects(fn()=>runControl(['action'=>'list','cursor'=>'99:1']),'invalid page cursor rejected');
// The same saved occurrence drives sidebar and one-click Chat actions.
$due=new DateTimeImmutable($task['reminder']['next_at']);reminder_tick_v1($pdo,1,$due);$post=(int)$pdo->query("SELECT id FROM chat_messages WHERE role='assistant' ORDER BY id DESC LIMIT 1")->fetchColumn();
$model=runControl(['action'=>'post_read','message_id'=>$post]);$revision=$model['record']['revision'];
$reply=['action'=>'post_execute','message_id'=>$post,'choice'=>'done_today','revision'=>$revision,'request_id'=>'quick-done-today'];$result=runControl($reply);
ck(str_contains($result['message'],'Future repeats remain scheduled'),'Done today completes exact occurrence and keeps tomorrow scheduled');
ck($result['user_message_id']>0&&$result['message_id']>$result['user_message_id'],'quick response writes user reply and verified result to Chat');
$retry=runControl($reply);ck($retry['message_id']===$result['message_id'],'retrying quick response returns receipt without duplicate Chat posts');
rejects(fn()=>runControl(['action'=>'post_execute','message_id'=>$post,'choice'=>'snooze','revision'=>$revision,'request_id'=>'stale-snooze-post']),'completed reminder post cannot affect another occurrence',409);
// Frozen missing-list confirmation is answered directly, with exact server binding.
$proposal=vp3_task_list_execute_v1($pdo,$u,$p,['action'=>'add','list_name'=>'Groceries','title'=>'Cheese'],['conversation_id'=>10]);
$pdo->prepare("INSERT INTO chat_messages(conversation_id,role,context_json) VALUES(10,'assistant',?)")->execute([json_encode($proposal)]);$mid=(int)$pdo->lastInsertId();
ck(runControl(['action'=>'post_read','message_id'=>$mid])['mode']==='list_confirmation','Chat list creation presents standard Create/Cancel choices');
$confirm=['action'=>'post_execute','message_id'=>$mid,'choice'=>'confirm_list','request_id'=>'quick-create-list'];$result=runControl($confirm);
ck($result['record']['title']==='Groceries'&&count(vp3_task_list_note_v1($pdo,$u,$p,$result['record']['id'])['items'])===1,'Create list button consumes frozen proposal and canonical task atomically');
ck(runControl($confirm)['message_id']===$result['message_id'],'confirmed list response replay is idempotent');
$GLOBALS['denied']['agent_brain.access']=true;rejects(fn()=>runControl(['action'=>'list']),'live Brain access revocation blocks manual controls',403);unset($GLOBALS['denied']['agent_brain.access']);

require_once dirname(__DIR__).'/includes/agent-catch-up-v1.php';
require_once dirname(__DIR__).'/includes/agent-initiative-office-records-v1.php';
function user_calendar_default_timezone_v1300($pdo,$u){return 'America/Phoenix';}
$urgent=runControl(['action'=>'save','kind'=>'task','title'=>'Urgent without a date','priority_rating'=>10,'request_id'=>'urgent-no-date'])['record'];
$found=vp3_catch_up_tasks_v1($pdo,$u,$p,$now)[1];ck(in_array('task:'.$urgent['id'],array_column($found,'id'),true),'priority 10 task is discovered without a due date');
$oldMemory=$pdo->query('SELECT id,subject,metadata_json FROM agent_memory_items WHERE id='.(int)$urgent['id'])->fetch(PDO::FETCH_ASSOC);
$oldControls=vp3_task_controls_state_v1($pdo,1,7,'task',(int)$urgent['id']);
$oldRevision=hash('sha256',json_encode([$oldMemory,$oldControls],JSON_THROW_ON_ERROR));
$byId=array_column($found,null,'id');
ck($byId['task:'.$urgent['id']]['_source_revision']===$oldRevision,'one-pass control lookup preserves previously displayed task references');
$signal=vp3_initiative_task_attention_v1(['status'=>'open','priority_rating'=>10],$now);ck(!empty($signal['urgent'])&&vp3_initiative_task_attention_priority_v1($signal)===5,'specialist attention recognizes user-rated urgency');
$urgent=command('archive',$urgent)['record'];$found=vp3_catch_up_tasks_v1($pdo,$u,$p,$now)[1];ck(!in_array('task:'.$urgent['id'],array_column($found,'id'),true),'archived urgent task cannot anchor active catch-up');
$dst=vp3_task_controls_schedule_v1(['days'=>1,'timezone'=>'America/New_York'],'DST',new DateTimeImmutable('2027-03-13T14:00:00Z'));ck($dst['next_at']==='2027-03-14T13:00:00Z','Remind in days preserves local wall clock across DST');
ck(!reminder_initiative_agent_visible_v1($pdo,$task['reminder'],['kind'=>'user_agent','owner_user_id'=>1,'agent_id'=>8]),'linked reminder inherits the exact task Agent namespace');
$blocked=runControl(['action'=>'save','kind'=>'task','title'=>'Private reminder','request_id'=>'private-reminder-task','schedule'=>['days'=>1,'timezone'=>'America/Phoenix']])['record'];
$before=(int)$pdo->query('SELECT COUNT(*) FROM chat_messages')->fetchColumn();$GLOBALS['denied']['brain:'.$blocked['id']]=true;
reminder_tick_v1($pdo,1,new DateTimeImmutable($blocked['reminder']['next_at']));$q=$pdo->prepare('SELECT status FROM agent_reminders_v1 WHERE id=?');$q->execute([$blocked['reminder']['id']]);
ck($q->fetchColumn()==='paused','revoked source access pauses linked reminder before delivery');unset($GLOBALS['denied']['brain:'.$blocked['id']]);

$present=runControl(['action'=>'save','kind'=>'task','title'=>'Agent-specific presentation','request_id'=>'presentation-task','schedule'=>['days'=>1,'timezone'=>'America/Phoenix']])['record'];$at=new DateTimeImmutable($present['reminder']['next_at']);
reminder_tick_v1($pdo,1,$at);
ck(reminder_present_v1($pdo,1,['action'=>'claim','thread'=>'11'],$at)['item']===null,'another Agent cannot claim or delay a linked reminder presentation');
$lease=reminder_present_v1($pdo,1,['action'=>'claim','thread'=>'10'],$at)['item'];ck($lease&&(int)$lease['reminder_id']===(int)$present['reminder']['id'],'originating Agent claims its linked reminder');
$GLOBALS['denied']['brain:'.$present['id']]=true;
$ack=reminder_present_v1($pdo,1,['action'=>'ack','id'=>(int)$lease['id'],'token'=>$lease['token']],$at);
ck(!$ack['acknowledged'],'source revocation after claim fences presentation acknowledgement');unset($GLOBALS['denied']['brain:'.$present['id']]);
require __DIR__.'/fixtures/specialist-training-first-list-v1.php';
echo "TASK_CONTROLS=PASS ($checks cases)\n";
