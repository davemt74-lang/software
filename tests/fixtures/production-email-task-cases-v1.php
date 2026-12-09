<?php
declare(strict_types=1);

$noticeId=$mysql?'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY':'INTEGER PRIMARY KEY';
$pdo->exec("CREATE TABLE notifications (id $noticeId, user_id INT, type VARCHAR(50), title VARCHAR(190),
    body VARCHAR(500), target_url VARCHAR(500), source_type VARCHAR(80), source_id BIGINT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP)");
require_once dirname(__DIR__,2).'/includes/specialist-events-v1.php';
vp3_specialist_events_install_v1($pdo);
foreach(['user_agent_id INT','metadata_json TEXT','last_seen_at DATETIME'] as $field)
    $pdo->exec('ALTER TABLE agent_memory_items ADD COLUMN '.$field);
$eventPolicy=['enabled'=>true,'conversation_id'=>10,'revision'=>str_repeat('a',32)];
$pdo->prepare("INSERT INTO agent_memory_items(user_id,memory_type,subject,is_active,metadata_json,last_seen_at) VALUES(2,'initiative_policy','owner-opt-in',1,?,CURRENT_TIMESTAMP)")
    ->execute([json_encode($eventPolicy)]);
$linkedMail=$attach($input($reader('task-source'),['shared'=>true,'story_id'=>$story]));
$taskWhen=intdiv(time()+600,60)*60;
$taskArgs=[
    'id'=>bin2hex(random_bytes(16)),'email_id'=>$linkedMail['id'],'expected_revision'=>1,
    'title'=>'Confirm arrival details <em>literal</em>','note'=>'Check the loading entrance with the location lead.',
    'assignee_id'=>2,'due_local'=>gmdate('Y-m-d\TH:i',$taskWhen+3600),
    'reminder_local'=>gmdate('Y-m-d\TH:i',$taskWhen),'timezone'=>'UTC',
    'operation_id'=>bin2hex(random_bytes(16)),
];
$taskView=static fn(int $actor,string $id)=>$call($actor,'node_read',['id'=>$id])['node'];
$newTask=static fn(array $changes=[])=>array_replace($taskArgs,[
    'id'=>bin2hex(random_bytes(16)),'operation_id'=>bin2hex(random_bytes(16)),
],$changes);
$noticeCount=static fn()=>(int)$pdo->query("SELECT COUNT(*) FROM notifications WHERE type='production_task_reminder'")->fetchColumn();
$editTask=static function(string $id,array $changes=[])use($call,$taskView,$taskArgs):array {
    $edit=array_diff_key($taskArgs,array_flip(['email_id','operation_id']));
    return $call(1,'task_edit',array_replace($edit,['id'=>$id,'expected_revision'=>$taskView(1,$id)['revision']],$changes));
};
$noticeTime=static fn(int $n)=>new DateTimeImmutable('@'.$n);
$beforeTask=$GLOBALS['email_http_calls'];
no(fn()=>$call(2,'task_create_from_email',$taskArgs),403,'an editor cannot create a production task on the owner’s behalf');
no(fn()=>$call(4,'task_create_from_email',$taskArgs),404,'an outsider cannot create or access production tasks');
no(fn()=>$call(1,'task_create_from_email',$newTask(['email_id'=>$saved['id']])),409,'a private email cannot be used to create a shared production task');
no(fn()=>$call(1,'task_create_from_email',$newTask(['assignee_id'=>4])),422,'an existing account outside this team cannot be assigned');
$call(1,'member_save',['email'=>'viewer@example.test','role'=>'viewer','expected_revision'=>0]);
no(fn()=>$call(1,'task_create_from_email',$newTask(['assignee_id'=>3])),422,'a read-only viewer cannot be assigned work');
no(fn()=>$call(1,'task_create_from_email',$newTask(['assignee_id'=>0])),422,'a reminder needs an assignee');
no(fn()=>$call(1,'task_create_from_email',$newTask(['timezone'=>'invalid-zone'])),422,'time zones are validated server side');
no(fn()=>$call(1,'task_create_from_email',$newTask(['due_local'=>'2027-02-30T12:00'])),422,'invalid date rollovers are rejected');
no(fn()=>$call(1,'task_create_from_email',$newTask(['due_local'=>gmdate('Y-m-d\TH:i',$taskWhen-60)])),422,'a reminder cannot be after the due time');

