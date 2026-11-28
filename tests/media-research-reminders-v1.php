<?php
declare(strict_types=1);

if(!isset($GLOBALS['mediaResearchNativeDatabase']))require __DIR__.'/fixtures/initiative-scope-v1.php';
require_once __DIR__.'/fixtures/media-research-v1.php';
require_once dirname(__DIR__).'/includes/agent-media-research-v1.php';
require_once dirname(__DIR__).'/includes/agent-media-research-reminders-v1.php';

$researchReminderChecks=0;
function research_reminder_check(bool $ok,string $label): void
{
    if(!$ok)throw new RuntimeException('FAIL '.$label);
    ++$GLOBALS['researchReminderChecks'];echo 'PASS '.$label.PHP_EOL;
}
function research_reminder_denied(callable $call,array $codes,string $label): void
{
    try{$call();}catch(RuntimeException|InvalidArgumentException $error){research_reminder_check(in_array((int)$error->getCode(),$codes,true),$label.' ('.$error->getCode().')');return;}
    throw new RuntimeException('FAIL '.$label.' accepted the request');
}
function research_reminder_count(PDO $pdo,string $table): int{return(int)$pdo->query('SELECT COUNT(*) FROM '.$table)->fetchColumn();}

$scope=media_research_fixture_context_v1($pdo,1,17,170);$user=$scope['user'];
if(!table_exists('notifications')){
    $identity=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'?'INTEGER PRIMARY KEY AUTOINCREMENT':'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY';
    $pdo->exec("CREATE TABLE notifications(id $identity,user_id INT UNSIGNED,type VARCHAR(80),title TEXT,body TEXT,target_url TEXT,source_type VARCHAR(80),source_id BIGINT,is_read INT DEFAULT 0,created_at VARCHAR(30))");
}
vp3_media_research_schema_v1($pdo);reminder_schema_v1($pdo);reminder_schema_v1($pdo);
research_reminder_check(column_exists('agent_reminders_v1','research_origin_json'),'explicit additive reminder migration is rerunnable');
$interest=media_research_fixture_interest_v1($pdo,$scope,'indoor vegetable gardening');
$run=media_research_fixture_run_v1($pdo,$scope,$interest,'reminder-private');
$entry=vp3_media_research_read_v1($pdo,$user,17,170,$run['reference']);
$now=new DateTimeImmutable('now',new DateTimeZone('UTC'));
$due=$now->modify('+20 minutes');$local=$due->setTimezone(new DateTimeZone('America/Phoenix'))->format('Y-m-d\TH:i:s');
$create=static fn(string $key='research-reminder-original',string $wall=''):array=>vp3_media_research_reminder_create_v1(
    $pdo,$user,17,170,$run['reference'],$entry['result_hash'],$wall!==''?$wall:$local,'America/Phoenix',$key,$now);
research_reminder_denied(static fn()=>vp3_media_research_reminder_create_v1($pdo,$user,17,170,$run['reference'],$entry['result_hash'],'','America/Phoenix','missing-time-request',$now),[0,422],'missing time never schedules a guessed reminder');
research_reminder_check(research_reminder_count($pdo,'agent_reminders_v1')===0,'timing clarification leaves the reminder ledger empty');
$created=$create();$id=$created['reminder_id'];
$q=$pdo->prepare('SELECT * FROM agent_reminders_v1 WHERE id=?');$q->execute([$id]);$row=$q->fetch(PDO::FETCH_ASSOC);
research_reminder_check($created['status']==='active'&&!$created['replayed']&&$row['next_at']===$due->format('Y-m-d\TH:i:s\Z'),'explicit Phoenix time creates the exact UTC commitment');
research_reminder_check($row['delivery']==='chat'&&$row['recurrence']==='none'&&$row['title']==='Review research','research uses one-time canonical Chat delivery and an owner-safe generic label');
$origin=vp3_media_research_reminder_origin_v1($row);
research_reminder_check($origin['reference']===$run['reference']&&$origin['result_hash']===$entry['result_hash']&&$origin['agent_id']===17,'the saved origin binds the exact result, owner, Agent and private Chat');
research_reminder_check(!str_contains($row['research_origin_json'],$entry['body'])&&research_reminder_count($pdo,'media_research_saved_v1')===0,'scheduling neither copies research content nor silently bookmarks it');
$replay=$create();
research_reminder_check($replay['replayed']&&$replay['reminder_id']===$id&&research_reminder_count($pdo,'agent_reminders_v1')===1
    &&research_reminder_count($pdo,'agent_reminder_turns_v1')===1,'a lost-acknowledgement replay returns the original reminder without a second row or receipt');
