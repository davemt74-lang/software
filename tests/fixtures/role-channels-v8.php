<?php
declare(strict_types=1);

// Continue from the exact 29 persisted review examples. Controlled proposals
// exercise the common writer, never a provider, device or external action.
if(PHP_SAPI!=='cli'||!isset($eligibleRun,$eligible,$pdo,$one,$binding,$mode))exit(64);
require_once dirname(__DIR__,2).'/includes/agent-owner-experience-v6.php';
require_once dirname(__DIR__,2).'/includes/cloud-alert-wake-v1.php';
$scope=vp3_role_scope_v3($one,$binding);
$restored=vp3_review_latest_v8($pdo,$one,$binding,$access,$rules['revision'],['run'=>$eligibleRun]);
scope_check(count($restored)===29&&!scope_messages(),'The assessment alone authorizes no alert');
$write=static fn(int $run,string $body)=>vp3_initiative_in_scope_v1($one,17,
    static function()use($pdo,$one,$run,$body):int{
        $pdo->beginTransaction();
        try{
            vp3_initiative_owner_lock_v1($pdo,$one);
            $mid=vp3_initiative_report_v1($pdo,$one,170,$body,[],$run);
            $pdo->commit();
            return $mid;
        }catch(Throwable $error){$pdo->rollBack();throw $error;}
    });
$messages=$bodies=$runs=[];
foreach($allIds as $role){
    $ref=$refs[$role];
    $fact=$restored[$role]['inspection'];
    $goal=['binding'=>$binding,'tool'=>'coordination.review','primary'=>$ref,'sources'=>[$ref=>$sources[$ref]['revision']],
        'coordination_id'=>hash('sha256',$ref),'coordination_work'=>['specialist'=>$role],'report'=>true,'focus'=>'Review the current observation'];
    if($fact['gap']!=='none'||vp3_initiative_goal_specialist_v1($goal)!==$role
        ||!vp3_initiative_enqueue_v1($pdo,$one,'initiative.prepare',$goal,hash('sha256',"channels/$role"),$run))
        throw new RuntimeException("Could not prepare $role");
    $claim=scope_claim($one,$run);
    $body="Review the ".$fact['fact']." observation from $role?";
    $mid=$write($run,$body);
    $result=['initiative_delivery'=>'delivered','initiative_message_id'=>$mid,'effect_state'=>'delivered'];
    $saved=agent_worker_cloud_result_v1910($pdo,$one,$claim,true,'Controlled channel check',$result);
    if(!$mid||empty($saved['receipt_id']))throw new RuntimeException("Missing $role receipt");
    $runs[$role]=$run;$bodies[$role]=$body;$messages[$role]=$mid;
}
scope_check(count(array_unique($messages))===29&&count(scope_messages())===29,'Each authorized result has one Chat message');
if($mode==='closed'){
    $pdo->prepare("INSERT INTO agent_activity_state VALUES(1,'chat','chat:170','paused',NOW(),NULL,?)")
        ->execute([json_encode(['visible'=>true,'conversation_id'=>170,'chat_focused'=>true,'chat_busy'=>false])]);
}
$read=static fn()=>vp3_owner_snapshot_v6($pdo,$one,$binding);
$view=$read();$items=array_column($view['items'],null,'role');
foreach($messages as $role=>$mid){
    $item=$items[$role]??[];
    $c=$item['channels']??[];
    if(($item['message']??null)!==$mid||!$item['verified']||$item['route']!=='posted'
        ||$c['chat']!=='posted'||$c['bell']!=='unconfirmed'||$c['voice']!=='unconfirmed'
        ||$c['main_push']!==[]||$c['phone_push']!==[]||$c['phone_reason']!=='not_configured'
        ||$c['main_reason']!=='not_configured'||$c['voice_reason']!=='no_verified_claim'||$c['bell_reason']!=='no_linked_bell')
        throw new RuntimeException("Invalid $role evidence ".json_encode($item));
    if($write($runs[$role],$bodies[$role])!==$mid)throw new RuntimeException("Duplicate $role");
}
$again=$read();
scope_check(count(scope_messages())===29&&array_column($again['items'],'message','role')===array_column($view['items'],'message','role'),
    'Replaying every writer restores the same post and never consumes another channel');
scope_check(!vp3_owner_channels_v6($pdo,[1,18,170,$scope[3]],$messages)
    &&!vp3_owner_channels_v6($pdo,[2,17,170,$scope[3]],$messages),'No receipt follows a switched agent or owner');
$pdo->beginTransaction();
try{
    $pdo->prepare("UPDATE agent_workflow_receipts SET result_json='{}' WHERE run_id=?")->execute([$runs['research']]);
    $broken=array_column($read()['items'],null,'role');
    scope_check(!$broken['research']['verified']&&$broken['research']['channels']['voice_reason']==='work_unverified'
        &&count(array_filter(array_column($broken,'verified')))===28,'One damaged result cannot verify voice or erase another role');
}finally{$pdo->rollBack();}
echo "ROLE_CHANNELS_V8=PASS mode=$mode roles=29 saved=29 verified=29 replayed=29 duplicates=0 unconfigured_phones=29\n";
