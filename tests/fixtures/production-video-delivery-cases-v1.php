<?php
declare(strict_types=1);

// Continue the native renderer journey with the two real MP4s already exported above.
require_once dirname(__DIR__,2).'/includes/production-desk-v1.php';
$productionStart=$video_export_cases;
vp3_production_schema_v1($pdo,$engine);
vp3_production_schema_v1($pdo,$engine);
$pdo->exec("INSERT INTO users VALUES (3,'Viewer',1),(4,'Nonmember',1)");
$production=str_repeat('a',32);$viewerProduction=str_repeat('b',32);$ownProduction=str_repeat('c',32);
foreach ([[$production,2,'Interview team'],[$viewerProduction,2,'Read-only team'],[$ownProduction,1,'Personal production']] as [$pid,$uid,$title]) {
    vp3_desk_q_v1($pdo,"INSERT INTO vp3_productions_v1 VALUES(?,?,?,'',NULL,'active',1,1,1)",[$pid,$uid,$title]);
}
vp3_desk_q_v1($pdo,"INSERT INTO vp3_production_members_v1 VALUES (?,1,'contributor',1,1),(?,3,'viewer',1,1),(?,1,'viewer',1,1)",
    [$production,$production,$viewerProduction]);
$callProduction=static fn(int $actor,string $action,array $input=[])=>vp3_desk_call_v1($pdo,$actor,$action,$input+['production_id'=>$production]
    +(in_array($action,['read','node_read','video_destinations'],true)?[]:['operation_id'=>bin2hex(random_bytes(16))]),static fn()=>true);
$story=str_repeat('d',32);$hiddenStory=str_repeat('e',32);
foreach ([[$story,true],[$hiddenStory,false]] as [$id,$shared]) {
    $callProduction(2,'story_create',['id'=>$id,'title'=>$shared?'Interview story':'Private story','note'=>'','shared'=>$shared,'folder_id'=>null]);
}
$first=['export_id'=>$job['id'],'asset_id'=>$job['asset']['id'],'message_id'=>$notices[0]['message_id']];
$secondAsset=vp3_video_export_list_v1($pdo,$owner,$project)['exports'];
$secondAsset=array_values(array_filter($secondAsset,static fn($x)=>$x['id']===$laterJob['id']))[0]['asset']['id'];
$second=['export_id'=>$laterJob['id'],'asset_id'=>$secondAsset,'message_id'=>$recovered['message_id']];
$dest=vp3_desk_call_v1($pdo,1,'video_destinations',$first,static fn()=>true);
video_export_check(vp3_desk_video_ready_v1($pdo)&&array_column($dest['productions'],'id')===[$production,$ownProduction],
    'export destinations include active writable memberships and owned productions only');
$stories=$callProduction(1,'video_destinations',$first)['stories'];
video_export_check(array_column($stories,'id')===[$story],'the story picker exposes only currently visible native stories to contributors');
video_export_reject(fn()=>$callProduction(2,'video_attach',$first+['shared'=>true,'story_id'=>$story]),404,'another account cannot attach an owner’s private export receipt');
video_export_reject(fn()=>$callProduction(1,'video_attach',array_replace($first,['asset_id'=>$clipIds[0]])+['shared'=>true,'story_id'=>$story]),404,
    'the delivery receipt cannot be substituted with a different media asset');
video_export_reject(fn()=>$callProduction(1,'video_attach',$first+['shared'=>true,'story_id'=>$hiddenStory]),404,'a contributor cannot assign a video to a hidden story');
video_export_reject(fn()=>$callProduction(1,'video_attach',$first+['shared'=>true,'story_id'=>null,'production_id'=>$viewerProduction]),403,
    'a viewing-only role cannot submit a finished video');

