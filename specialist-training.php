<?php
declare(strict_types=1);
require __DIR__.'/includes/bootstrap.php';
if(($_GET['lesson']??'')==='shared-shopping'){
    header('Cache-Control: private, no-store');
    header('Referrer-Policy: same-origin');
    if(($_SERVER['REQUEST_METHOD']??'GET')!=='GET'){http_response_code(405);exit;}
    $user=current_user();
    if(!$user||function_exists('vp3_participant_scope_v1')&&vp3_participant_scope_v1()!==null){http_response_code(403);exit('Sign in to your private Tasks & Lists workspace.');}
    $agent=filter_var($_GET['agent']??0,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
    if($agent===false){http_response_code(422);exit('Choose a valid agent.');}
    ?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Tasks &amp; Lists · Specialist Training</title>
    <link rel="stylesheet" href="<?=e(url('/specialist-training.css'))?>"><link rel="stylesheet" href="<?=e(url('/task-workspace-v1.css'))?>">
    </head><body><main><header><div>Tasks &amp; Lists</div><h1>Specialist Training</h1></header>
    <section id="shopping-practice" data-list="<?=(int)filter_var($_GET['list']??0,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]])?>" data-owner="<?=(int)$user['id']?>" data-agent="<?=$agent?>" data-endpoint="<?=e(url('/api/agent-task-controls-v1.php'))?>" data-csrf="<?=e(csrf_token())?>"></section></main>
    <script defer src="<?=e(url('/specialist-training.js').'?v='.filemtime(__DIR__.'/specialist-training.js'))?>"></script>
    <script defer src="<?=e(url('/task-workspace-v1.js').'?v='.filemtime(__DIR__.'/task-workspace-v1.js'))?>"></script>
    </body></html><?php return;
}

require_once __DIR__.'/includes/phone-workspace-v1.php';
require_once __DIR__.'/includes/specialist-training-v1.php';
header('Cache-Control: private, no-store');
header('Referrer-Policy: same-origin');
$user=current_user();$pdo=db();$error='';$run=null;$line=null;$history=[];$state=[];$best=0;$ready=false;$report='';
$method=$_SERVER['REQUEST_METHOD']??'GET';
try{
    if(!$user||!$pdo instanceof PDO)throw new RuntimeException('Sign in to open Specialist Training.',403);
    vp3_phone_voicemail_require_private_v1();
    $scope=vp3_phone_workspace_scope_v1($pdo,$user,[]);
    $lines=vp3_phone_workspace_numbers_v1($pdo,$scope);
    $line=vp3_phone_workspace_number_v1($pdo,$scope,vp3_phone_workspace_id_v1($_GET['number_id']??($lines[0]['id']??null)));
    if(!table_exists('specialist_training_runs_v1'))throw new RuntimeException('Specialist Training needs the Cloud database upgrade. Run upgrade.php to enable it.',503);
    $base=url('/specialist-training.php').'?number_id='.$line['id'];
    $id=$_GET['run']??'';
    if(!is_string($id))throw new RuntimeException('Invalid training attempt.',422);
    if($method==='POST'){
        if(!verify_csrf())throw new RuntimeException('Refresh Specialist Training before saving.',403);
        if(($_POST['run_id']??null)!==$id&&($_POST['action']??'')!=='start')throw new RuntimeException('Training attempt changed.',409);
        try{
            $saved=vp3_training_change_v1($pdo,$user,array_replace($_POST,['number_id'=>$line['id']]),$_SERVER['HTTP_USER_AGENT']??'');
            header('Location: '.$base.'&run='.$saved,true,303);exit;
        }catch(RuntimeException $ex){
            if(!in_array($ex->getCode(),[409,422],true))throw $ex;
            http_response_code($ex->getCode());$error=$ex->getMessage();
        }
    }elseif($method!=='GET')throw new RuntimeException('Method unavailable.',405);
    if($id!=='')$run=vp3_training_run_v1($pdo,$scope,$line,$id);
    $history=vp3_training_history_v1($pdo,$scope,$line);
    $q=$pdo->prepare("SELECT MAX(stage) FROM specialist_training_runs_v1 WHERE owner_user_id=? AND lesson=? AND mode='learn'");
    $q->execute([$scope['owner_user_id'],VP3_TRAINING_INCOMING_V1]);$best=(int)$q->fetchColumn();
    if($run){
        $state=vp3_phone_workspace_state_v1($pdo,$user,[]);$stage=(int)$run['stage'];$results=vp3_training_results_v1($run);
        $first=array_search('Needs attention',$results,true);if($first===false)$first=array_search('Unconfirmed',$results,true);
        $report="Specialist Training · Operator\n".($run['mode']==='learn'?'Learn incoming calls':'Test my setup').' · Line ending '.substr($line['phone_e164'],-4).' · Started in '.$run['browser']."\nStarted ".gmdate('Y-m-d H:i:s \U\T\C',(int)$run['started_epoch'])."\nUpdated ".gmdate('Y-m-d H:i:s \U\T\C',(int)$run['updated_epoch'])."\n";
        foreach($results as $label=>$status)$report.=$label.' — '.$status."\n";
        foreach(['voice_on'=>'First call checked','voice_off'=>'Second call checked'] as $key=>$label)if(isset($run['evidence'][$key]['at']))$report.=$label.' '.gmdate('Y-m-d H:i:s \U\T\C',$run['evidence'][$key]['at'])."\n";
        $report.=$first===false?'All checks passed.':'First item to review — '.$first;
    }
    $ready=true;
}catch(Throwable $ex){
    $code=(int)$ex->getCode();http_response_code(in_array($code,[401,403,404,405,409,422,503],true)?$code:503);
    $error=$ex instanceof RuntimeException&&in_array($code,[401,403,404,405,409,422,503],true)?$ex->getMessage():'Specialist Training could not load. Refresh to retry.';
}
function training_fields(array $run,string $action): void{
    echo csrf_field(),'<input type="hidden" name="action" value="',e($action),'"><input type="hidden" name="run_id" value="',e($run['run_id']),'"><input type="hidden" name="revision" value="',(int)$run['revision'],'">';
}
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Operator · Specialist Training</title>
<link rel="stylesheet" href="<?=e(url('/specialist-training.css'))?>"></head><body><main>
<nav><a href="<?=e(url('/specialist-training-dashboard.php'))?>">All Specialist Training</a></nav>
<header><div>Operator</div><h1>Specialist Training</h1></header>
<?php if($user):?><p><a href="<?=e(url('/specialist-training.php').'?lesson=shared-shopping'.($line?'&agent='.(int)$line['agent_id']:''))?>">Tasks &amp; Lists · Practice a shared shopping trip</a></p><?php endif;?>
<?php if($error!==''):?><p role="alert"><?=e($error)?></p><?php endif;?>
<?php if($ready):?>
<p>Assigned number <strong><?=e($line['phone_e164'])?></strong></p>
<?php if(!$run):?>
<section><h2>Incoming calls</h2>
<p>Learn to find a call in Agent Chat, check its announcement, open voicemail and review the callback line. You’ll need another phone for two incoming calls.</p>
<p><strong>Your lesson progress</strong> · <?=$best?> of 4 checkpoints</p>
<form method="post" action="<?=e($base)?>"><?=csrf_field()?><input type="hidden" name="action" value="start"><input type="hidden" name="run_id" value="<?=e(bin2hex(random_bytes(16)))?>">
<button name="mode" value="learn">Learn incoming calls</button> <button name="mode" value="test">Test my setup</button></form></section>
<?php if($history):?><section><h2>Recent attempts on this number</h2><ul><?php foreach($history as $row):?><li><a href="<?=e($base.'&run='.$row['run_id'])?>"><?=e($row['mode']==='learn'?'Lesson':'Setup test')?> · <?=e(gmdate('M j, H:i \U\T\C',(int)$row['started_epoch']))?></a> · <?=e($row['browser'])?> · <?=((int)$row['stage']===5?'Finished with current results':(int)$row['stage'].'/4')?></li><?php endforeach;?></ul></section><?php endif;?>
<?php else: $learn=$run['mode']==='learn';$here=$base.'&run='.$run['run_id']; ?>
<p><a href="<?=e($base)?>">All attempts</a></p><section><h2><?=e($learn?'Learn incoming calls':'Test my setup')?></h2>
<p><?=($stage===5?'Finished with current results':$stage.' of 4 checkpoints')?> · Started in <?=e($run['browser'])?> · <?=e(gmdate('M j, H:i \U\T\C',(int)$run['started_epoch']))?></p>
<?php if($stage<2): $on=$stage===0;$candidates=vp3_training_candidates_v1($state,$run);?>
<h3><?=e($on?'Receive a call with Agent Voice on':'Receive a second call with Agent Voice off')?></h3>
<p><?=e($on?'Turn on Agent Voice in your Agent Chat and keep that tab in front. Call your assigned number from another phone.':'Turn off Agent Voice in Agent Chat and keep that tab in front. Call again from another phone and leave a short voicemail.')?></p>
<?php if($learn):?><p><?=e($on?'Find the incoming card in Agent Chat. The playback receipt tells you what the browser did. Your answer records what you actually heard.':'Look for a new incoming card even with Agent Voice off. Listen for the agent announcement separately from the phone ringing.')?></p><?php endif;?>
<p>Return here after the call. <a href="<?=e($here)?>">Refresh calls and receipts</a></p>
<?php if($candidates):?><form method="post"><?=training_fields($run,$on?'voice_on':'voice_off')?>
<label>Your test call<select required name="call_id"><option value="">Select the call you made</option><?php foreach($candidates as $c):?><option value="<?=e($c['public_id'])?>"><?=e($c['created_at'].' · caller ending '.substr($c['peer_e164'],-4))?></option><?php endforeach;?></select></label>
<label>Did you hear the agent announce this call?<select required name="heard"><option value="">Choose an answer</option><option value="yes">Yes</option><option value="no">No</option><option value="unsure">Unsure</option></select></label>
<button>Check this call</button></form>
<?php foreach($candidates as $call): $chat=$state['delivery_timelines'][$call['public_id']]['chat']??null;if(!$chat)continue;?>
<p><a target="_blank" rel="noopener" href="<?=e(url('/chat.php').'?'.http_build_query(['agent'=>$chat['agent_id']?:'system','conversation_id'=>$chat['conversation_id'],'message_id'=>$chat['message_id']]))?>">Open call card · <?=e($call['created_at'])?></a></p>
<?php endforeach;?><?php else:?><p>No new incoming call on this line yet.</p><?php endif;?>
<?php elseif($stage===2): $rec=$run['evidence']['voice_off'];$vmId=$state['delivery_timelines'][$rec['call']]['voicemail_id']??null;$vm=array_column($state['voicemails'],null,'id')[$vmId??'']??null;?>
<h3>Open the matching voicemail</h3><?php if($vm&&$vm['id']===$rec['voicemail']&&($vm['state']??'')==='ready'&&!empty($vm['audio_url'])):?>
<p>Voicemail from caller ending <?=e(substr($vm['peer_e164'],-4))?> · <?=e($vm['created_at'])?></p>
<?php if(!empty($vm['audio_url'])):?><audio controls preload="none" src="<?=e($vm['audio_url'])?>"></audio><?php endif;?>
<form method="post"><?=training_fields($run,'review')?><label><input required type="checkbox" name="opened" value="yes"> I opened this voicemail.</label><button>Review callback</button></form>
<?php else:?><p>The matching voicemail is still processing or unavailable. <a href="<?=e($here)?>">Refresh</a> or start another attempt.</p><?php endif;?>
<?php elseif($stage===3):?><h3>Review the original callback line</h3>
<p>The incoming call reached <strong><?=e($line['phone_e164'])?></strong>. Operator uses that assigned line for the callback. This practice review ends before dialing.</p>
<form method="post"><?=training_fields($run,'finish')?><label>Enter the last four digits of the line you would call from<input required name="line_answer" inputmode="numeric" pattern="[0-9]{4}" maxlength="4" autocomplete="off"></label><button>Finish review</button></form>
<?php else:?><h3><?=e($learn?'Lesson completed':($first===false?'Setup test passed':'Setup test finished'))?></h3><?php endif;?>
<?php if(!$learn&&$stage<4):?>
<?php if($stage===0&&isset($run['evidence']['voice_on'])):?><form method="post"><?=training_fields($run,'continue_test')?><button>Keep first result and test voicemail</button></form><?php endif;?>
<form method="post"><?=training_fields($run,'end_test')?><button>Finish with current results</button></form><?php endif;?></section>
<section><h2>Test report</h2><textarea id="report" readonly aria-label="Masked test report" rows="13"><?=e($report)?></textarea>
<button id="copy-report" type="button">Copy test report</button> <span id="copy-status" role="status"></span></section>
<script src="<?=e(url('/specialist-training.js'))?>" defer></script>
<?php endif;endif;?></main></body></html>
