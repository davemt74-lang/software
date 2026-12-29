<?php
declare(strict_types=1);

// Real selector, owner policy checks, native observations, checkpoint and DDD.
// Each run uses a disposable SQLite owner fixture. No bootstrap or network.
if(PHP_SAPI!=='cli'||function_exists('db'))exit(64);
define('VP3_TRIAL_RECOVERY_V7',true);
require __DIR__.'/fixtures/autonomous-owner-v7.php';
require_once dirname(__DIR__).'/includes/agent-specialist-discovery-v5.php';
require_once dirname(__DIR__).'/includes/agent-loop-v1.php';
require_once dirname(__DIR__).'/includes/agent-loop-runner-v1.php';

$dir=sys_get_temp_dir().'/agent-loop-runtime-'.bin2hex(random_bytes(8));
try{
    $before=scope_messages();
    $scopes=vp3_agent_loop_candidates_v1($pdo,0,8);
    scope_check(array_column($scopes,'agent_id')===[0,17,18,19],'Both owners and their exact scopes are eligible');
    $origins=[];
    // Respect the real clock and allow a slower CI host to yield after one owner.
    while(count($origins)<count($scopes)){
        $origin=$origins?'timer':'cron';
        if($origins)sleep(10);
        $run=vp3_agent_loop_run_v1($pdo,$origin,$dir,count($scopes)-count($origins));
        scope_check($run['state']==='complete'&&$run['completed']>0&&$run['completed']===$run['attempted']
            &&$run['completed']<=min(8,count($scopes)-count($origins)),'Each admitted scope committed an independent turn');
        for($i=0;$i<$run['completed'];$i++)$origins[]=$origin;
        scope_check($run['cursor']===$scopes[count($origins)-1]['id'],'The durable cursor follows the completed scope');
        scope_check(vp3_agent_loop_run_v1($pdo,'cron',$dir)['state']==='recent','A competing cron pass yields');
    }
    foreach($scopes as $index=>$row){
        $user=agent_cognitive_loop_v310_user((int)$row['user_id']);
        $agent=(int)$row['agent_id'];
        $policy=vp3_initiative_policy_v1($user,$agent);
        [$view,$allowed]=vp3_initiative_in_scope_v1($user,$agent,static function()use($pdo,$user,$agent,$policy){
            [, , ,$epochs]=vp3_loop_scope_v1($pdo,$user,$policy);
            return [vp3_agent_loop_diagnostics_v1($pdo,$user,$agent,$policy['conversation_id'],time()),$epochs];
        });
        scope_check($view['origin']===$origins[$index]&&$view['presence']==='away'&&$view['cycles']===1
            &&$view['status']==='running','DDD confirms the actual scheduler for agent '.$agent);
        scope_check(array_keys($view['roles'])===array_keys($allowed)&&isset($view['roles']['ob1'])
            &&($agent!==17||count($view['roles'])===29),'DDD contains only authorized roles for agent '.$agent);
        scope_check(array_sum(array_column($view['roles'],'inspections'))>0,'Native sources were inspected for agent '.$agent);
    }
    scope_check($before===scope_messages()&&!scope_runs(1,17,'initiative.plan')
        &&vp3_agent_memory_scope_current_v410($one)===17&&!$pdo->inTransaction(),
        'No model plan, Chat message, leaked memory scope or open transaction');
    echo "PASS Agent loop scheduler, native inspections and DDD across four scopes and two owners\n";
}finally{
    foreach(glob($dir.'/*') as $file)unlink($file);
    if(is_dir($dir))rmdir($dir);
}
