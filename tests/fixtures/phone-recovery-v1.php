<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||!isset($scope,$act,$pdo))exit;
require __DIR__.'/phone-project-helpers-v1.php';
$ctx=[1,0,8];$chatCount=$count('chat_conversations');
$uuid=fn()=>bin2hex(random_bytes(16));
$test=fn($name,$value)=>ppd_check((bool)$value,$name);
$monitor=fn($job,$at)=>vp3_phone_transaction_v1($pdo,fn()=>[vp3_project_monitor_v1($pdo,$ctx,$job['project_id'],$at,true)])[0];
$info=fn($job,$n)=>$project($job)['steps'][$n-1];
$choose=fn($job,$n)=>$decision($job,$n)+['stamp'=>$info($job,$n)['stamp']];
$marker=fn($job)=>vp3_phone_sql_v1($pdo,"SELECT * FROM vp3_phone_chat_turns_v1 WHERE query_hash=? AND map_link='project' AND answer LIKE 'Project review%' ORDER BY assistant_message_id DESC",[$job['project_id']])->fetch();
$flags=fn($job)=>vp3_phone_sql_v1($pdo,'SELECT reason FROM vp3_phone_project_signals_v1 WHERE project_id=? AND cleared_epoch=0 ORDER BY reason',[$job['project_id']])->fetchAll(PDO::FETCH_COLUMN);
$first=$plan([$step($scope,'Inspect kitchen'),$step($b,'Private estimate','estimate',1),$step($c,'Confirm repair','answer',2,true)]);
$op('project_start',$first);
$deadline=$info($first,1)['due'];
$test('Warning 1 · No alert on a new assignment',!$monitor($first,time())&&!$flags($first));
$test('Warning 2 · No warning outside the last quarter',!$monitor($first,$deadline-21601));
$test('Warning 3 · Warn before an unaccepted task expires',$monitor($first,$deadline-21600)===1&&$flags($first)===['risk']);
$test('Warning 4 · Repeat worker pass is silent',!$monitor($first,$deadline-10000));
$test('Warning 5 · Deadline breach replaces early warning',$monitor($first,$deadline)===1&&$flags($first)===['overdue']);
$acceptStep($scope,$first,1);
$test('Warning 6 · Quiet accepted work is detected',$monitor($first,$deadline-300)===1&&$flags($first)===['risk']);
$test('Warning 7 · Recent progress clears risk',vp3_recovery_risk_v1(['extension'=>null,'status'=>'active','last'=>$deadline-400,'due'=>$deadline],$deadline-300,0,24,false)==='');
$test('Warning 8 · An approaching scheduled run flags overlap',str_contains(vp3_recovery_risk_v1(['extension'=>null,'status'=>'active','last'=>time(),'due'=>$deadline],time(),time()+1800,24,false),'next run'));
$test('Warning 9 · Evidence alert supersedes generic warning',vp3_recovery_risk_v1(['extension'=>null,'status'=>'waiting','due'=>$deadline],$deadline-1,0,24,true)==='');
$op('project_pause',$decision($first,1));
$test('Warning 10 · Pause clears risks and prevents reminders',!$monitor($first,$deadline-60)&&!$flags($first));
$op('project_resume',$decision($first,1));

