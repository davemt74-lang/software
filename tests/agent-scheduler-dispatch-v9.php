<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(64);
// Reuse the real durable claim and 28-role cross-mode rotation fixture.
require __DIR__.'/ob1-scheduling-regression-v1.php';
require_once dirname(__DIR__).'/includes/agent-worker-interval-v1.php';
require_once dirname(__DIR__).'/includes/agent-initiative-engagement-status-v1.php';
require_once dirname(__DIR__).'/includes/agent-initiative-opportunity-schedule-v1.php';
$before=$checks;
$db->legacy=false;
$db->exec('DELETE FROM agent_workflow_runs; DELETE FROM agent_workflow_actions');
$native=static function(int $id,string $role,int $remaining,int $priority=10,int $age=600)use($push,$db):void{
    $push($id,$age,$age,0,$role);
    $db->prepare("UPDATE agent_workflow_runs SET work_priority=?,goal=json_set(goal,'$._deadline_v9',?,
        '$._specialist_management.id',?) WHERE id=?")
        ->execute([$priority,time()+$remaining,$role,$id]);
};
foreach(range(1,33) as $i)$native($i,'tasks',8000,10,1000-$i);
$native(34,'planning',1500,14);
$native(35,'gmail',40,14);
$native(36,'research',-5,18);
$native(37,'hardware',1,10);
$db->exec("UPDATE agent_workflow_runs SET next_attempt_at=datetime('now','+10 minutes') WHERE id=37");
check($open()[0]===35&&$waiting()===35&&$claim()===35,'A newly urgent deadline beats 33 older jobs before LIMIT on all paths');
check($open()[0]===34&&$waiting()===34,'An elapsed deadline loses its boost and a deferred action stays deferred');
$allowed=vp3_independent_roles_v9($db,1,['tasks'],true);
check(!in_array('gmail',$allowed,true)&&!in_array('tasks',$allowed,true)&&in_array('planning',$allowed,true),
    'Skip slow and already served roles');
$extra=static fn(array $roles)=>agent_job_claim_next_v1900($db,$user,'cloud','cloud:u1:primary',25,$selection,$roles)['run_id']??0;
check($extra($allowed)===34,'A slow role does not block a second independent role');
check($extra(['research'])===36,'A held task page cannot hide another specialist');
check(!$extra(['hardware']),'An independent turn cannot bypass retry time');
check($extra([])===0,'An empty role mask never selects a general task');
check($claim()===1&&vp3_independent_roles_v9($db,1,['planning'])===null,'Four active leases close supplemental capacity');
check(vp3_independent_roles_v9($db,2,[],true)===null,'No overlap without a current lease for the right owner');
$db->exec("UPDATE agent_workflow_runs SET status='completed'; UPDATE agent_workflow_runs SET status='executing',
    source_kind='other' WHERE id=35");
check(vp3_independent_roles_v9($db,1,['tasks'],true)===null,'No overlap with unrelated executor work');
$db->exec("UPDATE agent_workflow_runs SET status='completed'");
$native(38,'research',9000,20);
$native(39,'planning',25,10);
check($open()[0]===38&&$claim()===38,'Priority 20 retains precedence');
$db->exec("UPDATE agent_workflow_runs SET work_priority=1 WHERE id=39");
$native(40,'tasks',1400);
check($claim()===40,'An explicit owner adjustment survives re-ranking');
$latest=vp3_initiative_latest_discoveries_v9($db,1,7,$policy,['research','bogus']);
check(array_keys($latest)===['research']&&(int)$latest['research']['id']===38,'Single discovery lookup selects the newest job per approved lane');
check(!vp3_initiative_latest_discoveries_v9($db,2,7,$policy,['research'])
    &&!vp3_initiative_latest_discoveries_v9($db,1,7,$policy+['extra'=>true],['research']),
    'Other owners and partial policy matches receive no discovery results');
$dir=sys_get_temp_dir().'/vp3-reserved-'.bin2hex(random_bytes(12));
try{
    vp3_worker_interval_save_v1($dir,'15','');
    $now=time();
    $busy=vp3_worker_interval_tick_v1($dir,$now,'cron',true);
    check(vp3_worker_release_busy_v9($dir,$busy),'A missed pass returns its slot');
    $second=vp3_worker_interval_tick_v1($dir,$now+5,'timer');
    $state=vp3_worker_interval_read_v1($dir);
    check($second['due']&&$state['calls']===$now&&$state['seen']===$now,'A timer can pick up the slot without repeating call authorization');
    check(!vp3_worker_release_busy_v9($dir,$busy)&&!vp3_worker_interval_tick_v1($dir,$now+6,'timer')['due'],
        'A delayed busy receipt cannot release another launcher’s reservation');
}finally{
    foreach(glob($dir.'/*') as $path)unlink($path);
    rmdir($dir);
}
echo 'SCHEDULER_DISPATCH_V9=PASS '.($checks-$before)." additional checks\n";