$attach=$first+['shared'=>false,'story_id'=>$story,'operation_id'=>bin2hex(random_bytes(16))];
$draft=$callProduction(1,'video_attach',$attach);
$firstNode=$draft['id'];
$card=static fn(int $actor,string $nodeId)=>$callProduction($actor,'node_read',['id'=>$nodeId])['node'];
video_export_check($draft['version']===1&&!$draft['shared']&&$card(1,$firstNode)['video_delivery']['state']==='draft',
    'a private draft links the exact first export without submitting it for review');
video_export_reject(fn()=>$card(2,$firstNode),404,'the production owner cannot open another contributor’s private draft');
$restricted=array_values(array_filter($callProduction(3,'read')['nodes'],static fn($n)=>$n['id']===$firstNode))[0];
video_export_check($restricted['restricted']&&!isset($restricted['video_delivery'])&&$restricted['title']==='Private contribution',
    'private draft metadata and version history are withheld from team readers');
$repeat=$callProduction(1,'video_attach',$attach);
$fresh=$callProduction(1,'video_attach',$first+['shared'=>true,'story_id'=>$story]);
video_export_check($repeat['replayed']&&$repeat['id']===$firstNode&&$fresh['already_added']&&!$fresh['shared'],
    'lost responses and repeated attachment never duplicate media or silently share a draft');
$callProduction(1,'video_submit',['id'=>$firstNode,'expected_revision'=>$card(1,$firstNode)['revision']]);
$firstReview=$card(2,$firstNode);
video_export_check($firstReview['video_delivery']['state']==='pending'&&$firstReview['video_delivery']['can_review']
    &&$card(3,$firstNode)['source']['preview_url']===$firstReview['source']['preview_url']
    &&$card(3,$firstNode)['video_delivery']['editor_url']==='',
    'explicit sharing enables owner and viewer media preview while the editor stays private');
$review=static fn(array $node,string $decision,string $note='')=>['id'=>$node['id'],'expected_revision'=>$node['revision'],
    'review_token'=>$node['video_delivery']['review_token'],'decision'=>$decision,'note'=>$note];
video_export_reject(fn()=>$callProduction(1,'video_review',$review($firstReview,'approve')),403,'only the production owner can approve a contributor’s finished video');
$firstApproved=$callProduction(2,'video_review',$review($firstReview,'approve','Approved opening version'));
video_export_check($firstApproved['state']==='approved'&&$card(2,$firstNode)['video_delivery']['state']==='approved','the owner approves the exact shared rendered cut');

$nextInput=$second+['shared'=>true,'story_id'=>$story,'production_id'=>$production];
if ($mysql) {
    $competing=[];
    for ($i=0;$i<2;$i++) $competing[]=['root'=>STONEFELLOW_ROOT,'input'=>$nextInput+['operation_id'=>bin2hex(random_bytes(16))]];
    $attached=video_export_compete($dsn,'--attach-production',$competing);
    video_export_check($attached[0]['id']===$attached[1]['id']&&$attached[0]['already_added']!==$attached[1]['already_added'],
        'competing native MySQL contributors create exactly one version for the same export');
    $next=$attached[0];
} else $next=$callProduction(1,'video_attach',$nextInput);
$secondNode=$next['id'];$review2=$card(2,$secondNode);
video_export_check($next['version']===2&&$review2['video_delivery']['state']==='pending'
    &&$card(2,$firstNode)['video_delivery']['state']==='approved',
    'a newer rendered version waits for review while the original cut remains approved');
video_export_reject(fn()=>$callProduction(2,'video_review',$review($review2,'request_revisions')),422,'a revision request requires actionable instructions');
$callProduction(2,'video_review',$review($review2,'request_revisions','Shorten the opening shot.'));
$requested=$card(1,$secondNode);
video_export_check($requested['video_delivery']['state']==='changes_requested'
    &&$requested['video_delivery']['decisions'][0]['note']==='Shorten the opening shot.'
    &&str_contains($requested['video_delivery']['editor_url'],'project='.$project)
    &&$card(2,$firstNode)['video_delivery']['state']==='approved',
    'revision requests reach the contributor and preserve the existing approved cut');