$task=$call(1,'task_create_from_email',$taskArgs);
$taskId=$task['id'];
$taskReplay=$call(1,'task_create_from_email',$taskArgs);
yes($taskReplay['replayed']&&$taskReplay['id']===$taskId&&(int)$pdo->query('SELECT COUNT(*) FROM vp3_desk_tasks_v1')->fetchColumn()===1,'a retried creation commits exactly one task');
no(fn()=>$call(1,'task_create_from_email',array_replace($taskArgs,['note'=>'Changed'])),409,'the saved operation is pinned to the original task data');
$ownerTask=$taskView(1,$taskId);
$memberTask=$taskView(2,$taskId);
$memberDetails=$memberTask['source']['task'];
yes($ownerTask['folder_id']===$linkedMail['folder_id']&&$ownerTask['source']['task']['story_id']===$linkedMail['folder_id'],'the task inherits the original canonical story card');
yes($memberTask['folder_id']===null&&$memberDetails['story_id']===null&&$memberDetails['email_id']===$linkedMail['id'],'sharing the task exposes the shared email link and preserves private story access');
$events=$pdo->query("SELECT * FROM vp3_specialist_events_v1 WHERE kind='assignment'")->fetchAll(PDO::FETCH_ASSOC);
yes(count($events)===1&&(int)$events[0]['owner_id']===2&&(int)$events[0]['chat_id']===10
    &&vp3_specialist_event_task_v1($pdo,$events[0])['title']===$taskArgs['title'],
    'a committed assignment enqueues one private reference and resolves its current task and assignee');
yes($memberTask['title']===$taskArgs['title']&&$memberTask['note']===$taskArgs['note']&&$memberDetails['assignee_id']===2&&$memberDetails['due_epoch']===$taskWhen+3600&&$memberDetails['reminder_epoch']===$taskWhen,'the assignee can read the exact authored task and schedule');
yes($memberDetails['can_update']&&!$memberTask['can_edit']&&!$taskView(3,$taskId)['source']['task']['can_update'],'the assignee may update status and the viewer may view');
no(fn()=>$call(3,'task_status',['id'=>$taskId,'expected_revision'=>1,'completed'=>true]),403,'viewers cannot change task status');
no(fn()=>$call(2,'task_edit',array_replace(array_diff_key($taskArgs,['email_id'=>true,'operation_id'=>true]),['id'=>$taskId])),403,'assignees cannot change the assignment or instructions');
no(fn()=>$call(2,'node_edit',['id'=>$taskId,'expected_revision'=>1,'title'=>'Forged','note'=>'','shared'=>true]),403,'the generic node route cannot modify a production task');
yes($GLOBALS['email_http_calls']===$beforeTask&&!str_contains(json_encode($memberTask),'vendor@example.test'),'task creation and projection perform no Gmail calls or copy email metadata');

$call(1,'node_edit',['id'=>$linkedMail['id'],'expected_revision'=>1,'title'=>'','note'=>'','shared'=>false]);
yes($taskView(2,$taskId)['source']['task']['email_id']===null,'withdrawing email sharing immediately removes the task’s source link');
no(fn()=>$call(1,'task_create_from_email',$newTask()),409,'an open create form cannot outrun source sharing changes');
$call(1,'node_edit',['id'=>$linkedMail['id'],'expected_revision'=>2,'title'=>'','note'=>'','shared'=>true]);
$sharedTaskArgs=['expected_revision'=>3];
$call(1,'node_edit',['id'=>$linkedMail['folder_id'],'expected_revision'=>1,'title'=>'','note'=>'','shared'=>true]);
yes($taskView(2,$taskId)['source']['task']['story_id']===$linkedMail['folder_id']&&$taskView(2,$taskId)['source']['task']['email_id']===$linkedMail['id'],'explicit source sharing makes existing links available without changing the task');

