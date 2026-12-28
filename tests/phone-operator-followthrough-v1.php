<?php
declare(strict_types=1);
// Production SQL on native MySQL; SQLite uses the same small syntax adapter as native task tests.
class OperatorFollowthroughPDO extends PDO {
    public bool $failMasterWrite=false;
    public function __construct(string $dsn,?string $user=null,?string $password=null,array $options=[]){
        parent::__construct($dsn,$user,$password,$options);
        if($this->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'){
            $this->sqliteCreateFunction('NOW',static fn()=>gmdate('Y-m-d H:i:s'));
            $this->sqliteCreateFunction('LAST_INSERT_ID',static fn($id)=>$id);
            $this->sqliteCreateFunction('GREATEST',static fn(...$values)=>max($values));
        }
    }
    public function prepare(string $sql,array $options=[]):PDOStatement|false{
        if($this->failMasterWrite&&str_contains($sql,'UPDATE artist_transcript_master_analysis_v237 SET analysis_json'))throw new PDOException('Injected source-receipt failure');
        if($this->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'){
            // Check the real fixture indexes while preserving production MySQL introspection.
            if($sql==='SELECT 1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name=? AND index_name=? LIMIT 1')$sql="SELECT 1 FROM sqlite_master WHERE type='index' AND tbl_name=? AND name=? LIMIT 1";
            $sql=preg_replace('/ON DUPLICATE KEY UPDATE/i','ON CONFLICT DO UPDATE SET',$sql);$sql=preg_replace('/VALUES\((\w+)\)/i','excluded.$1',$sql);
        }
        return parent::prepare($sql,$options);
    }
}
$GLOBALS['phone_fixture_pdo_class']=OperatorFollowthroughPDO::class;
require __DIR__.'/phone-operator-question-preparation-v1.php';
require_once dirname(__DIR__).'/includes/agent-operator-followthrough-v1.php';
vp3_operator_followthrough_stack_v1();
require_once dirname(__DIR__).'/includes/agent-memory-lifecycle-v123.php';
require_once dirname(__DIR__).'/includes/agent-task-lifecycle-v123.php';
function personal_capability_has_v242($key,$user):bool{return empty($GLOBALS['followthrough_denied'][$key]);}
function agent_brain_schema_ready():bool{return table_exists('agent_memory_items');}
function agent_brain_normalize($text):string{return mb_strtolower(trim($text));}
function user_data_policy_can_use_v236($pdo,$principal,$owner,$domain,$id,$public):bool{return empty($GLOBALS['followthrough_denied'][$id]);}
function user_agent_principal_v236($viewer,$agent):array{return ["kind"=>"system","agent_id"=>0,"viewer_user_id"=>$viewer["id"]];}

$before=$checks;
ddl('CREATE TABLE agent_memory_items(id '.($mysql?'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY':'INTEGER PRIMARY KEY AUTOINCREMENT').',user_id '.($mysql?'INT UNSIGNED':'INTEGER').' NOT NULL,user_agent_id BIGINT NULL,memory_type VARCHAR(40),subject VARCHAR(190),memory_text TEXT,memory_hash VARCHAR(40) UNIQUE,memory_scope_version INTEGER,source_archive_id BIGINT NULL,confidence REAL,occurrence_count INTEGER,first_seen_at DATETIME,last_seen_at DATETIME,is_active INTEGER,metadata_json TEXT)');
ddl('CREATE TABLE agent_chat_archive(id INTEGER PRIMARY KEY,user_agent_id BIGINT NULL)');
$pdo->exec('CREATE INDEX idx_agent_archive_agent_created_v410 ON agent_chat_archive(user_agent_id)');
$pdo->exec('CREATE INDEX idx_agent_memory_agent_type_v410 ON agent_memory_items(user_agent_id,memory_type)');
$pdo->exec('CREATE INDEX idx_agent_memory_agent_occurrence_v410 ON agent_memory_items(user_agent_id,occurrence_count)');
// Completing the real reminder retires its matching receipt in the same transaction.
ddl('CREATE TABLE notifications(id INTEGER PRIMARY KEY AUTOINCREMENT,user_id INTEGER,type VARCHAR(50),title VARCHAR(190),body TEXT,target_url VARCHAR(500),source_type VARCHAR(80),source_id BIGINT,is_read INTEGER DEFAULT 0,created_at DATETIME)');
vp3_task_lists_schema_v1($pdo);reminder_schema_v1($pdo);
$pdo->exec("UPDATE phone_browser_calls_v1 SET state='completed',ended_epoch=created_epoch+20 WHERE state IN ('prepared','dialing','ringing','answered')");
$pdo->exec("UPDATE phone_voice_calls_v130 SET state='completed' WHERE state IN ('conversation_active','streaming_active')");
$pdo->exec("UPDATE phone_operator_occurrences_v1 SET state='ended'");
$ctx=objective_fixture();preparation_grant($ctx);preparation_canonical($ctx);
$principal=['kind'=>'system','viewer_user_id'=>1];$scope=$ctx['scope']+['principal'=>$principal];
function followthrough_turn(string $query,?array $plan=null,?callable $model=null,bool $save=true,int $owner=1,int $cid=11,int $agent=0,?callable $authority=null):array
{
    $pdo=db();$q=$pdo->prepare("INSERT INTO chat_messages(conversation_id,user_id,role,message,context_json,created_at) VALUES(?,?,'user',?,'{}',?)");$q->execute([$cid,$owner,$query,gmdate('Y-m-d H:i:s')]);$mid=(int)$pdo->lastInsertId();
    $p=$agent?['kind'=>'user_agent','owner_user_id'=>$owner,'viewer_user_id'=>$owner,'agent_id'=>$agent]:['kind'=>'system','viewer_user_id'=>$owner];
    $context=['conversation_id'=>$cid,'user_agent_id'=>$agent,'chat_user_message_id'=>$mid,'timezone'=>'America/Phoenix'];
    $model??=static function($prompt)use($plan):array{if($plan===null)throw new LogicException('Unexpected paid interpretation');return ['ok'=>true,'answer'=>json_encode($plan,JSON_THROW_ON_ERROR)];};
    $r=vp3_operator_followthrough_chat_v1($pdo,user($owner),$p,$query,$context,$model,$authority);
    if($save){$payload=!empty($r['handled'])?['transcript_context'=>$r['transcript_context'],'tool_receipt'=>$r['tool_receipt']]:[];
        $pdo->prepare("INSERT INTO chat_messages(conversation_id,role,message,context_json,created_at) VALUES(?,'assistant',?,?,?)")->execute([$cid,$r['handled']?$r['answer']:'Ordinary reply',json_encode($payload,JSON_THROW_ON_ERROR),gmdate('Y-m-d H:i:s')]);$r['saved_message_id']=(int)$pdo->lastInsertId();}
    $r['owner_message_id']=$mid;return $r;
}
function followthrough_kind(array $r):string{return $r['transcript_context']['operator_followthrough_v1']['kind']??'';}
function followthrough_prepare_task(string $title='Ask who will attend'):array
{
    followthrough_turn('Show call follow-ups');return followthrough_turn('Make follow-up 1 a task called '.$title,['operation'=>'prepare','index'=>1,'action'=>'task','title'=>$title]);
}
function followthrough_counts():array{return [(int)db()->query('SELECT COUNT(*) FROM agent_memory_items')->fetchColumn(),(int)db()->query('SELECT COUNT(*) FROM agent_reminders_v1')->fetchColumn()];}