video_export_reject(fn()=>$callProduction(2,'video_review',$review($review2,'approve')),409,'a stale review cannot replace a newer decision');
$review2=$card(2,$secondNode);
$oldBytes=hash_file('sha256',$file);
$callProduction(2,'video_review',$review($review2,'approve','Approved after review'));
$history=$card(3,$secondNode)['video_delivery'];
video_export_check(array_column($history['versions'],'state')===['approved','previously_approved']
    &&array_column($history['versions'],'version')===[2,1]&&count($history['decisions'])===2
    &&hash_file('sha256',$file)===$oldBytes,
    'approval replaces the current designation and retains both exact cuts and review notes');
video_export_check($card(2,$story)['video_story_id']===$story&&$history['story']['id']===$story,
    'native story identity and version history remain linked');
video_export_reject(fn()=>$card(4,$secondNode),404,'nonmembers cannot read finished video content or review history');
$pdo->exec('UPDATE chat_conversations SET is_shared=1 WHERE id=8');
video_export_reject(fn()=>vp3_desk_call_v1($pdo,1,'video_destinations',$second,static fn()=>true),403,'a revoked private Chat cannot initiate another delivery');
$pdo->exec('UPDATE chat_conversations SET is_shared=0 WHERE id=8');
$n=$card(1,$secondNode);
$callProduction(1,'node_edit',['id'=>$secondNode,'expected_revision'=>$n['revision'],'title'=>$n['title'],'note'=>$n['note'],'shared'=>false]);
video_export_reject(fn()=>$card(2,$secondNode),404,'withdrawing a video immediately hides its review and team preview');
video_export_check(count($card(2,$firstNode)['video_delivery']['versions'])===1,'version history excludes a withdrawn private version');
$callProduction(1,'video_submit',['id'=>$secondNode,'expected_revision'=>$card(1,$secondNode)['revision']]);
require __DIR__.'/production-video-revision-followthrough-cases-v1.php';
require __DIR__.'/production-video-review-inbox-cases-v1.php';
$callProduction(2,'member_remove',['user_id'=>1,'expected_revision'=>1]);
video_export_reject(fn()=>$card(1,$secondNode),404,'membership revocation removes the contributor’s production access');
video_export_reject(fn()=>$card(3,$firstNode),404,'membership revocation also withdraws the contributor’s earlier approved files');
echo 'PRODUCTION_VIDEO_DELIVERY_'.($mysql?'MYSQL_':'')."V1=PASS (".($video_export_cases-$productionStart-$revisionChecks-$reviewInboxChecks)." cases)\n";
video_export_check($revocationReceipt&&vp3_desk_video_revision_chat_result_v1($pdo,$owner,$revocationReceipt)['actions']===[]
    &&!$card(2,$revocationTask)['source']['task']['video_revision']['available']
    &&vp3_desk_task_reminders_v1($pdo,1,time()+2*86400,20)===0,
    'membership withdrawal removes revision actions and cancels reminder delivery');
echo 'PRODUCTION_VIDEO_REVISION_FOLLOWTHROUGH_'.($mysql?'MYSQL_':'')."V1=PASS (".($revisionChecks+1)." cases)\n";

video_export_check($reviewRevokeReceipt&&vp3_desk_video_review_chat_result_v1($pdo,$other,$reviewRevokeReceipt)['actions']===[]
    &&!$queueItem(2,$reviewRevoke)&&!in_array($reviewRevokeTask,array_column($queue(2,'mine'),'id'),true)
    &&(int)vp3_desk_q_v1($pdo,'SELECT reminder_epoch FROM vp3_desk_tasks_v1 WHERE node_id=?',[$reviewRevokeTask])->fetchColumn()===0,
    'membership removal withdraws owner review actions, queue rows and recurring reminders');
echo 'PRODUCTION_VIDEO_REVIEW_INBOX_'.($mysql?'MYSQL_':'')."V1=PASS (".($reviewInboxChecks+1)." cases)\n";
