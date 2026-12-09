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
    if(!$user)throw new RuntimeException('Private report unavailable.',403);
    $integer=static fn(string $key)=>filter_var($_GET[$key]??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
    $agent=$integer('agent_id');
    $cid=$integer('conversation_id');
    if($agent===false||$cid===false||!is_string($_GET['specialist']??null))throw new RuntimeException('Invalid report.',422);
    if($method==='POST'&&!verify_csrf())throw new RuntimeException('Session changed.',403);
    $csrf=csrf_token();
    if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
    $report=vp3_finding_report_v1(db(),$user,$agent,$cid,$_GET['specialist']);
    $family=$_GET['specialist'];
    $query=http_build_query(['agent_id'=>$agent,'conversation_id'=>$cid,'specialist'=>$family]);
    $controls=schema_metadata_table_exists(db(),'vp3_finding_deferrals_v1');
    if($method==='POST'){
        if(!$controls)throw new RuntimeException('Upgrade required.',503);
        $selected=array_column($report['rows'],null,'token')[$_POST['finding']??'']??null;
        $duration=$_POST['duration']??'';
        if(!$selected||!in_array($duration,['resume','0','86400','259200'],true))throw new RuntimeException('Finding changed.',409);
        $args=[$user['id'],$agent,$cid,$report['binding']['revision'],$selected['source_hash']];
        db()->beginTransaction();
        if($duration==='resume'){
            db()->prepare('DELETE FROM vp3_finding_deferrals_v1 WHERE owner_id=? AND agent_id=? AND chat_id=? AND policy_revision=? AND source_hash=? AND revision=?')
                ->execute([...$args,$selected['revision']]);
            require_once __DIR__.'/includes/agent-coordination-source-change-v1.php';
            vp3_coordination_source_changed_v1(db(),(int)$user['id'],$agent);
        }else{
            $end=(int)$duration>0?time()+(int)$duration:0;
            $upsert=db()->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' ON DUPLICATE KEY UPDATE revision=VALUES(revision),until_epoch=VALUES(until_epoch)'
                :' ON CONFLICT(owner_id,agent_id,chat_id,policy_revision,source_hash) DO UPDATE SET revision=excluded.revision,until_epoch=excluded.until_epoch';
            db()->prepare('INSERT INTO vp3_finding_deferrals_v1(owner_id,agent_id,chat_id,policy_revision,source_hash,revision,until_epoch) VALUES(?,?,?,?,?,?,?)'.$upsert)
                ->execute([...$args,$selected['revision'],$end]);
            if($end)vp3_specialist_event_record_v1(db(),(int)$user['id'],$family,'finding_due',$selected['token'].'/'.$end,
                $selected['token'].':'.$end,['agent'=>$agent,'chat'=>$cid,'revision'=>$report['binding']['revision']],0,$end);
        }
        db()->commit();
        header('Location: '.url('/agent-finding-report.php').'?'.$query.'#finding-'.$selected['token'],true,303);exit;
    }
    if(($_GET['format']??'')==='trace'&&$family==='gmail'){
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Gmail finding trace · '.gmdate(DATE_ATOM)."\n";
        echo 'Server worker · '.($report['worker']['last_success_at']?:'No successful sweep recorded')."\n";
        echo 'Inbox check · '.($report['gmail']['last_checked_at']??'No check recorded')."\n";
        foreach($report['pending_trace'] as $row)echo 'Thread '.$row['id'].' · observed '.$row['observed'].' · '
            .($row['failures']?'analysis retry':'awaiting analysis')."\n";
        foreach(array_slice($report['rows'],0,24) as $row){
            echo 'Finding '.substr($row['token'],0,12).' · '.$row['outcome'].' '.$row['delivery']."\n";
            foreach($row['timeline'] as $stage=>$at)echo '  '.$stage.' · '.$at."\n";
        }
        exit;
    }
    $triggers=vp3_coordination_rule_definitions_v1()[$family]['triggers']??[];
    $preview=$_GET['trigger']??'';$proposed=$_GET['route']??'';
    $canPreview=is_string($preview)&&is_string($proposed)&&isset($triggers[$preview])
        &&in_array($proposed,$triggers[$preview]['actions']??array_keys(VP3_COORDINATION_RULE_ACTIONS_V1),true);
}catch(Throwable $error){
    http_response_code(in_array($error->getCode(),[403,409,422],true)?$error->getCode():503);
    exit('This private finding report is unavailable.');
}
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title><?=e($report['name'])?> findings · Top of Mind</title><link rel="stylesheet" href="<?=e(url('/specialist-training.css'))?>">
</head><body><main data-coverage="<?=e($report['coverage'])?>" data-visit="<?=e($report['visit'])?>"><header><div>Top of Mind</div><h1><?=e($report['name'])?> findings</h1></header>
<?php if($family==='gmail'):?><section><h2>Gmail delivery trace</h2>
<p>Server worker · <?=e($report['worker']['state'])?> · Last successful sweep <?=e($report['worker']['last_success_at']?:'not recorded')?></p>
<p>Inbox worker · <?=e($report['gmail']['state']??'unavailable')?> · Last inbox check <?=e($report['gmail']['last_checked_at']??'not recorded')?></p>
<?php foreach($report['pending_trace'] as $waiting):?><p>Thread <?=e($waiting['id'])?> · Observed <?=e($waiting['observed'])?> · <?=$waiting['failures']?'Analysis retry':'Awaiting analysis'?></p><?php endforeach;?>
<p>Expand a finding’s timeline for its receipt, analysis, routing and delivery times.</p></section><?php endif;?>
<?php if($triggers):?><details><summary>Preview a routing rule</summary><form method="get">
<?php foreach(['agent_id'=>$agent,'conversation_id'=>$cid,'specialist'=>$family] as $key=>$value):?><input type="hidden" name="<?=e($key)?>" value="<?=e((string)$value)?>"><?php endforeach;?>
<label>Finding type <select name="trigger"><?php foreach($triggers as $key=>$rule):?><option value="<?=e($key)?>" <?=$preview===$key?'selected':''?>><?=e($rule['label'])?></option><?php endforeach;?></select></label>
<label>Proposed action <select name="route"><?php foreach(VP3_COORDINATION_RULE_ACTIONS_V1 as $key=>$label):?><option value="<?=e($key)?>" <?=$proposed===$key?'selected':''?>><?=e($label)?></option><?php endforeach;?></select></label><button>Preview</button></form></details>
<?php endif;if($canPreview): $matched=array_filter($report['rows'],static fn($row)=>$row['trigger']===$preview);?>
<p><b><?=count($matched)?> current findings match</b> · <?=e(VP3_COORDINATION_RULE_ACTIONS_V1[$proposed])?>. Delivery timing and phone preferences apply.</p>
<ul><?php foreach($matched as $match):?><li><a href="#finding-<?=e($match['token'])?>"><?=e($match['title'])?></a></li><?php endforeach;?></ul>
<?php elseif($preview!==''):?><p>This action is unavailable for the selected trigger.</p><?php endif;?>
<?php if($report['at']):?><p>Last completed scan <time><?=e($report['at'])?></time></p><?php endif;?>
<?php if($report['coverage']==='limited'):?><p>This report covers part of the available source history.</p><?php endif;?>
<?php if(!$report['rows']):?><p><?=in_array($report['coverage'],['ready','limited'],true)?'No current findings in this review.':'Source access or coverage is unavailable.'?></p><?php endif;?>
<p data-missing-finding hidden>This version is no longer in the current report.</p>
<?php foreach($report['rows'] as $row): $anchor='finding-'.$row['token']; ?>
<section id="<?=e($anchor)?>" data-result="<?=e(hash('sha256',implode('|',[$row['outcome'],$row['delivery'],$row['state'],$row['url']??''])))?>">
<h2><?=e($row['title'])?></h2><small data-changed hidden>New or changed since your last visit</small><p><?=e($row['summary'])?></p>
<?php if($row['action']):?><p><b>Routing rule</b> · <?=e($row['action'])?></p><?php endif;?>
<p><b>Agent action</b> · <?=e($row['outcome'])?> <?=e($row['delivery'])?></p>
<?php if($row['result']!==''&&$row['result']!==$row['summary']):?><p><b>Agent result</b> · <?=e($row['result'])?></p><?php endif;?>
<?php if($row['contributors']):?><p><b>Evidence from</b> · <?=e(implode(', ',$row['contributors']))?></p><?php endif;?>
<p><b>Finding status</b> · <?=e(str_replace('_',' ',$row['state']))?></p>
<?php if($row['next']):?><p><b>Suggested next step</b> · <?=e($row['next'])?></p><?php endif;?>
<?php if($row['question']):?><p><b>Source question</b> · <?=e($row['question'])?></p><?php endif;?>
<?php if($row['timeline']):?><details><summary>Finding timeline</summary><dl><?php foreach($row['timeline'] as $stage=>$at):?><dt><?=e($stage)?></dt><dd><?=e($at)?></dd><?php endforeach;?></dl></details><?php endif;?>
<?php if($controls):?><form method="post"><input type="hidden" name="csrf_token" value="<?=e($csrf)?>"><input type="hidden" name="finding" value="<?=e($row['token'])?>">
<?php if($row['held']):?><p>Deferred until the finding changes<?=empty($row['held']['until_epoch'])?'':' or '.e(gmdate(DATE_ATOM,$row['held']['until_epoch']))?>.</p><button name="duration" value="resume">Resume now</button>
<?php else:?><label>Bring this back <select name="duration"><option value="0">When the finding changes</option><option value="86400">When it changes or in one day</option><option value="259200">When it changes or in three days</option></select></label><button>Defer this finding</button><?php endif;?></form><?php endif;?>
<?php if($row['url']):?><a href="<?=e($row['url'])?>">Open exact Chat post</a> · <?php endif;?><a href="#<?=e($anchor)?>">Link to this finding</a></section>
<?php endforeach;?></main><script src="<?=e(url('/agent-finding-report-v1.js'))?>" defer></script></body></html>
