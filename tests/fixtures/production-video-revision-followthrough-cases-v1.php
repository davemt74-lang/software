<?php
declare(strict_types=1);

require_once dirname(__DIR__,2).'/includes/production-video-revision-chat-v1.php';
$revisionStart=$video_export_cases;
$pdo->exec("CREATE TABLE IF NOT EXISTS notifications(id {$identity},user_id INT UNSIGNED,type VARCHAR(50),title VARCHAR(190),
    body TEXT,target_url VARCHAR(500),source_type VARCHAR(80),source_id BIGINT NULL,created_at DATETIME DEFAULT CURRENT_TIMESTAMP)".$engine);
$revisionStory=str_repeat('f',32);
$callProduction(2,'story_create',['id'=>$revisionStory,'title'=>'Revision journey','note'=>'','shared'=>true,'folder_id'=>null]);
$requestedCut=$callProduction(1,'video_attach',$first+['shared'=>true,'story_id'=>$revisionStory])['id'];
$requestInput=$review($card(2,$requestedCut),'request_revisions','Adjust the closing sequence.')+
    ['production_id'=>$production,'operation_id'=>bin2hex(random_bytes(16))];
$beforeTasks=(int)$pdo->query('SELECT COUNT(*) FROM vp3_desk_video_revision_tasks_v1')->fetchColumn();
if ($mysql) {
    $command=['root'=>STONEFELLOW_ROOT,'actor'=>2,'action'=>'video_review','input'=>$requestInput];
    $result=video_export_compete($dsn,'--revision-mutate',[$command,$command]);
    video_export_check($result[0]['revision_task_id']===$result[1]['revision_task_id']&&((int)!empty($result[0]['replayed'])+(int)!empty($result[1]['replayed'])===1),
        'competing owner decisions share one atomic revision assignment');
    $requestResult=$result[0];
} else $requestResult=$callProduction(2,'video_review',$requestInput);
$revisionTask=$requestResult['revision_task_id'];
$viewTask=static fn(int $id)=>$card($id,$revisionTask)['source']['task'];
$taskCard=static fn(int $id)=>$card($id,$revisionTask);
$queue=static fn(int $uid,string $scope,string $filter='open')=>vp3_production_task_queue_v1($pdo,$uid,
    ['scope'=>$scope,'filter'=>$filter,'timezone'=>'America/Phoenix'],static fn()=>true)['items'];
$signalCount=static fn()=> (int)vp3_desk_q_v1($pdo,'SELECT COUNT(*) FROM vp3_desk_video_revision_signals_v1 WHERE task_id=?',[$revisionTask])->fetchColumn();
$noticeCountRevision=static fn(string $type)=> (int)vp3_desk_q_v1($pdo,'SELECT COUNT(*) FROM notifications WHERE type=? AND target_url=?',
    ['production_video_revision_'.$type,url('/production-desk.php?production='.$production.'&task='.$revisionTask)])->fetchColumn();
$repeatRequest=$callProduction(2,'video_review',$requestInput);
video_export_check($repeatRequest['replayed']&&$repeatRequest['revision_task_id']===$revisionTask
    &&(int)$pdo->query('SELECT COUNT(*) FROM vp3_desk_video_revision_tasks_v1')->fetchColumn()===$beforeTasks+1
    &&$signalCount()===1&&$noticeCountRevision('requested')===1,
    'replaying a review creates exactly one native assignment, notification and durable Chat signal');
video_export_check(in_array($revisionTask,array_column($queue(1,'mine'),'id'),true)
    &&in_array($revisionTask,array_column($queue(2,'managed_revisions'),'id'),true)
    &&!in_array($revisionTask,array_column($queue(3,'managed_revisions'),'id'),true)
    &&$viewTask(1)['assignee_id']===1&&$viewTask(1)['video_revision']['priority']===5
    &&$viewTask(1)['video_revision']['instructions']==='Adjust the closing sequence.',
    'the contributor and production owner see the same existing task with its exact review instructions');
video_export_check(!$viewTask(3)['video_revision']['available']&&$viewTask(3)['video_revision']['instructions']===''
    &&$viewTask(2)['video_revision']['editor_url']===''&&str_contains($viewTask(1)['video_revision']['editor_url'],'project='.$project),
    'revision instructions and editor access respect the current assignment and project ownership');
video_export_reject(fn()=>$callProduction(1,'task_status',['id'=>$revisionTask,'expected_revision'=>$taskCard(1)['revision'],'completed'=>true]),409,
    'a contributor cannot mark revision work complete before approval');
