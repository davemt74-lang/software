<?php
declare(strict_types=1);
define('VP3_TASK_CONTROLS_FIXTURE_ONLY_V2',true);
require __DIR__.'/agent-task-controls-v1.php';
$u=['id'=>1,'is_active'=>1];$now=new DateTimeImmutable('2026-12-03T01:00:00Z');$checks=0;
// Exercise the actual foreground reference and the same owner ledger as the worker.
require_once dirname(__DIR__).'/includes/agent-chat-boundary-v380.php';
require_once dirname(__DIR__).'/includes/agent-working-context-v1.php';
require_once dirname(__DIR__).'/includes/agent-capability-chat-v1.php';
require_once dirname(__DIR__).'/includes/participant-updates-v1.php';
require_once dirname(__DIR__).'/includes/cognitive-presentation-firewall-v2590.php';
require_once dirname(__DIR__).'/includes/cognitive-presentation-v510.php';
function user_agent_principal_v236($u,$a){return ['owner_user_id'=>$u['id'],'kind'=>$a?'user_agent':'system','agent_id'=>$a['id']??0];}
function user_agent_get_v236($pdo,$owner,$id){return $owner===1&&$id===7?['id'=>7,'is_active'=>1]:null;}
$pdo->exec("INSERT INTO chat_conversations VALUES(51,1,NULL,''),(52,1,NULL,'');
    UPDATE agent_reminders_v1 SET status='cancelled';
    INSERT INTO agent_reminders_v1(id,owner_user_id,title,timezone,start_local,recurrence,delivery,next_at,status,conversation_id,created_at,updated_at)
    VALUES(900,1,'Payment due','UTC','2026-11-26T06:59:00','once','chat','2026-11-26T06:59:00Z','active',0,'2026-11-01','2026-11-01')");
$sys=user_agent_principal_v236($u,null);
$liveCard=static function()use($pdo,$u,&$now){
    $brief=vp3_catch_up_candidates_v1($pdo,$u,now:$now);
    return vp3_cognitive_presentation_live_context_v510($u,0,51,[],$brief,false,$now,[])['attention'];
};
$act=static function($fields,$cid=51)use($pdo,$u,$sys,&$now){
    return vp3_task_controls_execute_v1($pdo,$u,$sys,$cid,$fields,$now);
};
$card=$liveCard();
ck($card['title']==='Payment due'&&$card['control_kind']==='reminder'&&!isset($card['id']),'legacy reminder is actionable without exposing a record ID');
$answer=['action'=>'attention_execute','source_key'=>$card['key'],'choice'=>'remind_in','minutes'=>60,'request_id'=>'remind-payment'];
rejects(fn()=>$act($answer,52),'another Chat cannot consume the live key',409);
rejects(fn()=>$act([...$answer,'minutes'=>0]),'invalid delay rolls back pre-tick materialization');
ck(!$pdo->query('SELECT COUNT(*) FROM agent_reminder_occurrences_v1 WHERE reminder_id=900')->fetchColumn(),'invalid response creates no pending reminder');
$saved=$act($answer);
ck($act($answer)===$saved&&$liveCard()===null,'retry returns the saved receipt and snooze removes the overdue card');
rejects(fn()=>$act([...$answer,'request_id'=>'stale-payment']),'a stale update cannot override the snooze',409);
$now=$now->modify('+60 minutes');
ck($liveCard()['title']==='Payment due','payment resurfaces at the requested time');
ck((int)$saved['record']['reminder']['conversation_id']===51&&reminder_tick_v1($pdo,1,$now)===1&&reminder_tick_v1($pdo,1,$now)===0,
    'the worker delivers an unbound old Chat reminder once to the responding conversation');
$post=(int)$pdo->query('SELECT message_id FROM agent_reminder_occurrences_v1 WHERE reminder_id=900')->fetchColumn();
$read=fn()=> $act(['action'=>'post_read','message_id'=>$post]);
$model=$read();
$again=$act(['action'=>'post_execute','choice'=>'remind_in','minutes'=>10,'message_id'=>$post,
    'revision'=>$model['record']['revision'],'request_id'=>'again-payment']);
rejects($read,'snoozed post controls are not restored before the next delivery',409);
$now=$now->modify('+10 minutes');
ck(reminder_tick_v1($pdo,1,$now)===1&&$liveCard()['title']==='Payment due','the new saved post can schedule another real worker delivery');
rejects($read,'only the new delivery has current actions',409);
$active=$act(['action'=>'attention_execute','source_key'=>$liveCard()['key'],'choice'=>'still_active','request_id'=>'active-payment']);
ck($active['record']['status']==='active'&&$liveCard()===null,'still active remembers the answer across refresh without closing the reminder');
$now=$now->modify('+24 hours');
$done=$act(['action'=>'attention_execute','source_key'=>$liveCard()['key'],'choice'=>'done','request_id'=>'done-payment']);
ck($done['record']['status']==='finished'&&$liveCard()===null,'done closes the legacy one-off and prevents repeat alerts');

$now=$now->modify('+1 hour');
$pdo->exec("INSERT INTO agent_reminders_v1(id,owner_user_id,title,timezone,start_local,recurrence,delivery,next_at,status,conversation_id,created_at,updated_at)
 VALUES(901,1,'Payment due','UTC','2026-11-26T06:59:00','daily','chat','2026-12-05T06:59:00Z','active',51,'2026-11-01','2026-11-01');
 INSERT INTO agent_reminder_occurrences_v1(reminder_id,owner_user_id,scheduled_at,wake_at)
 VALUES(901,1,'2026-12-01T06:59:00Z','2026-12-01T06:59:00Z'),(901,1,'2026-12-02T06:59:00Z','2026-12-02T06:59:00Z')");
$first=$liveCard();
$done=$act(['action'=>'attention_execute','source_key'=>$first['key'],'choice'=>'done','request_id'=>'done-repeat']);
ck($done['record']['status']==='active'&&$liveCard()===null
    &&$pdo->query('SELECT status FROM agent_reminder_occurrences_v1 WHERE reminder_id=901 ORDER BY scheduled_at')->fetchAll(PDO::FETCH_COLUMN)===['pending','done'],
    'Done closes the latest due repeat without marking older payments done or cycling through the backlog');
ck(reminder_tick_v1($pdo,1,$now)===0&&$liveCard()===null,'the worker cannot replay the old installment after Done');
rejects(fn()=>$act(['action'=>'attention_execute','source_key'=>$first['key'],'choice'=>'done','request_id'=>'old-repeat']), 'a stale card cannot advance the series',409);
$beforeRepeat=$now;$now=new DateTimeImmutable('2026-12-05T06:59:00Z');
ck(reminder_tick_v1($pdo,1,$now)===1&&reminder_tick_v1($pdo,1,$now)===0&&$liveCard()['key']!==$first['key'],
    'the next real scheduled repeat appears exactly once');
$act(['action'=>'attention_execute','source_key'=>$liveCard()['key'],'choice'=>'done','request_id'=>'done-repeat-new']);
ck($liveCard()===null&&$pdo->query("SELECT status FROM agent_reminder_occurrences_v1 WHERE reminder_id=901 ORDER BY scheduled_at DESC LIMIT 1")->fetchColumn()==='done',
    'the displayed occurrence and the receipt target the same new installment');
$now=$beforeRepeat;
$pdo->exec("UPDATE agent_reminders_v1 SET status='cancelled' WHERE id=901");
$urgent=$act(['action'=>'save','kind'=>'task','title'=>'Payment due','priority_rating'=>10,'request_id'=>'urgent-payment'])['record'];
ck($liveCard()['control_kind']==='task','urgent Brain task uses the same action row');
$active=$act(['action'=>'attention_execute','source_key'=>$liveCard()['key'],'choice'=>'still_active','request_id'=>'active-task']);
ck($active['record']['status']==='in_progress'&&$liveCard()===null,'still active writes the original task memory and quiets the duplicate prompt');
$now=$now->modify('+25 hours');
$dueKey=$liveCard()['key'];
$scheduled=$act(['action'=>'attention_execute','source_key'=>$dueKey,'choice'=>'remind_in','minutes'=>30,'timezone'=>'America/Phoenix','request_id'=>'urgent-later']);
ck($scheduled['record']['reminder']['next_at']===reminder_utc_v1($now->modify('+30 minutes'))&&$liveCard()===null,'task reminder and the next review agree');
$now=$now->modify('+30 minutes');
$done=$act(['action'=>'attention_execute','source_key'=>$liveCard()['key'],'choice'=>'done','request_id'=>'done-task']);
ck($done['record']['status']==='completed'&&$done['record']['reminder']['status']==='paused'&&$liveCard()===null,'task completion stops future linked alerts');
