<?php
declare(strict_types=1);

$handoffInput=$newTask($sharedTaskArgs);
$handoffId=$handoffInput['id'];
$handoffUrl='/vp3/production-desk.php?production='.$pid.'&task='.$handoffId;
$handoffNotices=static fn()=>vp3_desk_q_v1($pdo,"SELECT type,user_id,body FROM notifications
    WHERE target_url=? AND type<>'production_task_reminder' ORDER BY id",[$handoffUrl])->fetchAll(PDO::FETCH_ASSOC);
$noticeSummary=static fn()=>array_map(static fn($notice)=>[$notice['type'],(int)$notice['user_id']],$handoffNotices());
$taskProgress=static fn(int $actor)=>$taskView($actor,$handoffId)['source']['task'];
$progressInput=static fn(string $progress,string $note,array $more=[])=>[
    'id'=>$handoffId,'progress'=>$progress,'note'=>$note,
]+$more+['expected_revision'=>$taskView(1,$handoffId)['revision']];
$providerCalls=$GLOBALS['email_http_calls'];

$call(1,'task_create_from_email',$handoffInput);
$replay=$call(1,'task_create_from_email',$handoffInput);
yes($replay['replayed']&&$noticeSummary()===[['production_task_assigned',2]],'new work creates one directly linked assignee notice even when creation is retried');
$movedDue=gmdate('Y-m-d\TH:i',$taskWhen+7200);
$editTask($handoffId,['due_local'=>$movedDue]);
$editTask($handoffId,['due_local'=>$movedDue]);
yes($noticeSummary()===[['production_task_assigned',2],['production_task_due_changed',2]],'changing an open task deadline notifies the current assignee once and unrelated resaves stay quiet');
yes(!str_contains(json_encode($handoffNotices()),$handoffInput['title']),'handoff notices keep task and inbox contents behind the authorized task link');

no(fn()=>$call(3,'task_progress',$progressInput('blocked','Viewer update')),403,'a production viewer cannot update a task’s progress');
no(fn()=>$call(4,'task_progress',$progressInput('blocked','Outsider update')),404,'a user outside the production cannot change task progress');
no(fn()=>$call(2,'task_progress',$progressInput('completed','Invalid state')),422,'task progress accepts only the supported open statuses');
no(fn()=>$call(2,'task_progress',$progressInput('in_progress',str_repeat('a',1001))),422,'progress notes have a server-enforced length limit');
$call(2,'task_progress',$progressInput('in_progress','Calling the location lead.'));
$mine=array_column($queue(2)['items'],null,'id')[$handoffId]??null;
yes($mine&&$mine['progress']==='in_progress'&&$mine['progress_note']==='Calling the location lead.'
    &&$taskProgress(2)['reminder_epoch']===$taskWhen&&count($handoffNotices())===2,'the current assignee can share progress without changing the scheduled reminder or sending a blocker notice');

$blocker='Waiting for <signed permit> before pickup.';
$block=$progressInput('blocked',$blocker,['operation_id'=>bin2hex(random_bytes(16))]);
$call(2,'task_progress',$block);
yes($call(2,'task_progress',$block)['replayed']&&$noticeSummary()===[
    ['production_task_assigned',2],['production_task_due_changed',2],['production_task_blocked',1],
],'the first blocked transition sends one notice to the owner even when the assignee retries');
$blocked=$queue(1,'blocked',$pid);
yes($blocked['supports_progress']&&count($blocked['items'])===1&&$blocked['items'][0]['id']===$handoffId
    &&$blocked['items'][0]['progress_note']===$blocker&&$taskProgress(3)['progress_note']===null,
    'Team Tasks can find the blocker while only the owner and assignee can read its note');
no(fn()=>$queue(2,'blocked',$pid),403,'the Blocked team view remains owner-only');
no(fn()=>$queue(2,'blocked'),422,'the Team Tasks filter cannot be injected into a personal queue');
$call(2,'task_progress',$progressInput('blocked','Permit request sent. Waiting for confirmation.'));
$same=$progressInput('blocked','Permit request sent. Waiting for confirmation.');
$result=$call(2,'task_progress',$same);
yes($result['revision']===$same['expected_revision']&&count($handoffNotices())===3,'editing an existing blocker updates the note without another alert and an identical edit is a no-op');

$call(1,'member_save',['email'=>'viewer@example.test','role'=>'contributor','expected_revision'=>1]);
$editTask($handoffId,['assignee_id'=>3,'due_local'=>gmdate('Y-m-d\TH:i',$taskWhen+10800)]);
yes($noticeSummary()=== [
    ['production_task_assigned',2],['production_task_due_changed',2],['production_task_blocked',1],['production_task_assigned',3],
]&&$taskProgress(2)['progress_note']===null&&$taskProgress(3)['progress_note']==='Permit request sent. Waiting for confirmation.',
    'reassignment with a due change sends one notice to the new assignee and moves access to the progress note');
no(fn()=>$call(2,'task_progress',$progressInput('open','Former assignee update')),403,'a former assignee immediately loses progress controls');
$call(3,'task_progress',$progressInput('in_progress','Permit confirmed.'));
yes($queue(1,'blocked',$pid)['items']===[],'resuming work removes the task from the owner’s Blocked view');
$call(3,'task_progress',$progressInput('blocked','Waiting for pickup time.'));
yes(count($handoffNotices())===5&&$noticeSummary()[4]===['production_task_blocked',1],'a new blocker after work resumes alerts the owner again');
$call(3,'task_status',['id'=>$handoffId,'expected_revision'=>$taskView(1,$handoffId)['revision'],'completed'=>true]);
no(fn()=>$call(3,'task_progress',$progressInput('blocked','After completion')),409,'a finished task must be reopened before progress can change');
yes($queue(1,'blocked',$pid)['items']===[]&&$taskProgress(1)['progress']==='completed','completing blocked work removes it from the blocked queue and preserves completion');
yes($GLOBALS['email_http_calls']===$providerCalls,'assignment, due date, progress and blocker notices never call the inbox provider');

// Simulate the existing schema in this isolated database before running its actual installer.
$legacyInput=$newTask($sharedTaskArgs);
$call(1,'task_create_from_email',$legacyInput);
$legacyPdo=email_test_db($dsn);
$legacyPdo->exec('ALTER TABLE vp3_desk_tasks_v1 DROP COLUMN progress_state');
$legacyPdo->exec('ALTER TABLE vp3_desk_tasks_v1 DROP COLUMN progress_note');
$legacyView=vp3_production_task_queue_v1($legacyPdo,2,['scope'=>'mine','filter'=>'open'],$authority);
$oldItem=array_column($legacyView['items'],null,'id')[$legacyInput['id']]??null;
yes(!$legacyView['supports_progress']&&$oldItem&&$oldItem['can_update']&&!$oldItem['can_progress'],
    'existing tasks remain usable before Database Upgrade enables progress controls');
vp3_desk_install_v1($legacyPdo,$mysql?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4':'');
vp3_desk_install_v1($legacyPdo,$mysql?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4':'');
$upgradeView=vp3_production_task_queue_v1($legacyPdo,2,['scope'=>'mine','filter'=>'open'],$authority);
$kept=array_column($upgradeView['items'],null,'id')[$legacyInput['id']]??null;
yes($upgradeView['supports_progress']&&$kept&&$kept['can_progress']&&$kept['progress']==='open'
    &&$kept['progress_note']===''&&$taskView(2,$legacyInput['id'])['source']['task']['reminder_epoch']===$taskWhen
    &&$taskProgress(1)['completed'],'a repeated Database Upgrade adds progress while retaining old assignments, schedules and completion');