$ask=fn($due)=>$phone($scope,'work',$fields($first,1)+['work_action'=>'extension','due'=>$due,'note'=>'Waiting for the keys','work_revision'=>(int)$ref($first,1)['work_revision']]);
$proposal=fn($job)=>$info($job,1)['extension'];
$answer=fn($job,$yes)=>['work_action'=>$yes?'extended':'refused','proposal'=>$proposal($job)['revision'],'timezone'=>'America/Phoenix']+$approval($job,1);
ppd_reject(422,fn()=>$ask($deadline),'Deadline 1 · Earlier or unchanged times rejected');
ppd_reject(422,fn()=>$ask($deadline+28*86400),'Deadline 2 · Maximum duration enforced');
$ask($deadline+3600);
$test('Deadline 3 · Request does not change deadline',$info($first,1)['due']===$deadline&&$proposal($first)['until']===$deadline+3600);
ppd_reject(409,fn()=>$ask($deadline+7200),'Deadline 4 · Pending request cannot be overwritten');
$old=$answer($first,true);
ppd_reject(403,fn()=>$phone($scope,'work',$old),'Deadline 5 · Recipient cannot approve own extension');
$op('work',$answer($first,false));
$test('Deadline 6 · Decline preserves due date and clears proposal',!$proposal($first)&&$info($first,1)['due']===$deadline);
$ask($deadline+7200);
ppd_reject(409,fn()=>$op('work',$old),'Deadline 7 · Stale owner tab cannot accept a newer request');
$ok=$answer($first,true);
ppd_reject(403,fn()=>$op('work',['confirmed'=>false]+$ok),'Deadline 8 · Decision requires confirmation');
$op('work',['due'=>$deadline+9000]+$ok);
$test('Deadline 9 · Approved time is server bound and reminders follow it',(int)$ref($first,1)['work_next']===$deadline+7200&&$info($first,1)['due']===$deadline+7200&&!$proposal($first));
ppd_reject(409,fn()=>$op('work',$ok),'Deadline 10 · Double approval cannot apply twice');
$reply($scope,$first,1,'Done');$approve($first,1);
$acceptStep($b,$first,2);$work($b,$first,2,'blocked');
$monitor($first,time());
$mark=$marker($first);$view=vp3_project_card_v1($pdo,$mark);
$test('Feed 1 · Main Feed describes the live issue',str_contains($view['message'],'Work blocked')&&str_contains($view['message'],'Private estimate'));
$test('Feed 2 · Action opens the precise affected step',str_contains($view['actions'][0]['url'],'phone_project='.$first['project_id'].'&phone_step=2'));
$test('Feed 3 · Recommendation explains separation',str_contains($view['message'],'separate follow-up'));
$test('Feed 4 · Separate and backup both have preview links',str_contains(json_encode($view['actions']),'phone_review=separate')&&str_contains(json_encode($view['actions']),'phone_review=backup'));
$test('Feed 5 · Marker contains no private response or project title',!str_contains($mark['answer'],'Private')&&!str_contains($mark['answer'],'keys'));
$test('Feed 6 · Another conversation cannot open this card',!vp3_project_card_v1($pdo,['conversation_id'=>10]+$mark)['actions']);
$test('Feed 7 · Another owner cannot open this card',!vp3_project_card_v1($pdo,['owner_user_id'=>2]+$mark)['actions']);
$test('Feed 8 · Repeated checks do not post another intervention',!$monitor($first,time()+90)&&$mark['assistant_message_id']===$marker($first)['assistant_message_id']);

$split=$choose($first,2);$before=$tasks();$original=$ref($first,2);
$test('Follow-up 1 · Preview identifies the whole blocked branch',$info($first,2)['branch']===[2,3]);
ppd_reject(403,fn()=>$op('project_separate',['confirmed'=>false]+$split),'Follow-up 2 · Confirmation required');
ppd_reject(403,fn()=>$op('project_separate',['conversation_id'=>10]+$split),'Follow-up 3 · Other private chat cannot split');
$child=$op('project_separate',$split);
$test('Follow-up 4 · Existing task and exchange stay with work',$child['sent']===0&&$tasks()===$before&&$ref($child,1)['exchange_id']===$original['exchange_id']&&$info($child,1)['task']==$original['work_id']);
$test('Follow-up 5 · No invented approval in original project',$project($first)['state']==='complete'&&$project($first)['approved']===1&&$info($first,2)['status']==='moved');
$test('Follow-up 6 · Child and parent link to each other',$project($child)['parent']===$first['project_id']&&$info($first,2)['followup']===$child['project_id']);
$test('Follow-up 7 · Hold and prerequisite stay together',$info($child,2)['after']===1&&$info($child,2)['hold']&&!$info($child,2)['task']);
ppd_reject(409,fn()=>$op('project_separate',$split),'Follow-up 8 · Old decision cannot move the task twice');
$test('Feed 9 · Old card no longer offers a handoff',count(vp3_project_card_v1($pdo,$mark)['actions'])===1);
$reply($b,$child,1,'$120 parts');$approve($child,1);
$test('Follow-up 9 · Approved estimate does not release a held repair',$info($child,2)['status']==='ready'&&!$info($child,2)['task']);
$test('Follow-up 10 · Separate work excluded from training as a completed original',vp3_lesson_case_v1($pdo,$ctx,vp3_project_get_v1($pdo,$ctx,$first['project_id']),time())===null);
$op('project_skip',$decision($child,2));

