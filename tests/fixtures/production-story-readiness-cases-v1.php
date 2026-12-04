<?php
declare(strict_types=1);

$readinessStory=bin2hex(random_bytes(16));
$call(1,'story_create',['id'=>$readinessStory,'title'=>'Permit interview','note'=>'','shared'=>true,'folder_id'=>null]);
$readinessEmail=$attach($input($reader('readiness-source'),['story_id'=>$readinessStory,'shared'=>true]));
$makeStoryTask=static fn(string $email,string $title,string $due='')=>$call(1,'task_create_from_email',$newTask([
    'email_id'=>$email,'title'=>$title,'due_local'=>$due,'reminder_local'=>'',
]))['id'];
$storyNode=static fn(int $actor=1)=>$call($actor,'node_read',['id'=>$readinessStory])['node'];
$readiness=static fn(int $actor=1)=>$storyNode($actor)['readiness'];
$storyReview=static fn(array $view,array $fields=[])=>[
    'id'=>$view['id'],'expected_revision'=>$view['revision'],'review_token'=>$view['readiness']['review_token'],
]+$fields;
$storyTaskProgress=static fn(string $id,string $progress)=>$call(2,'task_progress',[
    'id'=>$id,'expected_revision'=>$taskView(2,$id)['revision'],'progress'=>$progress,'note'=>'Permit details for the owner.',
]);
$storyTaskComplete=static fn(string $id,bool $complete)=>$call(2,'task_status',[
    'id'=>$id,'expected_revision'=>$taskView(2,$id)['revision'],'completed'=>$complete,
]);
$rightNow=intdiv(time(),60)*60;
$deadline=$rightNow+7200;
$noProvider=$GLOBALS['email_http_calls'];
$late=$makeStoryTask($readinessEmail['id'],'Find signed permit',gmdate('Y-m-d\TH:i',$rightNow-600));
$upcoming=$makeStoryTask($readinessEmail['id'],'Confirm interview host',gmdate('Y-m-d\TH:i',$deadline));
$unscheduled=$makeStoryTask($readinessEmail['id'],'Check location access');
$done=$makeStoryTask($readinessEmail['id'],'Book the room',gmdate('Y-m-d\TH:i',$rightNow+1200));
$storyTaskComplete($done,true);
$rollup=$readiness();
yes($rollup['state']==='not_reviewed'&&$rollup['open_count']===3&&$rollup['overdue_count']===1&&
    $rollup['blocked_count']===0&&$rollup['next_due_epoch']===$deadline&&
    array_column($rollup['tasks'],'id')===[$late,$upcoming,$unscheduled,$done],
    'story readiness counts only linked tasks and selects the next upcoming deadline among open work');
$storyCards=array_column($call(1,'read')['nodes'],null,'id');
yes($storyCards[$readinessStory]['readiness']===array_diff_key($rollup,['tasks'=>true,'review_token'=>true]),
    'the desk card uses the same task rollup without exposing review inputs');
yes(!isset($readiness(2)['review_token']),'members can see readiness and exact task links without owner controls');
no(fn()=>$call(2,'story_mark_ready',$storyReview($storyNode())),403,'only the production owner can mark a story ready');

$stale=$storyReview($storyNode());
$storyTaskProgress($late,'blocked');
$blocked=$readiness();
yes($blocked['blocked_count']===1&&$blocked['overdue_count']===1&&$blocked['tasks'][0]['progress']==='blocked'
    &&$blocked['tasks'][0]['overdue'],'a single task can be both blocked and overdue');
no(fn()=>$call(1,'story_mark_ready',$stale),409,'a review cannot confirm work that changed while the story was open');

$storyTaskProgress($late,'in_progress');
$mark=$storyReview($storyNode(),['operation_id'=>bin2hex(random_bytes(16))]);
$call(1,'story_mark_ready',$mark);
$replay=$call(1,'story_mark_ready',$mark);
$markCount=static fn()=>(int)vp3_desk_q_v1($pdo,"SELECT COUNT(*) FROM vp3_desk_activity_v1 WHERE target_id=? AND label='story_marked_ready'",[$readinessStory])->fetchColumn();
yes($replay['replayed']&&$markCount()===1&&$readiness(2)['state']==='ready','the owner’s Ready review is durable for the team and retries create one decision');

$storyTaskComplete($done,false);
$storyTaskComplete($done,true);
yes($readiness()['state']==='needs_review'&&$readiness()['open_count']===3,
    'reopening linked work flags the story until the owner reviews it again even if the task closes first');
$call(1,'story_mark_ready',$storyReview($storyNode()));
$storyTaskProgress($late,'blocked');
$storyTaskProgress($late,'in_progress');
yes($readiness()['state']==='needs_review'&&$readiness()['blocked_count']===0,'resolving a blocker keeps the story review flag');
$call(1,'story_mark_ready',$storyReview($storyNode()));
$setProgress(3,'blocked','A blocker on the other story.');
yes($readiness()['state']==='ready','work on one story never invalidates a different story’s review');

$privateStory=bin2hex(random_bytes(16));
$call(1,'story_create',['id'=>$privateStory,'title'=>'Private planning story','note'=>'','shared'=>false,'folder_id'=>null]);
$privateSource=$attach($input($reader('readiness-private'),['story_id'=>$privateStory,'shared'=>true]));
$privateTask=$makeStoryTask($privateSource['id'],'Private story follow-up');
$privateView=static fn()=>$call(1,'node_read',['id'=>$privateStory])['node'];
$call(1,'story_mark_ready',$storyReview($privateView()));
$storyTaskProgress($privateTask,'blocked');
$memberDesk=$call(2,'read');
$memberCards=array_column($memberDesk['nodes'],null,'id');
yes($privateView()['readiness']['state']==='needs_review'&&!isset($memberCards[$privateStory]['readiness'])&&
    !array_filter($memberDesk['activity'],static fn($event)=>$event['target_id']===$privateStory&&str_starts_with($event['label'],'story_')),
    'a blocker flags a private story for its owner without revealing its readiness or review activity to the assignee');
no(fn()=>$call(2,'node_read',['id'=>$privateStory]),404,'a known private story cannot expose readiness through an exact read');
yes(!str_contains(json_encode($readiness()),'Permit details for the owner.'),'story rollups never expose private task notes or replies');

$revision=(int)vp3_desk_q_v1($pdo,'SELECT revision FROM vp3_productions_v1 WHERE id=?',[$pid])->fetchColumn();
$beforeArchive=$storyReview($storyNode());
vp3_production_owner_v1($pdo,1,'production_archive',['id'=>$pid,'operation_id'=>bin2hex(random_bytes(16)),'expected_revision'=>$revision],$authority);
yes($readiness()['state']==='ready'&&!isset($readiness()['review_token']),'archiving keeps story readiness readable with edits closed');
no(fn()=>$call(1,'story_mark_ready',$beforeArchive),409,'archived productions reject readiness changes');
yes($GLOBALS['email_http_calls']===$noProvider+1,'story readiness performs no provider work beyond the explicit fixture email attachment');