research_reminder_denied(static fn()=>$create('research-reminder-original',$due->modify('+1 hour')->setTimezone(new DateTimeZone('America/Phoenix'))->format('Y-m-d\TH:i:s')),[409],'one request identity cannot change the reviewed time');
research_reminder_denied(static fn()=>vp3_media_research_reminder_create_v1($pdo,$user,18,180,$run['reference'],$entry['result_hash'],$local,'America/Phoenix','wrong-agent-request',$now),[403,404,409],'a sibling Agent cannot schedule another Agent research');
research_reminder_denied(static fn()=>vp3_media_research_reminder_create_v1($pdo,$user,17,170,$run['reference'],str_repeat('0',64),$local,'America/Phoenix','wrong-result-request',$now),[409],'changed result identity cannot be scheduled');
$GLOBALS['imageDenied']=true;
research_reminder_denied(static fn()=>$create(),[403],'current access is checked before returning a successful creation replay');
$GLOBALS['imageDenied']=false;
$messages=research_reminder_count($pdo,'chat_messages');
research_reminder_check(reminder_tick_v1($pdo,1,$due->modify('-1 second'))===0,'the research reminder is not delivered early');
$GLOBALS['imageDenied']=true;
research_reminder_check(reminder_tick_v1($pdo,1,$due)===0&&research_reminder_count($pdo,'chat_messages')===$messages,'lost research access blocks due delivery without exposing a subject or a result');
$GLOBALS['imageDenied']=false;$deliveryTime=$due->modify('+61 seconds');
research_reminder_check(reminder_tick_v1($pdo,1,$deliveryTime)===1&&research_reminder_count($pdo,'chat_messages')===$messages+1,'the existing scheduler delivers the still-current source after its bounded retry delay');
research_reminder_check(reminder_tick_v1($pdo,1,$deliveryTime)===0&&research_reminder_count($pdo,'agent_reminder_occurrences_v1')===1,'repeated ticks cannot duplicate the occurrence or Chat message');
$message=$pdo->query("SELECT id,message,context_json FROM chat_messages WHERE role='assistant' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$context=json_decode($message['context_json'],true,32,JSON_THROW_ON_ERROR);
research_reminder_check($context['media_research_v1']['reference']===['kind'=>'reminder','reminder_id'=>$id]&&$context['media_research_v1']['result_hash']===$entry['result_hash']
    &&!str_contains($message['message'],$interest['title']),'the due Chat holds only a verified exact Open result reference');
$GLOBALS['imageDenied']=true;
research_reminder_check(reminder_present_v1($pdo,1,['action'=>'claim','thread'=>'170'],$deliveryTime)['item']===null,'revocation after delivery blocks a new presentation claim');
$GLOBALS['imageDenied']=false;$claimTime=$deliveryTime->modify('+61 seconds');
research_reminder_check(reminder_present_v1($pdo,1,['action'=>'claim','thread'=>'180'],$claimTime)['item']===null,'a sibling Agent Chat cannot claim the research reminder');
$claim=reminder_present_v1($pdo,1,['action'=>'claim','thread'=>'170'],$claimTime);
research_reminder_check(($claim['item']['media_research_v1']['reference']??null)===['kind'=>'reminder','reminder_id'=>$id],'the correct private Chat receives the exact opaque source');
research_reminder_check(reminder_present_v1($pdo,1,['action'=>'claim','thread'=>'170'],$claimTime)['item']===null,'two visible tabs cannot claim the same research reminder');
$rows=reminder_rows_v1($pdo,1);$future=$claimTime->modify('+1 hour')->setTimezone(new DateTimeZone('America/Phoenix'))->format('Y-m-d\TH:i:s');
$update=['operation'=>'update','id'=>$id,'schedule'=>['title'=>'Review research','timezone'=>'America/Phoenix','start_local'=>$future,'recurrence'=>'none','delivery'=>'chat']];
research_reminder_denied(static fn()=>reminder_execute_v1($pdo,1,'cloud:180','research-wrong-update','Move saved research',$update,$rows,180,$claimTime),[403],'updating research in a sibling Agent Chat is rejected');
research_reminder_denied(static fn()=>reminder_execute_v1($pdo,1,'cloud:170','research-repeat-update','Repeat saved research',array_replace($update,['schedule'=>array_replace($update['schedule'],['recurrence'=>'daily'])]),$rows,170,$claimTime),[0,422],'ordinary reminder edits cannot convert research into a recurring commitment');
$updated=reminder_execute_v1($pdo,1,'cloud:170','research-timed-update','Move saved research',$update,$rows,170,$claimTime);
$GLOBALS['imageDenied']=true;
research_reminder_denied(static fn()=>reminder_execute_v1($pdo,1,'cloud:170','research-timed-update','Move saved research',$update,$rows,170,$claimTime),[403],'update replay rechecks source access before returning its old success receipt');
$GLOBALS['imageDenied']=false;
reminder_execute_v1($pdo,1,'cloud:170','research-cancel-final','Cancel saved research',['operation'=>'cancel','id'=>$id],reminder_rows_v1($pdo,1),170,$claimTime);
$cancelled=$create();
research_reminder_check($cancelled['replayed']&&$cancelled['status']==='cancelled'&&research_reminder_count($pdo,'agent_reminders_v1')===1,'old creation replay reports cancellation honestly and cannot revive the reminder');
reminder_execute_v1($pdo,1,'cloud:170','research-delete-final','Delete saved research',['operation'=>'delete','id'=>$id],reminder_rows_v1($pdo,1),170,$claimTime);
research_reminder_denied(static fn()=>$create(),[409],'replaying a removed reminder does not recreate it');
research_reminder_check(research_reminder_count($pdo,'agent_reminders_v1')===0&&research_reminder_count($pdo,'agent_reminder_occurrences_v1')===0,'canonical removal clears the linked occurrence');
echo 'MEDIA_RESEARCH_REMINDERS_V1=PASS ('.$researchReminderChecks.' cases)'.PHP_EOL;