$other=$plan([$step($scope,'Lock check'),$step($d,'Check cooler'),$step($scope,'Report','answer',-1,true)]);
$op('project_start',$other);$acceptStep($scope,$other,1);$work($scope,$other,1,'blocked');
$old=$ref($other,1);$origTask=$info($other,1)['task'];$before=$tasks();
$handoff=['recipient'=>$b,'hours'=>6,'message'=>'Send only the lock status']+$choose($other,1);
$test('Backup 1 · Eligible candidates exclude the current phone',in_array($b['device_id'],$info($other,1)['backups'],true)&&!in_array($id,$info($other,1)['backups'],true));
$test('Backup 2 · Someone blocked on other work is excluded',!in_array($id,$info($other,2)['backups'],true));
ppd_reject(409,fn()=>$op('project_backup',['recipient'=>$scope]+$handoff),'Backup 3 · Same phone cannot be its own replacement');
ppd_reject(422,fn()=>$op('project_backup',['message'=>'']+$handoff),'Backup 4 · New instructions are required');
ppd_reject(403,fn()=>$op('project_backup',['confirmed'=>false]+$handoff),'Backup 5 · No unconfirmed transfer');
$work($scope,$other,1,'in_progress');
ppd_reject(409,fn()=>$op('project_backup',$handoff),'Backup 6 · Intervening progress invalidates the choice');
$sent=$op('project_backup',$choose($other,1)+$handoff);
$test('Backup 7 · One transfer keeps the task id and task count',$sent['task']===$origTask&&$tasks()===$before&&$sent['sent']===1);
$test('Backup 8 · Previous assignment withdrawn',vp3_work_row_v1($pdo,[1,$id,$old['exchange_id']])['state']==='canceled');
$new=vp3_work_row_v1($pdo,[1,$b['device_id'],$sent['new_id']]);
$test('Backup 9 · Only fresh text reaches the new recipient',$new['message']===$handoff['message']&&!str_contains(json_encode(vp3_work_log_v1($new)),'Lock check'));
$test('Backup 10 · A new deadline leaves the later hold intact',$new['work_due']-$new['created_epoch']===21600&&$info($other,3)['hold']&&!$info($other,3)['task']);
ppd_reject(409,fn()=>$op('project_separate',$choose($other,1)),'Guard · Cannot bypass an all-prior dependency by splitting');
$op('project_stop',$decision($other,1));

$make=fn()=>['routine_id'=>$uuid(),'title'=>'Weekly closing','timezone'=>'America/Phoenix','revision'=>0,
    'start'=>time()+7200,'repeat'=>'daily','count'=>3,'steps'=>[$step($scope,'Inspection'),$step($c,'Owner review','answer',1,true)]];
