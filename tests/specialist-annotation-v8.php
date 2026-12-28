<?php
declare(strict_types=1);

// Saved browser annotation in a disposable owner account, with other specialists
// competing for work. The only model reply is local and tries to add a question.
if(PHP_SAPI!=='cli'||function_exists('db')||!in_array($argv[1]??'', ['--report','--withdraw'],true))exit(64);
$withdraw=$argv[1]==='--withdraw';
function get_tracks(...$args):array{return [];}
require __DIR__.'/fixtures/autonomous-owner-v7.php';
require_once dirname(__DIR__).'/includes/agent-coordination-schedule-v1.php';
$rules=vp3_coordination_rules_v1($pdo,$one,17);
$scans=$withdraw?['watch','report','report','watch']:['watch','report','report'];
foreach($scans as $idx=>$setting){
    if($rules['rules']['annotation']['saved_finding']!==$setting){
        $rules=vp3_coordination_rule_settings_v1($pdo,$one,17,170,$rules['revision'],['annotation'=>['saved_finding'=>$setting]]);
    }
    $pdo->beginTransaction();
    $matches=$discovery=$decisions=[];$next=0;
    vp3_coordination_admit_v1($pdo,$one,$binding,true,false,$discovery,0,$next,$matches,true,$decisions);
    $pdo->commit();
    $found=$discovery['annotation']??[];
    $count=(int)($setting==='report');
    $detail=array_filter($matches,static fn($m)=>($m['specialist']??'')==='annotation');
    scope_check(($found['found']??null)===1&&$found['chat_matches']===$count&&count($detail)===$count
        &&$found['queued']===(int)($idx===1),"Annotation scan $idx ($setting) has $count Chat match and no extra job");
    if($setting==='report')scope_check(vp3_coordination_pending_v1($pdo,$one,$binding,false,true,'annotation'),
        'The short worker finds the same pending Report as the scan');
}
$rows=array_values(array_filter(scope_runs(1,17,'initiative.prepare'),static fn($r)=>
    (json_decode($r['goal'],true)['coordination_route']['specialist']??null)==='annotation'));
scope_check(count($rows)===1&&!scope_messages(),'One assignment and no message before execution');
$goal=json_decode($rows[0]['goal'],true,64,JSON_THROW_ON_ERROR);
$calls=0;
$model=static function()use(&$calls,$goal):string{
    ++$calls;
    return json_encode(['title'=>'Review saved note','summary'=>'The clause may affect the planned date.',
        'next_step'=>'Verify the original passage.','question'=>'Should I change it?',
        'state'=>'needs_owner','refs'=>[$goal['primary']]],JSON_THROW_ON_ERROR);
};
$res=vp3_initiative_execute_v1($pdo,$one,scope_claim($one,(int)$rows[0]['id']),$model);
vp3_initiative_deliver_pending_v1($pdo,$one,17);
$messages=scope_messages();
if($withdraw){
    scope_check(!$res['ok']&&!$calls&&!$messages,'Switching to Watch after admission prevents both inference and delivery');
}else{
    scope_check($res['ok']&&$calls===1&&count($messages)===1&&(int)$messages[0]['conversation_id']===170
        &&str_contains($messages[0]['message'],'Verify the original passage.')
        &&!str_contains($messages[0]['message'],'Should I change it?'),
        'Only the report reaches the bound Chat and delivery replay does not post again');
}
echo 'SPECIALIST_ANNOTATION_V8=PASS '.$argv[1]."\n";
