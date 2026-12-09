<?php
declare(strict_types=1);

require __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/agent-finding-report-v1.php';
header('Cache-Control: private, no-store');
header('Referrer-Policy: same-origin');
if(($_SERVER['REQUEST_METHOD']??'GET')!=='GET'){header('Allow: GET');http_response_code(405);exit;}
try{
    $user=current_user();
    if(!$user)throw new RuntimeException('Private report unavailable.',403);
    $integer=static fn(string $key)=>filter_var($_GET[$key]??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
    $agent=$integer('agent_id');
    $cid=$integer('conversation_id');
    if($agent===false||$cid===false||!is_string($_GET['specialist']??null))throw new RuntimeException('Invalid report.',422);
    if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
    $report=vp3_finding_report_v1(db(),$user,$agent,$cid,$_GET['specialist']);
}catch(Throwable $error){
    http_response_code(in_array($error->getCode(),[403,422],true)?$error->getCode():503);
    exit('This private finding report is unavailable.');
}
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title><?=e($report['name'])?> findings · Top of Mind</title><link rel="stylesheet" href="<?=e(url('/specialist-training.css'))?>">
</head><body><main data-coverage="<?=e($report['coverage'])?>" data-visit="<?=e($report['visit'])?>"><header><div>Top of Mind</div><h1><?=e($report['name'])?> findings</h1></header>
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
<?php if($row['url']):?><a href="<?=e($row['url'])?>">Open exact Chat post</a> · <?php endif;?><a href="#<?=e($anchor)?>">Link to this finding</a></section>
<?php endforeach;?></main><script src="<?=e(url('/agent-finding-report-v1.js'))?>" defer></script></body></html>