$r=$make();$rid=$r['routine_id'];$op('project_schedule',$r);
$miss=fn()=>vp3_recovery_list_v1($pdo,$ctx)[$rid][0];
$routine=fn()=>vp3_routine_get_v1($pdo,$ctx,$rid);
$due=fn($t)=>vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_routines_v1 SET fire_at=? WHERE routine_id=?',[$t,$rid]);
$due(time()-90000);
$test('Recovery 1 · Expired slot recorded without sending',!vp3_routine_tick_v1($pdo,time())['started']&&$miss()['reason']==='expired');
$test('Recovery 2 · Miss ledger contains no phone or instruction',!str_contains(json_encode($miss()),'Please')&&!str_contains(json_encode($miss()),$id)&&!isset(vp3_recovery_list_v1($pdo,[2,0,9])[$rid]));
$retry=fn()=>['miss_id'=>$miss()['id'],'miss_revision'=>$miss()['revision'],'revision'=>(int)$routine()['revision'],'start'=>time()+1200,'repeat'=>'once','count'=>1]+$r;
$bad=$retry();$bad['steps'][1]['hold']=false;
ppd_reject(422,fn()=>$op('project_retry',$bad),'Recovery 3 · Cannot weaken approval holds');
ppd_reject(409,fn()=>$op('project_retry',['start'=>(int)$routine()['fire_at']]+$retry()),'Recovery 4 · Regular slot collision refused');
$old=$retry();$op('project_retry',$old);
ppd_reject(409,fn()=>$op('project_retry',$old),'Recovery 5 · Duplicate confirmation rejected');
$op('project_retry_cancel',$retry());
$test('Recovery 6 · Cancellation disarms worker and erases payload',!$miss()['retry']&&!$pdo->query('SELECT body FROM vp3_phone_misses_v1')->fetchColumn());
$op('project_retry',$retry());
$test('Recovery 7 · No early send or regular schedule drift',!vp3_recovery_tick_v1($pdo,time())&&(int)$routine()['fire_at']===$r['start']+86400);
vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_misses_v1 SET retry_at=? WHERE routine_id=?',[time(),$rid]);
$candidate=$pdo->query('SELECT *,0 AS agent_id,8 AS conversation_id FROM vp3_phone_misses_v1')->fetch();
$previousTasks=$tasks();
$worker=<<<'PHP'
define('STONEFELLOW_ROOT',$argv[1]);
function url(string $path):string{return '/vp3'.$path;}
require 'tests/phone-push-delivery-fixture-v1.php';
require 'includes/phone-tracking-chat-v1.php';
foreach(['agent-memory-scope-v410','agent-brain-v82','agent-brain-v122','agent-memory-lifecycle-v123','agent-task-lifecycle-v123','agent-task-controls-v1'] as $name)require_once 'includes/'.$name.'.php';
if(!function_exists('setting')){function setting($key,$default=''){return $key==='personal_capabilities_seed_v242'?'1':$default;}}
require_once 'includes/personal-capabilities-v242.php';
$GLOBALS['ppd_db']=$pdo=ppd_connect(trim(fgets(STDIN)));
$row=json_decode(fgets(STDIN),true);
echo "ready\n";
if(trim(fgets(STDIN))!=='go')exit(1);
echo (int)vp3_phone_transaction_v1($pdo,fn()=>[vp3_recovery_retry_v1($pdo,$row,time())])[0];
PHP;
$children=[];$starts=[];
try{
    for($i=0;$i<2;$i++){
        $proc=proc_open([PHP_BINARY,'-r',$worker,STONEFELLOW_ROOT],[['pipe','r'],['pipe','w'],['pipe','w']],$pipes,dirname(__DIR__,2));
        $children[]=[$proc,$pipes];
        fwrite($pipes[0],$dsn."\n".json_encode($candidate)."\n");
    }
    foreach($children as [,$pipes])if(trim((string)fgets($pipes[1]))!=='ready')throw new RuntimeException(stream_get_contents($pipes[2]));
    foreach($children as [,$pipes])fwrite($pipes[0],"go\n");
    foreach($children as [,$pipes]){
        $starts[]=trim(stream_get_contents($pipes[1]));
        if(end($starts)==='')throw new RuntimeException(stream_get_contents($pipes[2]));
    }
}finally{
    foreach($children as [$proc,$pipes]){foreach($pipes as $pipe)fclose($pipe);proc_close($proc);}
}
sort($starts);
$test('Recovery 8 · Simultaneous cron processes start exactly one run',$starts===['0','1']&&$tasks()===$previousTasks+1);
$launched=$routine()['last_project'];
$test('Recovery 9 · Original schedule and replacement share run history',$launched&&$op('project_history',['routine_id'=>$rid])['runs'][0]['id']===$launched&&!isset(vp3_recovery_list_v1($pdo,$ctx)[$rid]));
$due(time());$before=$tasks();
$test('Recovery 10 · Active replacement blocks overlapping regular work',!vp3_routine_tick_v1($pdo,time())['started']&&$miss()['reason']==='overlap'&&$before===$tasks());
$op('project_retry',$retry());
vp3_recovery_fence_v1($pdo,1,$id);
$test('Guard · Permission change erases the retry',!$miss()['retry']);
$op('project_retry',$retry());
$op('project_suspend',['routine_id'=>$rid,'revision'=>(int)$routine()['revision']]);
$test('Guard · Pause disarms a reviewed replacement',!$miss()['retry']);
$test('Feed 10 · Scheduler and intervention actions never create a sidebar chat',$count('chat_conversations')===$chatCount);
echo "PASS Phone Phase 14 · ".($GLOBALS['ppd_checks']-$initial)." checks on ".($mysql?'mysql':'sqlite')."\n";
