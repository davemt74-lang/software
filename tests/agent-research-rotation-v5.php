<?php
declare(strict_types=1);

define('VP3_TASK_RESEARCH_READY_V5',true);
require __DIR__.'/agent-initiative-task-research-pipeline-v1.php';
require_once dirname(__DIR__).'/includes/agent-initiative-research-schedule-v1.php';

$add=static function(int $id,string $time='')use($pdo,$grant){
    $q=$pdo->prepare("INSERT INTO agent_memory_items(id,user_id,user_agent_id,memory_type,subject,memory_text,memory_hash,is_active,metadata_json)
        VALUES(?,1,17,'task',?,?,?,1,?)");
    $q->execute([$id,'Oven review '.$id,'Private owner work '.$id,'review-'.$id,json_encode(['due_at'=>$time])]);
    $saved=$grant('/research task #'.$id.': commercial oven ventilation standard '.$id);
    if($saved['tool_receipt']['status']!=='completed')throw new RuntimeException('Expected a saved owner grant.');
};
$readPage=static function()use($pdo,$scope,$policy,$user){
    return vp3_initiative_in_scope_v1($user,17,static function()use($pdo,$scope,$policy){
        $coverage=[];$page=[];
        $items=vp3_initiative_research_candidates_v1($pdo,$scope,$policy,new DateTimeImmutable(),null,$coverage,$page);
        return [$items,$page,$coverage];
    });
};
$pdo->exec("UPDATE agent_memory_items SET is_active=0 WHERE subject='public-research-task:1002'");
$first=950000;
$add($first,gmdate('Y-m-d H:i:s',time()+3600));
for($i=1;$i<=5;++$i)$add($first+$i*10);
$older='task-research:'.$first;
scope_check(!isset($evidence()[$older])&&isset($evidence([$older])[$older]),'the sixth approval is beyond the ordinary page and available by exact ID');
[$items,$page,$coverage]=$readPage();
scope_check(array_key_first($items)===$older&&$coverage['task_research']==='limited'&&count($page['inspected'])===5,
    'the scheduler protects an older expiring decision and keeps incomplete coverage visible');
$status=vp3_initiative_schedule_research_v1($pdo,$user,$policy);
$jobs=scope_runs(1,17,'initiative.prepare');
$work=json_decode(end($jobs)['goal'],true);
scope_check($status==='queued'&&$work['primary']===$older&&count($work['sources'])===1&&$work['opportunity_lane']==='research',
    'the independent worker selects the exact older approved topic without expanding its grant');
$job=(int)end($jobs)['id'];
$next=vp3_initiative_schedule_research_v1($pdo,$user,$policy);
$jobs=scope_runs(1,17,'initiative.prepare');
$second=(int)end($jobs)['id'];
$goal=json_decode(end($jobs)['goal'],true);
$afterSecond=$readPage()[1];
scope_check($next==='queued'&&$second!==$job&&$goal['primary']==='task-research:950050'
    &&array_keys($goal['sources'])===['task-research:950050'],
    'an independent grant can proceed while the earlier urgent assignment is still active');
scope_check(vp3_initiative_schedule_research_v1($pdo,$user,$policy)==='capacity'&&$readPage()[1]===$afterSecond
    &&scope_runs(1,17,'initiative.prepare')===$jobs,'a full Research queue cannot consume an uninspected page or add another job');
$finish=static function(int $id)use($pdo,$user){
    $result=vp3_initiative_execute_v1($pdo,$user,scope_claim($user,$id),static fn()=>'{}',
        ['search'=>static fn()=>['ok'=>true,'results'=>[]]],allowDelivery:false);
    if(!$result['ok'])throw new RuntimeException('Expected completed empty search.');
};
$finish($job);
$pdo->exec("UPDATE agent_memory_items SET is_active=0 WHERE subject='public-research-task:950000'");
unset($afterSecond["inspected"][$older]);
scope_check($readPage()[1]===$afterSecond&&!isset($readPage()[0][$older]),
    'withdrawing the urgent grant leaves the independent assignment and its cursor intact');
$finish($second);
[$prevItems,$previous]=$readPage();
scope_check($previous['before']>0&&array_key_first($prevItems)==='task-research:950040',
    'a saved position resumes after the admitted task');
for($i=6;$i<=11;$i++)$add($first+$i*10);
$pdo->exec("UPDATE agent_memory_items SET is_active=0 WHERE subject='public-research-task:950040'");
[$newItems,$progress]=$readPage();
scope_check($progress['before']===$previous['before']&&array_key_first($newItems)==='task-research:950030'
    &&!isset($newItems['task-research:950040'])&&!isset($newItems[$older]),
    'six new arrivals cannot displace older work and revocation removes a task before pickup');
$selected=vp3_initiative_schedule_research_v1($pdo,$user,$policy);
$jobs=scope_runs(1,17,'initiative.prepare');
scope_check($selected==='queued'&&json_decode(end($jobs)['goal'],true)['primary']==='task-research:950030',
    'the next lease binds the older surviving grant even as new approvals arrive');
echo "AGENT_RESEARCH_ROTATION_V5=PASS\n";