$r=followthrough_turn('Show call follow-ups');$selection=$r['transcript_context']['operator_followthrough_v1']['selections'][0];
c(followthrough_kind($r)==='list'&&$selection['ref']['job']===$ctx['job']['public_id']&&$selection['ref']['item']==='qa-open','conversation lists the actual canonical call finding with a frozen source fingerprint');
c(!empty($r['sources'])&&str_contains($r['sources'][0]['url'],'item=qa-open')&&followthrough_counts()===[0,0]&&!$r['tool_receipt']['changes_applied'],'listing is source-linked and creates no task, reminder or inference');
$r=followthrough_prepare_task();c(followthrough_kind($r)==='proposal'&&followthrough_counts()===[0,0]&&str_contains($r['answer'],'Reply yes'),'task request prepares an exact review without executing');
$r=followthrough_turn('No');c(followthrough_kind($r)==='cancelled'&&followthrough_counts()===[0,0],'declining a proposal writes no destination record');
$r=followthrough_turn('Yes');c(!$r['tool_receipt']['changes_applied']&&followthrough_counts()===[0,0],'a declined proposal cannot be revived by a later yes');
$r=followthrough_prepare_task();$pdo->prepare('UPDATE chat_messages SET message=? WHERE id=?')->execute(['A different visible question',$r['saved_message_id']]);
$r=followthrough_turn('Yes');c(followthrough_kind($r)==='blocked'&&followthrough_counts()===[0,0],'editing visible proposal text invalidates its hidden approval payload');
$r=followthrough_prepare_task();$q=$pdo->prepare('SELECT context_json FROM chat_messages WHERE id=?');$q->execute([$r['saved_message_id']]);$tampered=json_decode($q->fetchColumn(),true);$tampered['transcript_context']['operator_followthrough_v1']['title']='A hidden replacement';$pdo->prepare('UPDATE chat_messages SET context_json=? WHERE id=?')->execute([json_encode($tampered),$r['saved_message_id']]);
$r=followthrough_turn('Yes');c(followthrough_kind($r)==='blocked'&&followthrough_counts()===[0,0],'the server proof binds hidden wording and schedule as well as visible text');
$r=followthrough_prepare_task();$pdo->prepare("INSERT INTO chat_messages(conversation_id,role,message,context_json) VALUES(11,'assistant','An unrelated question','{}')")->execute();
$r=followthrough_turn('Yes');c(empty($r['handled'])&&followthrough_counts()===[0,0],'an intervening unrelated assistant question owns the next reply');
$pdo->exec("INSERT INTO chat_conversations(id,user_id,title,created_at,updated_at) VALUES(31,3,'No phone','2026-01-01','2026-01-01')");
$r=followthrough_turn('Yes',null,null,true,3,31);c(empty($r['handled']),'ordinary confirmations do not acquire a Phone requirement');
$r=followthrough_prepare_task();$r=followthrough_turn('Show my tasks');c(empty($r['handled']),'an ordinary task command does not get captured by a pending call proposal');

$q=$pdo->prepare('SELECT analysis_json FROM artist_transcript_master_analysis_v237 WHERE session_id=?');$q->execute([(int)$ctx['job']['session_id']]);$original=$q->fetchColumn();
$r=followthrough_prepare_task();$changed=json_decode($original,true);$changed['modules']['qa']['result']['unanswered'][0]['question']='An edited finding';
$pdo->prepare('UPDATE artist_transcript_master_analysis_v237 SET analysis_json=? WHERE session_id=?')->execute([json_encode($changed),(int)$ctx['job']['session_id']]);
$r=followthrough_turn('Yes');c(followthrough_kind($r)==='blocked'&&followthrough_counts()===[0,0],'a source edit after preparation fences approval');
$pdo->prepare('UPDATE artist_transcript_master_analysis_v237 SET analysis_json=? WHERE session_id=?')->execute([$original,(int)$ctx['job']['session_id']]);
$r=followthrough_prepare_task();$GLOBALS['followthrough_denied']['agent_brain.access']=true;$r=followthrough_turn('Yes');
c(followthrough_kind($r)==='blocked'&&followthrough_counts()===[0,0],'task permission withdrawal between proposal and approval prevents mutation');unset($GLOBALS['followthrough_denied']['agent_brain.access']);
followthrough_turn('Show call follow-ups');$interpretations=0;
$r=followthrough_turn('Make follow-up 1 a task',null,static function($prompt)use(&$interpretations,$pdo,$ctx,$changed):array{$interpretations++;$pdo->prepare('UPDATE artist_transcript_master_analysis_v237 SET analysis_json=? WHERE session_id=?')->execute([json_encode($changed),(int)$ctx['job']['session_id']]);return ['ok'=>true,'answer'=>'{"operation":"prepare","index":1,"action":"task"}'];});
c(followthrough_kind($r)==='blocked'&&$interpretations===1&&followthrough_counts()===[0,0],'source changes during interpretation withhold its proposal without retrying inference');
$pdo->prepare('UPDATE artist_transcript_master_analysis_v237 SET analysis_json=? WHERE session_id=?')->execute([$original,(int)$ctx['job']['session_id']]);
followthrough_turn('Show call follow-ups');$r=followthrough_turn('Make follow-up 1 a task',null,static function($prompt)use($pdo):array{$pdo->exec('UPDATE users SET is_active=0 WHERE id=1');return ['ok'=>true,'answer'=>'{"operation":"prepare","index":1,"action":"task"}'];});
c(followthrough_kind($r)==='blocked'&&followthrough_counts()===[0,0],'deactivation during interpretation cannot publish private source context');$pdo->exec('UPDATE users SET is_active=1 WHERE id=1');
$r=followthrough_turn('Show call follow-ups',null,null,true,1,12,7);c(!str_contains(json_encode($r),$ctx['job']['public_id']),'another private Agent Chat cannot borrow the call finding');
$r=followthrough_turn('Show call follow-ups',null,null,true,2,21);c(!str_contains(json_encode($r),$ctx['job']['public_id']),'another owner cannot borrow the call finding');

