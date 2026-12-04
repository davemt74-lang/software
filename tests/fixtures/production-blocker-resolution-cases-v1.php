<?php
declare(strict_types=1);

$blockedTask=$call(1,'task_create_from_email',$newTask($sharedTaskArgs))['id'];
$thread=static fn(int $actor,int $before=0)=>vp3_desk_call_v1($pdo,$actor,'task_history',[
    'production_id'=>$pid,'id'=>$blockedTask,'before'=>$before,
],$authority);
$details=static fn()=>$taskView(1,$blockedTask)['source']['task'];
$taskVersion=static fn()=>$taskView(1,$blockedTask)['revision'];
$sendReply=static fn(int $actor,string $text,array $fields=[])=>$call($actor,'task_reply',[
    'id'=>$blockedTask,'note'=>$text,
]+$fields+['expected_revision'=>$taskVersion()]);
$setProgress=static fn(int $actor,string $state,string $note)=>$call($actor,'task_progress',[
    'id'=>$blockedTask,'progress'=>$state,'note'=>$note,'expected_revision'=>$taskVersion(),
]);
$replyUrl='/vp3/production-desk.php?production='.$pid.'&task='.$blockedTask;
$replyNotices=static fn()=>vp3_desk_q_v1($pdo,"SELECT user_id,body FROM notifications
    WHERE target_url=? AND type='production_task_reply' ORDER BY id",[$replyUrl])->fetchAll(PDO::FETCH_ASSOC);
$providerCount=$GLOBALS['email_http_calls'];
yes($thread(1)['items'][0]['event']==='contribution_added'&&!$thread(2)['can_reply'],'a task has a dated history before any blocker and replies open when it is blocked');
no(fn()=>$sendReply(1,'Too soon'),409,'an open task outside the blocked state cannot receive a blocker reply');

$blockReason='Waiting for a <signed release>.';
$setProgress(2,'blocked',$blockReason);
// Earlier installations have the same dated progress event and its latest note on the task.
$legacyEvent=vp3_desk_q_v1($pdo,"SELECT id FROM vp3_desk_activity_v1 WHERE target_id=? AND label='task_progress_blocked'",[$blockedTask])->fetchColumn();
vp3_desk_q_v1($pdo,'DELETE FROM vp3_desk_task_history_v1 WHERE event_id=?',[$legacyEvent]);
$view=$thread(1);
yes($view['items'][0]['note']===$blockReason&&$view['items'][0]['at']>0&&$view['can_reply']&&!$view['can_resume']
    &&$thread(2)['can_resume'],'an existing blocker carries its saved reason and original date into the authorized history');
no(fn()=>$thread(3),403,'another contributor cannot read the blocker discussion');
no(fn()=>$sendReply(3,'Wrong assignee'),403,'another contributor cannot reply on the blocker');
no(fn()=>$thread(4),404,'an account outside the production cannot load its task history');
no(fn()=>$sendReply(1,'   '),422,'reply text is required');
no(fn()=>$sendReply(2,str_repeat('a',1001)),422,'reply bodies have a server-enforced limit');
no(fn()=>$sendReply(1,'Stale reply',['expected_revision'=>1]),409,'a reply from a stale task revision does not post');

$decision='Use the existing release form for pickup.';
$nonce=['operation_id'=>bin2hex(random_bytes(16))];
$sendReply(1,$decision,$nonce);
$replay=$sendReply(1,$decision,$nonce);
yes($replay['replayed']&&count($replyNotices())===1&&(int)$replyNotices()[0]['user_id']===2
    &&!str_contains($replyNotices()[0]['body'],$decision)&&$thread(2)['items'][0]['note']===$decision,
    'a retried owner reply posts once and sends one exact-task notice with the message behind the link');
$followUp='Still missing the witness signature.';
$sendReply(2,$followUp);
yes(count($replyNotices())===2&&(int)$replyNotices()[1]['user_id']===1&&$thread(1)['items'][0]['note']===$followUp
    &&$details()['progress_note']===$blockReason&&$details()['progress']==='blocked'
    &&in_array($blockedTask,$ids($queue(1,'blocked',$pid)),true),'an assignee can reply to the owner while the blocker stays in Team Tasks');
yes(!in_array('task_reply',array_column($call(3,'read')['activity'],'label'),true),'private replies do not appear in general desk activity');

for($i=1;$i<=22;$i++)$sendReply(1,'Decision update '.$i);
$recent=$thread(2);
$sendReply(2,'A new reply after the first page.');
$older=$thread(2,$recent['before']);
$notes=array_column(array_merge($recent['items'],$older['items']),'note');
yes(count($recent['items'])===20&&$recent['before']>0&&count(array_keys($notes,$decision,true))===1
    &&count(array_keys($notes,$blockReason,true))===1&&!in_array('A new reply after the first page.',$notes,true)
    &&$older['before']===0,'dated history pages cover older notes without repeating entries when a reply arrives');

$editTask($blockedTask,['assignee_id'=>3]);
no(fn()=>$thread(2),403,'reassignment revokes the former assignee’s discussion access');
no(fn()=>$sendReply(2,'Former assignee'),403,'a former assignee cannot post to a known blocker');
yes(in_array($decision,array_column($thread(3,$thread(3)['before'])['items'],'note'),true),'the current assignee can read prior decisions for the same task');
$sendReply(1,'The new assignee can use the signed copy.');
yes((int)array_slice($replyNotices(),-1)[0]['user_id']===3,'the next owner reply notifies the replacement assignee only');
$setProgress(3,'in_progress','');
yes($details()['progress']==='in_progress'&&$thread(1)['items'][0]['event']==='task_resumed'
    &&$thread(1)['items'][0]['at']>0&&!in_array($blockedTask,$ids($queue(1,'blocked',$pid)),true)
    &&vp3_desk_q_v1($pdo,'SELECT note FROM vp3_desk_task_history_v1 WHERE event_id=?',[$legacyEvent])->fetchColumn()===$blockReason,
    'resuming removes the blocker and preserves the dated reason and replies');
no(fn()=>$sendReply(1,'Late reply'),409,'resuming closes the blocker reply form on the server');
$call(3,'task_status',['id'=>$blockedTask,'expected_revision'=>$taskVersion(),'completed'=>true]);
$call(3,'task_status',['id'=>$blockedTask,'expected_revision'=>$taskVersion(),'completed'=>false]);
yes(array_slice(array_column($thread(1)['items'],'event'),0,3)===['task_reopened','task_completed','task_resumed']
    &&$GLOBALS['email_http_calls']===$providerCount,'completion and reopening extend the history without calling the inbox provider');
