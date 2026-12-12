<?php
declare(strict_types=1);

// Use the task endpoint fixture's account resolver, real task records, and reminder ledger.
define('VP3_TASK_CONTROLS_FIXTURE_ONLY_V2',true);
require __DIR__.'/agent-task-controls-v1.php';
require_once dirname(__DIR__).'/includes/agent-chat-boundary-v380.php';
require_once dirname(__DIR__).'/includes/agent-morning-brief-actions-v1.php';
function user_agent_get_v236($pdo,$uid,$aid){
    return $uid===1&&in_array($aid,[7,8],true)?['id'=>$aid,'owner_user_id'=>1,'is_active'=>1]:null;
}
function user_agent_principal_v236($u,$a){
    return ['kind'=>'user_agent','agent_id'=>$a['id'],'owner_user_id'=>$u['id']];
}
$checks=0;$u=['id'=>1,'is_active'=>1];$p=user_agent_principal_v236($u,['id'=>7]);
$now=new DateTimeImmutable('2026-02-01T12:00:00Z');
$task=runControl(['action'=>'save','kind'=>'task','title'=>'Pickup','request_id'=>'brief-task-test'])['record'];
$task=command('remind',$task,['schedule'=>['start_local'=>'2026-02-01T12:05','timezone'=>'UTC','recurrence'=>'daily']])['record'];
$now=$now->modify('+6 minutes');
reminder_tick_v1($pdo,1,$now);
$records=['office:task:'.$task['id']=>['specialist'=>'tasks','title'=>'Pickup','next_step'=>'Confirm pickup']];
$buttons=static fn($agent=7,$chat=10)=>vp3_morning_brief_actions_v1($pdo,$u,$agent,$chat,$records);
$visible=$buttons();
ck(count($visible)===1&&$visible[0]['id']===$task['id']&&$visible[0]['occurrence']>0,'the briefing resolves the exact current due task');
ck(!$buttons(8,11)&&!$buttons(7,11),'another agent or conversation cannot reuse task actions');
$target=$visible[0];
$task=command('occurrence',$target,['operation'=>'snooze','minutes'=>10,'expected_revision'=>$target['occurrence']])['record'];
rejects(fn()=>command('occurrence',$task,['operation'=>'snooze','minutes'=>10,'expected_revision'=>$target['occurrence']+1]),'a different occurrence cannot be snoozed from an old brief',409);
rejects(fn()=>command('occurrence',$target,['operation'=>'snooze','minutes'=>10,'expected_revision'=>$target['occurrence']]),'a second device cannot resnooze the previous occurrence',409);
$task=command('reschedule',$task,['due_at'=>'2026-02-03'])['record'];
ck($buttons()[0]['due']==='2026-02-03'&&$task['reminder']['recurrence']==='daily','the new date preserves reminder recurrence');
command('status',$task,['status'=>'completed']);
ck($buttons()===[],'a completed task loses all actions on the next read');
$pair=['planning:calendar:event:77'=>['specialist'=>'planning','title'=>'Workshop','next_step'=>'Resolve overlap','trigger'=>'conflict','related_ref'=>'planning:calendar:event:78'],
    'planning:calendar:event:78'=>['specialist'=>'planning','title'=>'Standup','next_step'=>'Review schedule']];
$rows=vp3_morning_brief_actions_v1($pdo,$u,7,10,$pair);
ck(count($rows)===1&&$rows[0]['id']===77&&$rows[0]['conflict']['id']===78&&$rows[0]['urgent'],'a conflict groups the two verified events once');
unset($pair['planning:calendar:event:78']);
ck(!isset(vp3_morning_brief_actions_v1($pdo,$u,7,10,$pair)[0]['conflict']),'an unavailable second event cannot supply a link');