$proposal=followthrough_prepare_task('PRIVATE-OWNER-TODO');
$r=followthrough_turn('Yes',null,null,false);$taskId=(int)($r['tool_receipt']['record_id']??0);
c(($r['tool_receipt']['capability']??'')==='tasks.lists'&&$r['tool_receipt']['changes_applied']&&followthrough_counts()===[1,0]&&$taskId>0,'approval creates one real canonical Brain task through the existing kernel');
$q=$pdo->prepare('SELECT subject,metadata_json FROM agent_memory_items WHERE id=?');$q->execute([$taskId]);$task=$q->fetch(PDO::FETCH_ASSOC);c($task['subject']==='PRIVATE-OWNER-TODO'&&str_contains($task['metadata_json'],$ctx['job']['public_id']),'task retains the approved wording and its exact call evidence reference');
$r=followthrough_turn('Yes');c(!$r['tool_receipt']['changes_applied']&&followthrough_counts()===[1,0],'a lost Chat acknowledgement recovers the original approval without a second task');
$source=vp3_operator_followthrough_source_v1($pdo,$scope,$selection['ref']);
c(($source['item']['review_state']??'')==='unreviewed'&&isset($source['item']['actions']['agent_task']),'saving a task records its action receipt without marking generated findings as reviewed truth');
$out=vp3_operator_followthrough_outcomes_v1($pdo,$scope,time());c(count($out)===1&&$out[0]['status']==='open','follow-through reads the actual saved task state');
vp3_agent_memory_scope_set_current_v410(1,0);$waiting=agent_task_v123_update(user(),$taskId,'waiting');
c($waiting&&vp3_operator_followthrough_outcomes_v1($pdo,$scope,time())[0]['status']==='waiting','canonical task lifecycle changes are immediately reflected as a blocker');
$line=vp3_phone_workspace_number_v1($pdo,$ctx['scope'],1);$prep=vp3_operator_question_preparation_v1($pdo,$ctx['scope'],$line,$ctx['contact'],$ctx['peer'],time());$brief=vp3_operator_question_brief_v1($prep,'Ask who will attend.',false,false);
c($prep['state']==='ready'&&count($prep['followthrough'])===1&&str_contains($brief['objectives'],'task waiting: 1')&&!str_contains(json_encode($prep),'PRIVATE-OWNER-TODO'),'next-call preparation receives verified record states without copying private task wording');
$done=agent_task_v123_update(user(),$taskId,'completed');c($done&&vp3_operator_followthrough_outcomes_v1($pdo,$scope,time())[0]['status']==='completed','completion is read from the canonical task, not inferred from call prose');
$completedPrep=vp3_operator_question_preparation_v1($pdo,$ctx['scope'],$line,$ctx['contact'],$ctx['peer'],time());c($prep['fingerprint']!==$completedPrep['fingerprint'],'a native task-state change alters the same preparation fingerprint fenced after model generation');
$noise=$pdo->prepare("INSERT INTO chat_messages(conversation_id,role,message,context_json) VALUES(11,'assistant','Ordinary conversation','{}')");for($i=0;$i<300;$i++)$noise->execute();
$afterConversation=vp3_operator_followthrough_outcomes_v1($pdo,$scope,time());c(count($afterConversation)===1&&$afterConversation[0]['status']==='completed','ordinary conversation cannot push an earlier saved follow-up out of the bounded receipt lookup');

// Reminder preparation can ask for missing time, accept a conversational answer and still require approval.
followthrough_turn('Show call follow-ups');
$r=followthrough_turn('Remind me about follow-up 1',['operation'=>'prepare','index'=>1,'action'=>'reminder']);c(followthrough_kind($r)==='list'&&followthrough_counts()===[1,0],'missing reminder time asks a question and creates no timer');
$at=(new DateTimeImmutable('+1 day',new DateTimeZone('America/Phoenix')))->format('Y-m-d\TH:i:s');
$schedule=['timezone'=>'America/Phoenix','start_local'=>$at,'recurrence'=>'none','delivery'=>'chat'];
$r=followthrough_turn('Tomorrow at this time in Phoenix',['operation'=>'prepare','index'=>1,'action'=>'reminder','schedule'=>$schedule]);
c(followthrough_kind($r)==='proposal'&&str_contains($r['answer'],'America/Phoenix')&&followthrough_counts()===[1,0],'conversational time clarification produces an exact timezone/delivery review');
$r=followthrough_turn('Yes');$reminderId=(int)($r['tool_receipt']['record_id']??0);
c(($r['tool_receipt']['capability']??'')==='reminders.manage'&&$r['tool_receipt']['changes_applied']&&followthrough_counts()===[1,1],'approval creates one actual native reminder');
$r=followthrough_turn('Yes');c(!$r['tool_receipt']['changes_applied']&&followthrough_counts()===[1,1],'reminder confirmation replay creates no duplicate timer');
$q=$pdo->prepare('SELECT * FROM agent_reminders_v1 WHERE id=?');$q->execute([$reminderId]);$reminder=$q->fetch(PDO::FETCH_ASSOC);
c($reminder['recurrence']==='none'&&$reminder['delivery']==='chat'&&$reminder['conversation_id']==11,'default call follow-up is one occurrence in the original Chat');
$pdo->prepare("INSERT INTO agent_reminder_occurrences_v1(reminder_id,owner_user_id,scheduled_at,wake_at,status) VALUES(?,1,?,?,'pending')")->execute([$reminderId,$reminder['next_at'],$reminder['next_at']]);
$finished=reminder_execute_v1($pdo,1,'cloud:11','fixture:complete-followup','done',['operation'=>'complete','id'=>$reminderId],[$reminder],11,new DateTimeImmutable('+2 days'));
$out=vp3_operator_followthrough_outcomes_v1($pdo,$scope,time());$byKind=array_column($out,null,'kind');
c($finished['tool_receipt']['changes_applied']&&$byKind['reminder']['status']==='occurrence_done'&&$byKind['agent_task']['status']==='completed','native reminder completion stays distinct from task completion');
$r=followthrough_turn('Show call follow-up status');c(str_contains($r['answer'],'occurrence done')&&str_contains($r['answer'],'does not complete its task'),'Chat reports verified domain outcomes with the completion distinction');

// The pre-existing Transcription task/reminder entry points share these same receipts.
$map=artist_listening_transcript_page_map(artist_listening_v172_segments($pdo,(int)$ctx['job']['session_id']));$master=artist_listening_v237_analysis_status($pdo,(int)$ctx['job']['session_id'],$map)['master'];transcription_deeper_review_item_v307($pdo,(int)$ctx['job']['session_id'],$master,'qa','qa-open','accepted');
$q=$pdo->prepare("INSERT INTO chat_messages(conversation_id,user_id,role,message,context_json) VALUES(11,1,'user','Remind me about this call finding tomorrow','{}')");$q->execute();$mid=(int)$pdo->lastInsertId();
$r=vp3_transcript_action_chat_v1($pdo,user(),$principal,['operation'=>'item_action','plugin'=>'qa','item_id'=>'qa-open','action'=>'reminder','schedule'=>$schedule],(int)$ctx['job']['session_id'],['conversation_id'=>11,'chat_user_message_id'=>$mid,'operator_owner_query'=>'Remind me about this call finding tomorrow']);
c(!$r['tool_receipt']['changes_applied']&&followthrough_counts()===[1,1],'ordinary Transcription reminder action recognizes the existing canonical call reminder');
$r=vp3_transcript_reviewed_action_v1($pdo,user(),$principal,(int)$ctx['job']['session_id'],['operation'=>'item_action','plugin'=>'qa','item_id'=>'qa-open','action'=>'agent_task'],['conversation_id'=>11]);
c(!empty($r['existing'])&&followthrough_counts()===[1,1],'ordinary Transcription task action recognizes the existing task receipt');

