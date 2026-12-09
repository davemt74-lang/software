<?php
declare(strict_types=1);

require __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/agent-finding-report-v1.php';
header('Cache-Control: private, no-store');
header('Referrer-Policy: same-origin');
$method=$_SERVER['REQUEST_METHOD']??'GET';
if(!in_array($method,['GET','POST'],true)){header('Allow: GET, POST');http_response_code(405);exit;}
try{
    $user=current_user();
    if(!$user)throw new RuntimeException('Sign in.',403);
    $agent=filter_var($_GET['agent_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
    $cid=filter_var($_GET['conversation_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    if($agent===false||$cid===false)throw new RuntimeException('Choose a Chat.',422);
    $db=db();$owner=(int)$user['id'];
    $scope=vp3_private_owner_chat_scope_v1($db,$user,$agent,$cid,false,true);
    $policy=vp3_initiative_policy_v1($scope['user'],$agent);
    if(empty($policy['enabled'])||$policy['conversation_id']!==$cid)throw new RuntimeException('Enable Initiative in this Chat.',403);
    $query=http_build_query(['agent_id'=>$agent,'conversation_id'=>$cid]);
    $url=url('/specialist-engagements.php').'?'.$query;
    $ready=schema_metadata_table_exists($db,'vp3_specialist_events_v1');
    $csrf=csrf_token();
    if($method==='POST'){
        if(!verify_csrf()||($_POST['revision']??'')!==$policy['revision'])throw new RuntimeException('Refresh the report.',403);
        $id=$_POST['specialist']??'';$request=$_POST['request_id']??'';
        if(!$ready||!is_string($id)||!isset(vp3_specialist_catalog_v1()[$id])||!is_string($request)||!preg_match('/^[a-f0-9]{32}$/D',$request))throw new RuntimeException('Test unavailable.',422);
        vp3_specialist_runtime_assert_v1($db,$scope['user'],$id);
        vp3_specialist_event_record_v1($db,$owner,$id,'test','test',$request,['agent'=>$agent,'chat'=>$cid,'revision'=>$policy['revision']]);
        header('Location: '.$url.'#events',true,303);exit;
    }
    if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
    $snapshot=vp3_top_of_mind_v1($db,$user,$agent,$cid,true);
    $roster=array_column($snapshot['specialists'],null,'id');
    $catalog=vp3_specialist_catalog_v1();
    $history=[];$budgetAlerts=null;
    if($ready){
        $q=$db->prepare('SELECT e.*,m.id actual_message FROM vp3_specialist_events_v1 e LEFT JOIN chat_messages m ON m.id=e.message_id AND m.conversation_id=e.chat_id
            WHERE e.owner_id=? AND e.agent_id=? AND e.chat_id=? AND e.policy_revision=? ORDER BY e.id DESC LIMIT 100');
        $q->execute([$owner,$agent,$cid,$policy['revision']]);
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $event){
            $id=$event['specialist'];
            if(!isset($catalog[$id]))continue;
            try{
                vp3_specialist_runtime_assert_v1($db,$scope['user'],$id);
                $budget=null;
                if($event['kind']==='budget'){
                    require_once __DIR__.'/includes/ad-budget-alerts.php';
                    $budgetAlerts??=ad_budget_alerts($db,$scope['user'],$agent,$cid,time());
                    $budget=$budgetAlerts[$event['source_key']]??null;
                }
                $task=$event['kind']==='assignment'?vp3_specialist_event_task_v1($db,$event):null;
            }catch(RuntimeException $error){if(!in_array($error->getCode(),[403,404],true))throw $error;continue;}
            $label=match($event['kind']){
                'assignment'=>$task?'Assigned task · '.$task['title']:'Assignment no longer current',
                'finding_due'=>'Deferred finding due for review','voicemail'=>'Voicemail received','budget'=>$budget?$budget['product'].' · '.$budget['summary']:'Past advertising threshold','test'=>'Background delivery test',default=>'Specialist event',
            };
            $history[]=$event+['label'=>$label,'source_url'=>$task['url']??$budget['url']??''];
        }
    }
}catch(Throwable $error){
    http_response_code(in_array($error->getCode(),[403,404,422],true)?$error->getCode():503);
    exit('Open this report from a private Chat with Initiative enabled.');
}
$epoch=static fn($v)=>is_numeric($v)?(int)$v:(is_string($v)&&$v!==''?(vp3_top_of_mind_lease_time_v1($v)?:strtotime($v)?:0):0);
$time=static fn(int $v)=>$v>0?gmdate('M j, H:i:s \U\T\C',$v):'Not recorded';
$chatLink=static fn($mid)=>vp3_top_of_mind_media_href_v1($agent,$cid,(int)$mid);
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Specialist engagement report</title><link rel="stylesheet" href="<?=e(url('/specialist-training.css'))?>"></head>
<body><main data-catch-up="<?=e(hash('sha256',implode('|',[$owner,$agent,$cid,$policy['revision']])))?>" data-observed="<?=time()?>"><header><div>Top of Mind</div><h1>Specialist engagement report</h1></header>
<section><h2>Catch me up</h2><p data-visit-label>Recent activity in this Chat</p>
<h3>Decisions waiting on you</h3>
<?php $questions=[];foreach($roster as $row)foreach($row['open_engagements']??[] as $item){
    if(($item['conversation_id']??null)===$cid&&!empty($item['message_id']))$questions[$item['message_id']]=$item;
} if(!$questions):?><p>No verified open questions in this review.</p><?php endif;foreach($questions as $mid=>$item):?>
<p><a href="<?=e($chatLink($mid))?>"><?=e($item['question'])?></a></p><?php endforeach;?>
<h3>Completed and waiting</h3>
<?php foreach($snapshot['items'] as $item):?><p data-activity-time="<?=$epoch($item['updated_at']??null)?>"><?=e($item['objective'])?> · <?=e(str_replace('_',' ',$item['state']))?>
<?php if(!empty($item['result_url'])):?><a href="<?=e($item['result_url'])?>">View result</a><?php endif;?></p><?php endforeach;?>
<?php foreach($snapshot['gmail_inbox']['matters']['items']??[] as $matter):if(($matter['stage']??'')==='awaiting_reply'):?><p>Waiting for <?=e($matter['waiting_for']??'a reply')?> · <?=e($matter['subject']??'Gmail matter')?></p><?php endif;endforeach;?>
<button type="button" data-reviewed>Mark these updates reviewed</button> <button type="button" data-show-history>Show recent history</button></section>
<section id="events"><h2>Specialist events</h2><?php if(!$ready):?><p>Run Database Upgrade to enable event receipts and background delivery tests.</p><?php elseif(!$history):?><p>No recorded events in this Chat yet.</p><?php endif;?>
<?php foreach($history as $event): $seen=max((int)$event['created_epoch'],(int)$event['checked_epoch']);?>
<article data-activity-time="<?=$seen?>"><p><b><?=e($catalog[$event['specialist']]['label'])?></b> · <?=e($event['label'])?> · <?=e($event['state'])?></p>
<small>Received <?=e($time((int)$event['created_epoch']))?><?php if($event['checked_epoch']):?> · Checked <?=e($time((int)$event['checked_epoch']))?><?php endif;?><?php if($event['attempts']):?> · Attempts <?=(int)$event['attempts']?><?php endif;?></small>
<?php if($event['actual_message']):?><a href="<?=e($chatLink($event['actual_message']))?>">Open exact Chat post</a><?php endif;if($event['source_url']):?><a href="<?=e($event['source_url'])?>"><?= $event['kind']==='budget'?'Open advertising dashboard':'Open assigned task' ?></a><?php endif;?></article><?php endforeach;?></section>
<section><h2>Handoffs</h2><?php $handoffs=array_filter($snapshot['items'],static fn($item)=>isset($item['handoff']));if(!$handoffs):?><p>No verified handoffs in the current work window.</p><?php endif;foreach($handoffs as $item):$h=$item['handoff'];?>
<p><?=e(implode(' + ',$h['from']))?> → <?=e($h['to'])?> · <?=e($h['status'])?> · <?=e($item['objective'])?><?php if($h['status']==='Awaiting acceptance'&&$epoch($h['assigned_at'])<time()-300):?> · Unclaimed for over five minutes<?php endif;?>
<?php if(!empty($item['result_url'])):?><a href="<?=e($item['result_url'])?>">Open result</a><?php endif;?></p><?php endforeach;?></section>
<section><h2>Specialist health and tests</h2>
<?php foreach($catalog as $id=>$definition):if(!isset($roster[$id])){
    $access=vp3_specialist_runtime_access_v1($db,$scope['user'],$id);
    if(!$access['allowed']){?><p><?=e($definition['label'])?> · <?=e(str_replace('_',' ',$access['reason']))?></p><?php continue;}
    $row=['state'=>'idle','detail'=>'No current work projection.'];
}else $row=$roster[$id];$cycle=$row['work_cycle']??[];?>
<details><summary><?=e($definition['label'])?> · <?=e(str_replace('_',' ',$row['state']))?></summary>
<p><?=e($row['detail']??'')?> <?=e(match($cycle['outcome']??''){
    'on_request'=>'Runs when requested.','paused'=>'Automatic reviews are paused.','worker_not_observed'=>'Waiting for a worker check-in.',
    'no_work'=>'Checked and found no work to assign.','review_queued'=>'Waiting for its queued review.',
    'assigned'=>'Already has an assignment.','review_failed'=>'The last review failed.','review_interrupted'=>'The review lost its worker lease.',
    default=>isset($cycle['checked_epoch'])?'Last work check '.$time((int)$cycle['checked_epoch']).'.':'No completed review recorded.'})?></p>
<?php if(!empty($row['finding_scan']['url'])):?><a href="<?=e($row['finding_scan']['url'])?>"><?=$id==='gmail'?'Trace Gmail findings':'Open findings and rule preview'?></a><?php endif;?>
<?php if($ready):?><form method="post"><input type="hidden" name="specialist" value="<?=e($id)?>"><input type="hidden" name="request_id" value="<?=bin2hex(random_bytes(16))?>"><input type="hidden" name="revision" value="<?=e($policy['revision'])?>"><input type="hidden" name="csrf_token" value="<?=e($csrf)?>"><button>Test <?=e($definition['label'])?> delivery</button></form><?php endif;?></details><?php endforeach;?></section>
</main><script defer src="<?=e(url('/specialist-engagements-v1.js'))?>"></script></body></html>