reminder_schema_v1($pdo);
yes(reminder_tick_v1($pdo,2,$noticeTime($taskWhen-1))===0&&reminder_tick_v1($pdo,1,$noticeTime($taskWhen))===0,'the existing reminder clock respects time and recipient scope');
yes(reminder_tick_v1($pdo,2,$noticeTime($taskWhen))===1&&reminder_tick_v1($pdo,2,$noticeTime($taskWhen))===0&&$noticeCount()===1,'the due reminder is delivered once by the existing reminder clock');
$notice=$pdo->query("SELECT * FROM notifications WHERE type='production_task_reminder'")->fetch(PDO::FETCH_ASSOC);
yes((int)$notice['user_id']===2&&$notice['target_url']==='/vp3/production-desk.php?production='.$pid.'&task='.$taskId&&!str_contains($notice['body'],'arrival details'),'the notification opens only the authorized task and carries no email or task content');

$followup=$call(1,'task_create_from_email',$newTask($sharedTaskArgs));
$complete=$call(2,'task_status',['id'=>$followup['id'],'expected_revision'=>1,'completed'=>true]);
yes($complete['revision']===2&&$taskView(2,$followup['id'])['source']['task']['completed'],'assignee completion is durable');
no(fn()=>$call(2,'task_status',['id'=>$followup['id'],'expected_revision'=>1,'completed'=>false]),409,'a stale status change cannot overwrite completion');
$call(2,'task_status',['id'=>$followup['id'],'expected_revision'=>2,'completed'=>false]);
yes(!$taskView(2,$followup['id'])['source']['task']['completed']&&reminder_tick_v1($pdo,2,$noticeTime($taskWhen+60))===0,'reopening does not resurrect a cancelled reminder');

$removedTask=$call(1,'task_create_from_email',$newTask($sharedTaskArgs));
$call(1,'node_delete',['id'=>$removedTask['id'],'expected_revision'=>1]);
$call(1,'node_restore',['id'=>$removedTask['id'],'expected_revision'=>2]);
yes($taskView(1,$removedTask['id'])['source']['task']['reminder_epoch']===0,'restoring a removed task does not restore its pending reminder');

$reassigned=$call(1,'task_create_from_email',$newTask($sharedTaskArgs));
$editTask($reassigned['id'],['assignee_id'=>1]);
no(fn()=>$call(2,'task_status',['id'=>$reassigned['id'],'expected_revision'=>2,'completed'=>true]),403,'reassignment immediately withdraws the previous assignee’s completion rights');
yes(reminder_tick_v1($pdo,2,$noticeTime($taskWhen+60))===0&&reminder_tick_v1($pdo,1,$noticeTime($taskWhen+60))===1,'the reminder follows reassignment to the current assignee');

$former=$call(1,'task_create_from_email',$newTask($sharedTaskArgs));
$call(1,'member_save',['email'=>'member@example.test','role'=>'viewer','expected_revision'=>1]);
yes(!$taskView(2,$former['id'])['source']['task']['can_update']&&$taskView(1,$former['id'])['source']['task']['assignee_id']===0&&
    reminder_tick_v1($pdo,2,$noticeTime($taskWhen+60))===0,'downgrading an assignee cancels their assignment and queued reminder');
$call(1,'member_remove',['user_id'=>2,'expected_revision'=>2]);
$call(1,'member_save',['email'=>'member@example.test','role'=>'editor','expected_revision'=>0]);
yes(!$taskView(2,$former['id'])['source']['task']['can_update'],'rejoining cannot reactivate a former task assignment');

$archived=$call(1,'task_create_from_email',$newTask($sharedTaskArgs));
$productionRevision=(int)vp3_desk_q_v1($pdo,'SELECT revision FROM vp3_productions_v1 WHERE id=?',[$pid])->fetchColumn();
vp3_production_owner_v1($pdo,1,'production_archive',['id'=>$pid,'operation_id'=>bin2hex(random_bytes(16)),'expected_revision'=>$productionRevision],$authority);
no(fn()=>$call(1,'task_create_from_email',$newTask($sharedTaskArgs)),409,'archived productions cannot create tasks');
yes(!$taskView(2,$archived['id'])['source']['task']['can_update']&&reminder_tick_v1($pdo,2,$noticeTime($taskWhen+60))===0,'archiving makes tasks read-only and stops reminders');
vp3_production_owner_v1($pdo,1,'production_restore',['id'=>$pid,'operation_id'=>bin2hex(random_bytes(16)),'expected_revision'=>$productionRevision+1],$authority);
yes($taskView(2,$archived['id'])['source']['task']['reminder_epoch']===0,'restoring a production leaves its cancelled reminders cleared');