// Force a failure after native task insertion but before its source receipt: every domain write rolls back.
$fault=objective_fixture();preparation_canonical($fault);$r=followthrough_prepare_task('Must roll back');$counts=followthrough_counts();$pdo->failMasterWrite=true;
$r=followthrough_turn('Yes');$pdo->failMasterWrite=false;
c(followthrough_kind($r)==='blocked'&&followthrough_counts()===$counts,'source-receipt failure rolls back the canonical task instead of reporting partial success');
$r=followthrough_turn('Yes');c(followthrough_counts()===$counts&&!$r['tool_receipt']['changes_applied'],'failed handoff has no automatic retry');
// Exercise the private review endpoint against a real signed browser call.
$wrap=objective_fixture();$target=['call_id'=>$wrap['public']];
$read=action('operator_review',['mode'=>'load']+$target);
c($read['contact_id']===$wrap['contact']&&$read['review']['revision']===0,'review starts empty and recognizes the saved caller');
$target['binding']=$read['binding'];
$draft=['mode'=>'save','revision'=>0,'summary'=>'Confirmed quote','outcome'=>'follow_up','notes'=>'Private','next_step'=>'Ask about timing']+$target;
bad(fn()=>action('operator_review',['conversation_id'=>0]+$draft),'no review outside its chat');
bad(fn()=>action('operator_review',$draft,2),'other owner denied');
bad(fn()=>action('operator_review',['binding'=>'wrong']+$draft),'stale contact or line denied');
bad(fn()=>api('GET',['action'=>'operator_review']+$draft),'private review blocks GET');
bad(fn()=>action('operator_review',['csrf_token'=>'']+$draft),'private review requires CSRF');
$write=action('operator_review',$draft);
c($write['review']['revision']===1&&$write['review']['notes']==='Private','review saves only on explicit write');
bad(fn()=>action('operator_review',$draft),'another device cannot overwrite a later review');
$pref=['mode'=>'preference','style'=>'warm','guidance'=>'Mornings only','revision'=>0]+$target;
action('operator_review',$pref);
bad(fn()=>action('operator_review',$pref),'stale coaching rejected');
foreach(['task','reminder','appointment'] as $kind){
    $item=['mode'=>$kind,'title'=>'Confirm next appointment','start_local'=>gmdate('Y-m-d\TH:i',time()+86400),'timezone'=>'UTC','duration'=>30]+$target;
    $receipt=action('operator_review',$item)['receipt'];$again=action('operator_review',$item)['receipt'];
    c($receipt['id']>0&&!$receipt['repeat']&&$again['repeat']&&$again['id']===$receipt['id'],'single verified follow-up '.$kind);
}
$brief=action('operator_review',['mode'=>'brief','number_id'=>1,'contact_id'=>$wrap['contact']]);
c($brief['preference']['style']==='warm'&&$brief['history'][0]['summary']==='Confirmed quote'&&!isset($brief['history'][0]['notes']),'contact briefing recalls approved instructions and excludes private notes');
c(in_array('Confirm next appointment',$brief['tasks'],true),'the next briefing includes the open task');
c(($brief['appointments'][0]['title']??'')==='Confirm next appointment','brief includes the authorized Calendar commitment');
$pdo->exec('CREATE TEMPORARY TABLE agent_email_triage_v1(owner_user_id INTEGER,connection_id INTEGER,grant_key VARCHAR(64),sender_address VARCHAR(254),subject VARCHAR(240),received_ms BIGINT)');
$pdo->exec("INSERT INTO agent_email_triage_v1 VALUES(1,1,'active','alex@example.test','Delivery',1),(1,1,'previous','alex@example.test','Old grant',2),
    (2,1,'active','alex@example.test','Wrong owner',3),(1,1,'active','other@example.test','Other sender',4),(1,2,'active','alex@example.test','Other inbox',5)");
c(array_column(vp3_call_review_headers_v1($pdo,[1,1,'active'],'Alex@example.test'),'subject')===['Delivery'],'only matching authorized Gmail headers enter a briefing');
$cleared=action('operator_review',['revision'=>1,'style'=>'default','guidance'=>'']+$pref);
c($cleared['preference']['guidance']===''&&$cleared['preference']['style']==='default','forget contact coaching');
// Learning uses explicit owner feedback with the existing private call authority, never the Q&A report.
$learnRead=static fn(array $where)=>action('operator_review',['mode'=>'load']+$where)['learning'];
$learnBrief=static fn()=>action('operator_review',['mode'=>'brief','number_id'=>1,'contact_id'=>$wrap['contact']])['learning'];
$learnWrite=static fn(array $data)=>action('operator_review',$data)['learning'];
$initial=$learnRead($target);
c($initial['eligible']&&$initial['suggestions']===['Which day works?','Who will attend?']&&!$initial['lesson']['saved']&&!$initial['calls'],'original bound questions remain unscored until confirmed');
$goal=static fn(string $text,string $status)=>compact('text','status');
$entry=['mode'=>'learn','revision'=>0,'goals'=>[$goal('Which day works?','achieved'),$goal('Who will attend?','partial'),
    $goal('Delivery slot','missed'),$goal('Backup venue','unknown')],'worked'=>'Offer two days','change'=>'Get attendee names first'];
$first=$entry+$target;
bad(fn()=>$learnWrite(['revision'=>'0']+$first),'strict lesson revisions');
bad(fn()=>$learnWrite(['goals'=>[$goal('Why?','missed'),$goal(' WHY  ','achieved')]]+$first),'duplicate objectives are rejected');
bad(fn()=>$learnWrite(['goals'=>[$goal('When','success')]]+$first),'unrecognized grade rejected');
bad(fn()=>$learnWrite(['goals'=>array_fill(0,13,$goal('why','unknown'))]+$first),'bound objective count');
bad(fn()=>$learnWrite(['goals'=>[],'worked'=>'','change'=>'']+$first),'no empty implicit feedback');
bad(fn()=>$learnWrite(['change'=>str_repeat('x',501)]+$first),'bound feedback');
bad(fn()=>$learnWrite(['used'=>'other-contact']+$first),'cannot attribute results to a foreign strategy');
bad(fn()=>action('operator_review',$first,2),'other account cannot learn');
bad(fn()=>$learnWrite(['conversation_id'=>12,'agent_id'=>7]+$first),'other Chat cannot edit the call');
bad(fn()=>$learnWrite(['binding'=>str_repeat('a',64)]+$first),'learning requires the verified contact binding');
bad(fn()=>$learnWrite(['csrf_token'=>'']+$first),'no feedback without CSRF');
$pdo->prepare("UPDATE phone_browser_calls_v1 SET state='answered' WHERE id=?")->execute([$wrap['id']]);
c(!$learnRead($target)['eligible'],'before carrier completion feedback is disabled');
bad(fn()=>$learnWrite($first),'live call cannot create a result');
$pdo->prepare("UPDATE phone_browser_calls_v1 SET state='completed' WHERE id=?")->execute([$wrap['id']]);
$recorded=$learnWrite(['notes'=>'ignore me','suggested_version'=>'fake','rate'=>100]+$first);
c($recorded['totals']===['achieved'=>1,'partial'=>1,'missed'=>1,'unknown'=>1]&&array_column($recorded['open'],'text')===['Who will attend?','Delivery slot'],'graded objectives stay distinct and unknowns never count as misses');
bad(fn()=>$learnWrite($first),'concurrent overwrite rejected');
$snapshot=$learnBrief();
c($snapshot['calls']===1&&$snapshot['latest']['change']===$entry['change']&&!$snapshot['strategies']&&!$snapshot['suggested_version'],'explicit feedback improves preparation without silently creating a strategy');
foreach(['ignore me','Private','Confirmed quote','Friday works','Saved call report',$wrap['public']] as $secret)
    c(!str_contains(json_encode($snapshot,JSON_THROW_ON_ERROR),$secret),'learning excludes private and unapproved call content');
$pdo->exec("INSERT INTO chat_conversations VALUES(6194,1,NULL,'Another private chat','2026-01-01','2026-01-01')");
$other=action('operator_review',['mode'=>'brief','number_id'=>1,'contact_id'=>$wrap['contact'],'conversation_id'=>6194,'agent_id'=>0])['learning'];
c(!$other['calls']&&!$other['open'],'same contact in another Chat has no lessons');
$create=['mode'=>'strategy','strategy_id'=>'','revision'=>0,'title'=>'Two options','approach'=>'Offer Tuesday and Friday.']+$target;
$method=$learnWrite($create)['strategies'][0];
bad(fn()=>$learnWrite($create),'a repeated create does not duplicate a strategy');
c($method['uses']===0&&!$learnBrief()['suggested_version'],'saving alone does not imply usage');
$next=objective_fixture($wrap);
$nextTarget=['call_id'=>$next['public'],'binding'=>$target['binding']];
$win=['goals'=>[$goal(' WHO will attend ','achieved'),$goal('Delivery slot','achieved')],'used'=>$method['version'],'worked'=>'Two dates','change'=>'']+$entry;
$one=$learnWrite($win+$nextTarget);
c(!$one['open']&&$one['calls']===2&&$one['strategies'][0]['wins']===1&&!$one['suggested_version'],'later success closes both earlier goals without recommending from one observation');
$last=objective_fixture($wrap);
$lastTarget=['call_id'=>$last['public'],'binding'=>$target['binding']];
$two=$learnWrite($win+$lastTarget);
c($two['strategies'][0]['rated']===2&&$two['suggested_version']===$method['version'],'two confirmed successful calls suggest this exact approach');
$performance=static fn()=>action('operator_review',['mode'=>'insights','number_id'=>1]+$target);
$ranked=$performance()['strategies'][0];
c(in_array($create['approach'],$performance()['practice']['choices'],true),'practice reuses the exact reported successful version');
c($ranked['wins']===2&&$ranked['suggested']&&$ranked['approach']===$create['approach'],'dashboard uses the verified current strategy version');
$changed=$learnWrite(['revision'=>1,'used'=>$method['version'],'change'=>'Outdated']+$first);
c($changed['calls']===3&&$changed['strategies'][0]['uses']===3&&$changed['strategies'][0]['rated']===2&&!$changed['open']&&$changed['latest']['worked']==='Two dates','older edits do not reorder goals or miscount unknowns');
$revised=$learnWrite(['revision'=>1,'goals'=>[$goal('Delivery slot','partial')]]+$win+$lastTarget);
c(!$revised['suggested_version']&&count($revised['open'])===1&&$revised['strategies'][0]['wins']===1,'a correction immediately changes suggestions and open goals');
c(!$performance()['strategies'][0]['suggested']&&$performance()['strategies'][0]['rated']===2,'correction withdraws recommendation and unassessed calls stay out');
$erase=['mode'=>'forget','revision'=>2]+$lastTarget;
$forgot=$learnWrite($erase);
c($forgot['calls']===2&&!$forgot['open']&&!$forgot['lesson']['saved']&&$forgot['lesson']['revision']===3,'forget removes just this observation and refreshes the briefing');
bad(fn()=>$learnWrite(['revision'=>2]+$win+$lastTarget),'stale editor cannot resurrect forgotten feedback');
$edit=['strategy_id'=>$method['strategy_id'],'revision'=>1,'approach'=>'Ask for three dates']+$create;
$newMethod=$learnWrite($edit)['strategies'][0];
c($newMethod['uses']===0&&$newMethod['version']!==$method['version'],'edited approach cannot inherit past wins');
bad(fn()=>$learnWrite(['revision'=>3]+$win+$lastTarget),'cannot attribute a new result to an obsolete strategy version');
bad(fn()=>$learnWrite($edit),'strategy updates are revision protected');
c(!$performance()['strategies'][0]['uses']&&$performance()['history'][0]['strategy']==='Earlier strategy version','a different strategy version never receives retroactive credit');
c(!in_array($last['public'],array_column($performance()['history'],'call_id'),true),'forgotten call removed from history');
$delete=['mode'=>'remove_strategy','revision'=>2]+$edit;
c(!$learnWrite($delete)['strategies']&&!str_contains(json_encode($learnBrief()),'Ask for three dates'),'removed strategies leave no reusable text');
bad(fn()=>$learnWrite($delete),'strategy removal cannot be replayed');
$pdo->prepare("UPDATE phone_operator_agendas_v1 SET questions='New question?',revision=revision+1 WHERE contact_id=?")->execute([$wrap['contact']]);
$pdo->prepare("DELETE FROM phone_call_learning_v1 WHERE call_id=?")->execute([$last['id']]);
c(!$learnRead($lastTarget)['suggestions'],'a changed agenda is never presented as the original plan');
$pdo->prepare("UPDATE phone_browser_calls_v1 SET provider_call_sid=? WHERE id=?")->execute(['CA'.bin2hex(random_bytes(16)),$next['id']]);
c($learnBrief()['calls']===1&&!$learnRead($nextTarget)['available'],'changed carrier binding hides the stale contribution');
$amb=objective_fixture(null,true,true);
$ambReview=action('operator_review',['mode'=>'load','call_id'=>$amb['public']]);
c(!$ambReview['learning']['available'],'an ambiguous CRM number cannot collect lessons');
bad(fn()=>$learnWrite($entry+['call_id'=>$amb['public'],'binding'=>$ambReview['binding']]),'ambiguous numbers cannot be learned from');
echo 'OPERATOR_FOLLOWTHROUGH=PASS ('.($checks-$before).' additional checks)'.PHP_EOL;

// A trial starts only from current evidence. Confirming actual use belongs to the same transaction as the grade.
$trialBefore=$checks;
$seed=objective_fixture();$context=['number_id'=>1,'contact_id'=>$seed['contact']];
$snapshot=action('operator_review',['mode'=>'brief']+$context);
$context['binding']=$snapshot['binding'];
$briefTrial=static fn()=>action('operator_review',['mode'=>'brief']+$context)['learning']['improvement'];
$choose=static fn(array $view,string $decision,array $params=[])=>$learnWrite($params+['mode'=>'improvement','decision'=>$decision,'token'=>$view['token']]+$context)['improvement'];
$assess=static function(array $fixture,string $status,array $params=[])use($learnWrite,$context,$goal){
    return $learnWrite($params+['mode'=>'learn','revision'=>0,'goals'=>[$goal('Who will attend?',$status)],'call_id'=>$fixture['public'],'binding'=>$context['binding']])['improvement'];
};
$another=static function(bool $later=false)use($seed,$pdo){
    $f=objective_fixture($seed);
    // The shared fixture normally backdates each signed call by 20 seconds.
    if($later)$pdo->prepare('UPDATE phone_browser_calls_v1 SET created_epoch=? WHERE id=?')->execute([time(),$f['id']]);
    return $f;
};
$inspect=static fn(array $fixture)=>$learnRead(['call_id'=>$fixture['public']]);
$pending=$another();
c($briefTrial()['state']==='idle','no manufactured pattern on first load');
c($assess($seed,'achieved')['state']==='idle','success alone does not generate changes');
$poor=$another();
c($assess($poor,'partial',['change'=>'Ask for names first'])['state']==='idle','one unmet objective is insufficient');
$miss=$another();
$suggestion=$assess($miss,'missed',['goals'=>[$goal('WHO  will attend','missed')]]);
c($suggestion['state']==='proposed'&&$suggestion['reason']==='missed'&&$suggestion['before']===['achieved'=>1,'partial'=>1,'missed'=>1,'rated'=>3],'case, whitespace and punctuation normalized for a comparable baseline');
$unrated=$another();
c($assess($unrated,'unknown')['token']===$suggestion['token'],'unassessed results have no vote');
$draftTrial=['instruction'=>'Ask first, then repeat all names.'];
bad(fn()=>$choose($suggestion,'start',['instruction'=>'']),'approval requires an instruction');
bad(fn()=>$choose($suggestion,'start',['instruction'=>str_repeat('x',501)]),'bound trial instruction');
bad(fn()=>$choose($suggestion,'start',['binding'=>'other']+$draftTrial),'trial approval is bound to the line and contact');
bad(fn()=>$choose($suggestion,'start',['csrf_token'=>'']+$draftTrial),'trial approval requires CSRF');
bad(fn()=>$choose($suggestion,'keep'),'a proposal cannot skip the trial');
$changed=$assess($miss,'partial',['revision'=>1,'change'=>'Ask for names first']);
c($changed['reason']==='repeated_feedback'&&$changed['instruction']==='Ask for names first','same owner feedback on two unmet calls supplies the editable proposal');
bad(fn()=>$choose($suggestion,'start',$draftTrial),'stale evidence cannot authorize a trial');
require __DIR__.'/phone-operator-insights-v1.php';
require __DIR__.'/phone-operator-app-v1.php';
$skip=$choose($changed,'skip');
c($skip['state']==='idle'&&$briefTrial()['has_hidden'],'dismissal persists for the same evidence');
c(!isset($dash8($detail8)['trial']['instruction']),'dismissed proposals stay out of insights');
$restored=$choose($skip,'restore');
c($restored['state']==='proposed'&&$restored['token']!==$changed['token'],'restore generates a fresh decision');
$activeTrial=$choose($restored,'start',$draftTrial+['before'=>['rated'=>99],'version'=>'forged','through_id'=>0]);
$version=$activeTrial['version'];
c(in_array($draftTrial['instruction'],$dash8($detail8)['practice']['choices'],true),'an approved trial personalizes practice without granting calling permissions');
c($activeTrial['state']==='trying'&&$activeTrial['before']['rated']===3&&$activeTrial['instruction']===$draftTrial['instruction']&&$version!=='forged','only owner text crosses into a server-bound trial');
c($briefTrial()['version']===$version&&$briefTrial()['after']['rated']===0,'approving changes the next private briefing without claiming success');
bad(fn()=>$choose($restored,'start',$draftTrial),'approval cannot be replayed');
bad(fn()=>$choose($activeTrial,'keep'),'no early adoption');
$foreign=action('operator_review',['mode'=>'brief','agent_id'=>0,'conversation_id'=>6194,'number_id'=>1,'contact_id'=>$seed['contact']]);
c($foreign['learning']['improvement']['state']==='idle','another private Chat cannot see this trial');
bad(fn()=>$choose($activeTrial,'stop',['binding'=>$foreign['binding'],'agent_id'=>0,'conversation_id'=>6194]),'another Chat cannot use this decision token');
bad(fn()=>action('operator_review',['mode'=>'improvement','decision'=>'stop','token'=>$activeTrial['token']]+$context,2),'another owner cannot stop the trial');
$claimed=['improvement_used'=>$version];
c(!$inspect($pending)['improvement']['can_use'],'pre-existing, ungraded calls cannot participate');
bad(fn()=>$assess($pending,'achieved',$claimed),'backfilling old feedback cannot improve results');
$old=$another();
bad(fn()=>$assess($old,'achieved',$claimed),'late synchronization of an earlier call cannot claim use');
$one=$another(true);
c($inspect($one)['improvement']['can_use'],'a later completed call can confirm use');
bad(fn()=>$assess($one,'achieved',['improvement_used'=>'forged']),'only the live version can claim a result');
bad(fn()=>$assess($one,'unknown',$claimed),'unknown results are never attributed');
bad(fn()=>$assess($one,'achieved',['goals'=>[$goal('Other objective','achieved')]]+$claimed),'unrelated goals cannot be credited');
c(!$inspect($one)['lesson']['saved'],'invalid association rolls the entire feedback write back');
c(!$assess($one,'achieved')['after']['rated'],'a matching success with no reported use does not count');
$r1=$assess($one,'achieved',['revision'=>1]+$claimed);
c($r1['after']['rated']===1&&$r1['confirmed']&&$r1['delta']===null,'one verified result with no premature comparison');
bad(fn()=>$assess($one,'missed',['revision'=>1]+$claimed),'stale feedback cannot double count a trial call');
$two=$another(true);$three=$another(true);$four=$another(true);
$r2=$assess($two,'partial',$claimed);
c($r2['after']['rated']===2&&$r2['state']==='trying','a partial result counts as assessed but not achieved');
$r3=$assess($three,'achieved',$claimed);
c($r3['state']==='review'&&$r3['after']['achieved']===2&&$r3['delta']===33,'compare exact 2 of 3 with 1 of 3 using percentage points');
c(!$inspect($four)['improvement']['can_use'],'guidance waits for review after three assessed uses');
bad(fn()=>$assess($four,'achieved',$claimed),'a fourth result cannot displace a completed trial');
$corrected=$assess($three,'missed',['revision'=>1]+$claimed);
c($corrected['delta']===0&&$corrected['after']['rated']===3,'corrections replace the same observation');
bad(fn()=>$choose($r3,'keep'),'a stale comparison cannot be adopted');
$worse=$assess($one,'partial',['revision'=>2]+$claimed);
c($worse['delta']===-33,'show deterioration honestly');
$recheck=$assess($one,'achieved',['revision'=>3]+$claimed);
$kept=$choose($recheck,'keep');
c($kept['state']==='kept'&&$briefTrial()['state']==='kept'&&!$kept['can_use'],'keeping is explicit and does not extend the sample');
$corrected=$assess($three,'achieved',['revision'=>2]+$claimed);
c($corrected['state']==='review'&&$corrected['delta']===33&&!$corrected['revision_idea'],'changed results require a fresh decision');
$restoredGrade=$assess($three,'missed',['revision'=>3]+$claimed);
c($restoredGrade['state']==='review'&&$restoredGrade['revision_idea']!=='','restoring an old grade cannot silently reinstate the prior approval');
$removed=$assess($three,'achieved',['revision'=>4,'improvement_used'=>'']);
c($removed['after']['rated']===2&&$removed['state']==='trying','withdrawing use removes credit and reopens one slot');
$assess($four,'achieved',$claimed);
$forgotten=$assess($two,'partial',['mode'=>'forget','revision'=>1]);
c($forgotten['after']['rated']===2&&$forgotten['after']['partial']===0,'forgetting feedback erases its contribution');
$paused=$assess($poor,'partial',['mode'=>'forget','revision'=>1]);
c($paused['state']==='paused'&&!$paused['instruction']&&!$paused['can_use'],'missing baseline evidence pauses guidance and suppresses the approved copy');
$stopped=$choose($paused,'stop');
c($stopped['state']==='idle'&&!str_contains(json_encode($briefTrial()),$draftTrial['instruction']),'stop discards the trial instruction');
bad(fn()=>$choose($paused,'stop'),'stale undo denied');
bad(fn()=>$assess($another(true),'achieved',$claimed),'stopped trials cannot gain new results');
$assess($another(true),"partial");$assess($another(true),"partial");
$partial=$assess($another(true),'partial');
c($partial['reason']==='partial','repeated partial results prompt a specific clarification approach');
$restart=$choose($partial,'start',$draftTrial);
c($restart['version']!==$version&&!$restart['after']['rated'],'restarting cannot inherit prior results');
$retryClaim=['improvement_used'=>$restart['version']];
foreach(['partial','missed','missed'] as $grade)$flat=$assess($another(true),$grade,$retryClaim);
c($flat['state']==='review'&&$flat['revision_idea']!==''&&$flat['delta']<0,'a poor trial offers a different, unapproved approach');
bad(fn()=>$choose($flat,'revise',$draftTrial),'identical wording cannot start a new round');
$retest=$choose($flat,'revise',['instruction'=>$flat['revision_idea']]);
c($retest['state']==='trying'&&$retest['round']===2&&$retest['version']!==$flat['version']&&$retest['before']===$flat['before']&&!$retest['after']['rated'],'explicit revision keeps the comparison group and resets use counts');
bad(fn()=>$assess($another(true),'achieved',$retryClaim),'the prior version is rejected after a revision');
$choose($retest,'stop');
c($briefTrial()['state']==='idle','stop avoids immediately repeating the same suggestion');
c($assess($another(true),'achieved')['state']==='idle','a later successful result suppresses the obsolete suggestion');
echo 'OPERATOR_IMPROVEMENT=PASS ('.($checks-$trialBefore).' additional checks)'.PHP_EOL;

// Exercise the actual browser carrier callbacks, live consent and model guard before grading any coaching.
$coachBefore=$checks;
$coachee=objective_fixture();
$coachBase=['number_id'=>1,'contact_id'=>$coachee['contact']];
$coachBase['binding']=action('operator_review',['mode'=>'brief']+$coachBase)['binding'];
$oldCoach=objective_fixture($coachee);
foreach([$coachee,$oldCoach] as $cFixture){
    $change=$learnWrite(['mode'=>'learn','call_id'=>$cFixture['public'],'revision'=>0,'goals'=>[$goal('Who will attend?','missed')],
        'worked'=>'Do not send this private note','change'=>'Confirm each attendee.']+$coachBase)['improvement'];
}
$activeCoach=$learnWrite(['mode'=>'improvement','decision'=>'start','token'=>$change['token'],'instruction'=>'Ask for each name.']+$coachBase)['improvement'];
$pdo->exec("UPDATE phone_operator_live_sessions_v1 SET state='closed',reserved_seconds=0");
vp3_phone_recording_save_policy_v1($pdo,user(),7,['enabled'=>true,'retain_audio'=>true,'transcribe'=>true,'analyze'=>false]);
$liveCoach=objective_fixture($coachee,true,false,true);
$publicCoach=$liveCoach['public'];
$coachRead=['mode'=>'coach','call_id'=>$publicCoach];
$getPlan=static fn()=>action('operator_review',$coachRead);
// Reproduce a pre-upgrade MySQL decision column with a different collation from the call ledger.
if($mysql)$pdo->exec('ALTER TABLE phone_operator_decisions_v1 MODIFY call_sid VARCHAR(40) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NOT NULL');
$training7=action('operator_review',['mode'=>'brief']+$coachBase)['learning']['guidance'];
c($training7['state']==='off'&&$training7['methods'][0]['version']===$activeCoach['version'],'trial is available for explicit consideration only');
$grant7=['mode'=>'guidance','decision'=>'approve','call_kind'=>'both','call_limit'=>1,
    'revision'=>$training7['revision'],'method_key'=>$training7['methods'][0]['key']]+$coachBase;
bad(fn()=>action('operator_review',$grant7,2),'other owner cannot approve Agent calls');
bad(fn()=>action('operator_review',['csrf_token'=>'']+$grant7),'CSRF required for guidance');
c($learnWrite($grant7)['guidance']['state']==='active','grant the exact approved trial to both eligible kinds');
$plan6=$getPlan();
c(array_column($plan6['goals'],'text')===['Who will attend?','Which day works?'],'current agenda, unresolved feedback and approved trial merge by objective');
c($plan6['methods'][0]['approach']==='Ask for each name.'&&!str_contains(json_encode($plan6),'Do not send'),'approved words without private feedback');
bad(fn()=>action('operator_review',$coachRead,2),'no other owner');
bad(fn()=>action('operator_review',['conversation_id'=>12,'agent_id'=>7]+$coachRead),'no foreign Chat');
bad(fn()=>action('operator_review',['call_id'=>$coachee['public']]+$coachRead),'no completed call coaching');
bad(fn()=>action('operator_review',['csrf_token'=>'']+$coachRead),'coaching requires CSRF');
$now6=time();$inputs6=[];$onModel6=null;
$suggest6=static function(array $user,array $evidence,callable $guard)use(&$inputs6,&$onModel6):string{
    $guard();c(!vp3_phone_transaction_active_v1(db()),'coaching model runs outside the owner lock');
    $inputs6[]=$evidence;if($onModel6)$onModel6();
    return 'Could you confirm the names?';
};
$token6='';
$request6=static function(string $action,array $input=[],int $offset=0)use($now6,$pdo,$publicCoach,$suggest6,&$token6){
    $base=['csrf_token'=>'csrf-fixture','agent_id'=>0,'conversation_id'=>11,'call_id'=>$publicCoach,'action'=>$action];
    if($action!=='start')$base['token']=$token6;
    return vp3_operator_live_request_v1($pdo,user(),'POST',$input+$base,'csrf-fixture',static fn()=>'We have a guest list.',$now6+$offset,$suggest6);
};
$token6=$request6('start',['consent_attested'=>true,'suggestions_attested'=>true,'capture_mode'=>'remote'])['token'];
$chunk6=static fn($seq,$at)=>$request6('chunk',['seq'=>$seq,'pcm'=>base64_encode(str_repeat("\0",128000))],$at)['receipts'];
$r6=$chunk6(1,4);
$choose6=['token'=>$plan6['token'],'goal'=>$plan6['goals'][0]['key'],'method'=>$activeCoach['version']];
$ask6=static fn($selection)=>$request6('suggest',['receipts'=>$r6,'coach'=>$selection],5);
foreach([['method'=>'bad'],['token'=>'old'],['goal'=>$plan6['goals'][1]['key']],['instruction'=>'Injected']] as $fault)
    bad(fn()=>$ask6($fault+$choose6),'reject stale, unbound or client-supplied content');
c(!$inputs6,'unapproved coaching never dispatches a model request');
$reply6=$ask6($choose6);
c($inputs6[0]['private_coaching']===['objective'=>'Who will attend?','approach'=>'Ask for each name.'],'only the selected goal and current trial reach private model');
c(!str_contains(json_encode($inputs6),'Do not send')&&!str_contains(json_encode($inputs6),'Which day'),'private notes and other agenda items stay local');
c(isset($reply6['coaching']['proof'])&&!isset($reply6['speech_proof'])&&!$reply6['speech_enabled'],'private coaching cannot grant speech');
bad(fn()=>$ask6($choose6),'no replay of the same caption');
$more6=$chunk6(2,27);
$withdrawn7=null;
$onModel6=static function()use(&$withdrawn7,$learnWrite,$activeCoach,$coachBase){
    try{$withdrawn7=$learnWrite(['mode'=>'improvement','decision'=>'stop','token'=>$activeCoach['token']]+$coachBase);}
    catch(Throwable $e){$withdrawn7=$e;throw $e;}
};
denies(fn()=>$request6('suggest',['coach'=>$choose6,'receipts'=>$more6],29),409,'removing trial during provider wait suppresses the result');
if($withdrawn7 instanceof Throwable)throw $withdrawn7;
c(($withdrawn7['guidance']['state']??null)==='off','stopping during inference must commit the withdrawal');
$assist6=vp3_operator_live_assist_row_v1($pdo,$liveCoach['id']);
c(count($inputs6)===2&&!(int)$assist6['suggestion_pending']&&(int)$assist6['suggestion_attempts']===2,'late reply revoked and billed attempt remains spent');
c(!$getPlan()['methods'],'removed approach no longer present');
$stopped7=action('operator_review',['mode'=>'brief']+$coachBase)['learning']['guidance'];
c($stopped7['state']==='off'&&!$stopped7['methods'],'stopping the private trial also withdraws the call grant');
bad(fn()=>$learnWrite(['revision'=>$stopped7['revision']]+$grant7),'stale trial cannot be reapproved');
$finish6=static function(array $f)use($pdo){
    $status=form($f['child'],['ParentCallSid'=>$f['parent'],'CallStatus'=>'completed','CallDuration'=>'38']);
    c(vp3_phone_browser_status_v1($pdo,$status,signature('status',$status,$f['public']),$f['public'])['accepted'],'signed completed call');
};
$rating6=$reply6['coaching']+['rating'=>'helped'];
$grade6=['mode'=>'learn','revision'=>0,'call_id'=>$publicCoach,'goals'=>[$goal('Who will attend?','achieved')],'coaching'=>[$rating6]]+$coachBase;
bad(fn()=>$learnWrite($grade6),'live calls cannot record grades');
$finish6($liveCoach);
bad($getPlan,'a closed call cannot reopen private coaching');
bad(fn()=>$learnWrite(['revision'=>1,'call_id'=>$coachee['public']]+$grade6),'receipt cannot be moved to an earlier call');
foreach([['proof'=>'fake'],['goal'=>str_repeat('0',64)],['seq'=>2],['rating'=>'invalid']] as $fault)
    bad(fn()=>$learnWrite(['coaching'=>[$fault+$rating6]]+$grade6),'invalid proof, objective, sequence or rating rolls back');
bad(fn()=>$learnWrite(['coaching'=>[$rating6,$rating6]]+$grade6),'no duplicated receipt');
bad(fn()=>$learnWrite(['goals'=>[$goal('Another goal','achieved')]]+$grade6),'cannot assign a grade to another objective');
c(!$learnRead(['call_id'=>$publicCoach])['lesson']['saved'],'invalid receipts leave no partial grade');
$graded6=$learnWrite($grade6);
c($graded6['coaching']===['used'=>1,'helped'=>1,'rated'=>1,'dismissed'=>0,'assessed'=>1,'achieved'=>1],'only a verified and explicitly graded suggestion contributes');
$stored6=$pdo->query('SELECT lesson FROM phone_call_learning_v1 WHERE call_id='.(int)$liveCoach['id'])->fetchColumn();
foreach(['We have a guest list','Could you confirm','Ask for each name',$rating6['proof']] as $private)
    c(!str_contains($stored6,$private),'no live speech, suggestion or secret in persisted grades');
$correct6=$learnWrite(['revision'=>1,'goals'=>[$goal('WHO will attend','missed')],'coaching'=>[['rating'=>'unhelpful']+$rating6]]+$grade6);
c(!$correct6['coaching']['helped']&&!$correct6['coaching']['achieved']&&$correct6['coaching']['used']===1,'corrections replace ratings');
$skip6=$learnWrite(['revision'=>2,'coaching'=>[['rating'=>'dismissed']+$rating6]]+$grade6);
c(!$skip6['coaching']['used']&&!$skip6['coaching']['assessed']&&$skip6['coaching']['dismissed']===1,'dismissed prompts earn no success');
$unrated6=$learnWrite(['revision'=>3,'coaching'=>[['rating'=>'used']+$rating6],'goals'=>[$goal('Who will attend?','unknown')]]+$grade6);
c(!$unrated6['coaching']['assessed']&&!$unrated6['coaching']['rated']&&$unrated6['coaching']['used']===1,'unassessed uses are separate');
$forget6=$learnWrite(['revision'=>4,'mode'=>'forget']+$grade6);
c(!array_sum($forget6['coaching']),'forget clears the coaching contribution');
$coachStrategy=$learnWrite(['mode'=>'strategy','strategy_id'=>'','revision'=>0,'title'=>'Two dates','approach'=>'Offer two dates.']+$coachBase)['strategies'][0];
$strategyCall=objective_fixture($coachee,true,false,true);
$scope6=vp3_phone_workspace_scope_v1($pdo,user(),['conversation_id'=>11,'agent_id'=>0]);
$stPlanRead=['mode'=>'coach','call_id'=>$strategyCall['public']];
$strategyPlan=action('operator_review',$stPlanRead);
$stSelected=['token'=>$strategyPlan['token'],'method'=>$coachStrategy['version'],'goal'=>$strategyPlan['goals'][0]['key']];
$stCall=readcall($strategyCall['public']);
$resolve6=static fn($selection)=>vp3_phone_workspace_atomic_v1($pdo,static fn()=>vp3_call_coach_context_v1($pdo,$scope6,$stCall,$selection))['context'];
c($resolve6($stSelected)===['objective'=>'Which day works?','approach'=>'Offer two dates.'],'selecting a saved method shares only its current approach');
c($resolve6(['method'=>'']+$stSelected)===['objective'=>'Which day works?'],'objective-only mode omits strategies');
bad(fn()=>$resolve6($choose6),'private token from another call rejected');
$learnWrite(['mode'=>'strategy','strategy_id'=>$coachStrategy['strategy_id'],'revision'=>1,'title'=>'Two dates','approach'=>'Agree on two dates.']+$coachBase);
bad(fn()=>$resolve6($stSelected),'stale method blocked after another tab edited it');
$pair=$graded6['lesson']['coaching'][0];
c($pair['label']==='Who will attend?','rating stays linked to an objective on reopening');
$double=vp3_call_coach_stats_v1([['lesson'=>['coaching'=>[$pair,['seq'=>2]+$pair],'goals'=>$grade6['goals']]]]);
c($double['used']===2&&$double['helped']===2&&$double['assessed']===1&&$double['achieved']===1,'two suggestions on one goal yield only one recorded outcome');
$past6=static fn($c)=>vp3_operator_live_history_context_v1($pdo,$c,time()+3);
c(count($past6($stCall))===3,'prior call metadata capped at three');
foreach(['phone_number_id'=>2,'phone_e164'=>'+16025550888','conversation_id'=>6194,'chat_agent_id'=>7] as $key=>$changed)
    c(!$past6([$key=>$changed]+$stCall),'prior metadata excluded when '.$key.' changes');
$finish6($strategyCall);
echo 'OPERATOR_COACH=PASS ('.($checks-$coachBefore).' additional checks)'.PHP_EOL;