video_export_reject(fn()=>$callProduction(2,'task_edit',['id'=>$revisionTask,'expected_revision'=>$taskCard(2)['revision']]),409,
    'the linked assignment cannot be reassigned away from the video contributor by generic editing');
$response=static function(int $uid,string $command,array $extra=[])use($callProduction,$taskCard,$revisionTask):array {
    return $callProduction($uid,'video_revision_response',['id'=>$revisionTask,'expected_revision'=>$taskCard($uid)['revision'],'command'=>$command]+$extra);
};
$settings=static function(int $uid,array $extra=[])use($callProduction,$taskCard,$revisionTask):array {
    return $callProduction($uid,'video_revision_settings',array_replace(['id'=>$revisionTask,'expected_revision'=>$taskCard($uid)['revision'],
        'priority'=>5,'timezone'=>'America/Phoenix','reminder_local'=>'','repeat_days'=>0],$extra));
};
video_export_reject(fn()=>$settings(1,['priority'=>11]),422,'revision priority is constrained to the 1–10 scale');
video_export_reject(fn()=>$settings(1,['due_local'=>'']),403,'the assignee cannot silently change the producer’s deadline');
video_export_reject(fn()=>$response(3,'acknowledge'),403,'viewing-only members cannot acknowledge another contributor’s assignment');
video_export_reject(fn()=>$response(1,'remind',['days'=>31]),422,'snooze is bounded to the selectable one-to-thirty day range');
if ($mysql) {
    $command=['root'=>STONEFELLOW_ROOT];
    video_export_compete($dsn,'--revision-deliver',[$command,$command]);
} else vp3_desk_video_revision_chat_flush_v1($pdo);
vp3_desk_video_revision_chat_flush_v1($pdo);
$receipts=vp3_desk_video_revision_chat_updates_v1($pdo,$owner,0,8,false);
video_export_check(count($receipts)===1&&$receipts[0]['state']==='open'&&str_contains($receipts[0]['speech'],'Adjust the closing sequence.')
    &&vp3_desk_video_revision_chat_updates_v1($pdo,$owner,0,11,false)===[]
    &&vp3_desk_video_revision_chat_updates_v1($pdo,$other,0,8,false)===[],
    'the revision signal is delivered once to the originating private Agent Chat');
$chatReceipt=vp3_desk_q_v1($pdo,'SELECT * FROM vp3_phone_chat_turns_v1 WHERE assistant_message_id=?',[$receipts[0]['message_id']])->fetch(PDO::FETCH_ASSOC);
video_export_check(vp3_desk_video_revision_chat_updates_v1($pdo,$owner,0,8,true)[0]['message_id']===$receipts[0]['message_id']
    &&vp3_desk_video_revision_chat_updates_v1($pdo,$owner,0,8,true)===[]
    &&!str_contains($chatReceipt['answer'],'Adjust the closing sequence.')
    &&array_column($receipts[0]['actions'],'type')===['open_url','open_url','production_video_revision'],
    'Top of Mind claims one actionable update and stored Chat receipts remain content-free');
$pdo->exec('UPDATE chat_conversations SET is_shared=1 WHERE id=8');
video_export_check(vp3_desk_video_revision_chat_result_v1($pdo,$owner,$chatReceipt)['actions']===[]
    &&!str_contains(vp3_desk_video_revision_chat_result_v1($pdo,$owner,$chatReceipt)['speech'],'Adjust the closing sequence.'),
    'sharing the original private Chat immediately hides the revision instructions and responses');
$pdo->exec('UPDATE chat_conversations SET is_shared=0 WHERE id=8');
$ack=['id'=>$revisionTask,'expected_revision'=>$taskCard(1)['revision'],'command'=>'acknowledge','operation_id'=>bin2hex(random_bytes(16))];
$ackSaved=$callProduction(1,'video_revision_response',$ack);
video_export_check($viewTask(1)['video_revision']['state']==='acknowledged'&&$callProduction(1,'video_revision_response',$ack)['replayed'],
    'one-click acknowledgement is idempotent');
$response(1,'start');
$response(1,'reply',['note'=>'I have the revised sequence ready.']);
video_export_check($viewTask(1)['progress']==='in_progress'&&$viewTask(2)['progress_note']==='I have the revised sequence ready.',
    'start and a custom response update the same existing progress record');
$zone=new DateTimeZone('America/Phoenix');
$formatLocal=static fn(int $epoch)=>(new DateTimeImmutable('@'.$epoch))->setTimezone($zone)->format('Y-m-d\TH:i');
$settings(2,['priority'=>10,'due_local'=>$formatLocal(time()+7*86400),'reminder_local'=>$formatLocal(time()+180),'repeat_days'=>2]);
$scheduled=$viewTask(1)['video_revision'];
video_export_check($scheduled['priority']===10&&$scheduled['due_epoch']>time()+6*86400&&$scheduled['repeat_days']===2,
    'the owner can set urgent priority, a deadline and a local recurring reminder in the existing task');
$response(1,'remind',['days'=>30,'timezone'=>'America/Phoenix']);
$snoozed=$viewTask(1)['video_revision'];
video_export_check($snoozed['reminder_epoch']>=time()+30*86400-60&&$snoozed['repeat_days']===2&&$snoozed['due_epoch']===$scheduled['due_epoch'],
    'remind in thirty days preserves the deadline and the explicit recurrence');
$settings(1,['priority'=>10,'reminder_local'=>$formatLocal(time()+180),'repeat_days'=>2]);
$at=$viewTask(1)['video_revision']['reminder_epoch'];
video_export_check(vp3_desk_task_reminders_v1($pdo,1,$at+1,20)===1
    &&vp3_desk_task_reminders_v1($pdo,1,$at+1,20)===0
    &&$viewTask(1)['video_revision']['reminder_epoch']===$at+2*86400&&$noticeCountRevision('reminder')===1,
    'the native reminder clock delivers a due occurrence once and advances recurrence');
$dst=(new DateTimeImmutable('2026-03-07 09:00:00',new DateTimeZone('America/New_York')))->getTimestamp();
video_export_check((new DateTimeImmutable('@'.vp3_desk_video_revision_next_v1($dst,$dst+1,'America/New_York',1)))
    ->setTimezone(new DateTimeZone('America/New_York'))->format('Y-m-d H:i')==='2026-03-08 09:00',
    'daily recurrence retains the local clock time across daylight saving');
$n=$card(1,$requestedCut);
$callProduction(1,'node_edit',['id'=>$requestedCut,'expected_revision'=>$n['revision'],'title'=>$n['title'],'note'=>$n['note'],'shared'=>false]);
video_export_check(!$viewTask(2)['video_revision']['available']&&$viewTask(2)['video_revision']['instructions']===''
    &&vp3_desk_video_revision_chat_result_v1($pdo,$owner,$chatReceipt)['actions']===[]
    &&vp3_desk_task_reminders_v1($pdo,1,$at+3*86400,20)===0,
    'withdrawing the exact reviewed source removes instructions and cancels pending reminders');
video_export_reject(fn()=>$callProduction(1,'video_revision_response',$ack),404,'a response replay cannot expose a withdrawn source');
$callProduction(1,'video_submit',['id'=>$requestedCut,'expected_revision'=>$card(1,$requestedCut)['revision']]);
$updatedRequest=$callProduction(2,'video_review',$review($card(2,$requestedCut),'request_revisions','Replace the final frame.'));
video_export_check($updatedRequest['revision_task_id']===$revisionTask&&$viewTask(1)['video_revision']['instructions']==='Replace the final frame.'
    &&$viewTask(1)['video_revision']['state']==='open'&&$viewTask(1)['video_revision']['priority']===10
    &&$viewTask(1)['video_revision']['reminder_epoch']===0
    &&vp3_desk_video_revision_chat_result_v1($pdo,$owner,$chatReceipt)['state']==='updated',
    'a second review reuses the assignment, preserves priority and retires its stale Chat actions');
video_export_reject(fn()=>$callProduction(1,'video_revision_response',$ack),409,'an old action cannot acknowledge a new revision request');
$settings(1,['priority'=>10,'reminder_local'=>$formatLocal(time()+180),'repeat_days'=>1]);
$replacement=$callProduction(1,'video_attach',$second+['shared'=>false,'story_id'=>$revisionStory])['id'];
video_export_check($viewTask(1)['video_revision']['state']==='open'&&$viewTask(1)['video_revision']['reminder_epoch']>0,
    'a private replacement draft does not submit work or stop its reminders');
$callProduction(1,'video_submit',['id'=>$replacement,'expected_revision'=>$card(1,$replacement)['revision']]);
video_export_check($viewTask(1)['video_revision']['state']==='awaiting_review'
    &&$viewTask(1)['video_revision']['submitted_node_id']===$replacement&&$viewTask(1)['video_revision']['reminder_epoch']===0
    &&!$viewTask(1)['completed']&&$noticeCountRevision('submitted')===1,
    'sharing the actual newer MP4 links the resubmission, stops reminders and notifies the reviewer without completing work');
video_export_reject(fn()=>$callProduction(2,'video_review',$review($card(2,$requestedCut),'request_revisions','Older instructions')),409,
    'an older review cannot replace the current awaiting revision submission');
$callProduction(2,'video_review',$review($card(2,$requestedCut),'approve'));
video_export_check(!$viewTask(1)['completed']&&$viewTask(1)['video_revision']['state']==='awaiting_review',
    'approval of the earlier requested cut does not close a later resubmitted revision');
$n=$card(1,$replacement);
$callProduction(1,'node_edit',['id'=>$replacement,'expected_revision'=>$n['revision'],'title'=>$n['title'],'note'=>$n['note'],'shared'=>false]);
video_export_check($viewTask(1)['video_revision']['state']!=='awaiting_review'&&$viewTask(1)['video_revision']['submitted_node_id']===null,
    'withdrawal of a replacement returns the task to work without silently approving it');
$callProduction(1,'video_submit',['id'=>$replacement,'expected_revision'=>$card(1,$replacement)['revision']]);
video_export_check($viewTask(1)['video_revision']['submitted_node_id']===$replacement,'sharing the replacement again restores its exact review link');
$approved=$callProduction(2,'video_review',$review($card(2,$replacement),'approve'));
video_export_check($approved['revision_task_id']===$revisionTask&&$viewTask(1)['completed']
    &&$viewTask(1)['video_revision']['approved_node_id']===$replacement&&$noticeCountRevision('approved')===1
    &&in_array($revisionTask,array_column($queue(1,'mine','completed'),'id'),true)
    &&!in_array($revisionTask,array_column($queue(1,'mine'),'id'),true)
    &&$card(2,$requestedCut)['video_delivery']['state']==='previously_approved',
    'only approval of the linked replacement completes the task and preserves the previous approved video');
video_export_reject(fn()=>$response(1,'start'),403,'completed revision tasks cannot be restarted by a stale quick action');
$historyTask=vp3_desk_call_v1($pdo,1,'task_history',['production_id'=>$production,'id'=>$revisionTask,'before'=>0],static fn()=>true);
video_export_check(in_array('video_revision_task_reply',array_column($historyTask['items'],'event'),true)
    &&in_array('task_completed',array_column($historyTask['items'],'event'),true),
    'the original native task history retains replies, submission and completion');
$archived=$callProduction(2,'node_delete',['id'=>$revisionTask,'expected_revision'=>$taskCard(2)['revision']]);
video_export_check(!in_array($revisionTask,array_column($queue(2,'managed_revisions','completed'),'id'),true),
    'the production owner can archive completed revision work through the existing contribution control');
$callProduction(2,'node_restore',['id'=>$revisionTask,'expected_revision'=>$archived['revision']]);
video_export_check($viewTask(2)['completed'],'restoring an archived completed revision preserves its approval');

// Leave one active exact request for the following membership-revocation regression.
$revocationStory=str_repeat('8',32);
$callProduction(2,'story_create',['id'=>$revocationStory,'title'=>'Withdrawal journey','note'=>'','shared'=>true,'folder_id'=>null]);
$revocationCut=$callProduction(1,'video_attach',$first+['shared'=>true,'story_id'=>$revocationStory])['id'];
$revocationTask=$callProduction(2,'video_review',$review($card(2,$revocationCut),'request_revisions','Private revision instruction.'))['revision_task_id'];
$archivedTask=$revocationTask;
$archived=$callProduction(2,'node_delete',['id'=>$archivedTask,'expected_revision'=>$card(2,$archivedTask)['revision']]);
$revocationTask=$callProduction(2,'video_review',$review($card(2,$revocationCut),'request_revisions','Current private revision instruction.'))['revision_task_id'];
video_export_check($revocationTask!==$archivedTask,'a new request can replace an archived assignment without reopening its old task');
video_export_reject(fn()=>$callProduction(2,'node_restore',['id'=>$archivedTask,'expected_revision'=>$archived['revision']]),409,
    'an archived assignment cannot be restored over a newer revision cycle');
vp3_desk_video_revision_chat_flush_v1($pdo);
$revocationReceipt=vp3_desk_q_v1($pdo,'SELECT t.* FROM vp3_desk_video_revision_signals_v1 r JOIN vp3_phone_chat_turns_v1 t ON t.assistant_message_id=r.message_id WHERE r.task_id=?',[$revocationTask])->fetch(PDO::FETCH_ASSOC);
$revocationView=$card(1,$revocationTask);
$callProduction(1,'video_revision_response',['id'=>$revocationTask,'expected_revision'=>$revocationView['revision'],'command'=>'remind','days'=>1]);
$revisionChecks=$video_export_cases-$revisionStart;
