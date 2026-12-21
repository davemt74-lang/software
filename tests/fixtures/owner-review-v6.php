<?php
declare(strict_types=1);
require_once dirname(__DIR__,2).'/includes/agent-owner-experience-v6.php';
require_once dirname(__DIR__,2).'/includes/agent-initiative-voice-v1.php';
require_once dirname(__DIR__,2).'/includes/main-feed-push-worker-v1.php';

$ownerScopeV6=vp3_role_scope_v3($owner,$binding);
$ownerReadV6=static fn($debug=false)=>vp3_initiative_in_scope_v1($owner,7,
    static fn()=>vp3_owner_snapshot_v6($pdo,$owner,$binding,$debug));
$ownerKeyV6=vp3_owner_event_id_v6($events()[0]);
$ownerRowV6=static fn()=>vp3_owner_lookup_v6($pdo,$ownerScopeV6,$ownerKeyV6);
$ownerWriteV6=static fn($action,$version,$values=[])=>vp3_initiative_in_scope_v1($owner,7,
    static fn()=>vp3_owner_change_v6($pdo,$owner,$values+['revision'=>$binding['revision'],'agent_id'=>7,
        'conversation_id'=>11,'action'=>$action,'decision_id'=>$ownerKeyV6,'version'=>$version]));
$ownerRejectV6=static function($write,string $label){
    try{$write();$rejected=false;}catch(RuntimeException $e){$rejected=in_array($e->getCode(),[403,409,422],true);}
    canvas_pipeline_check($rejected,$label);
};
$initialV6=$ownerReadV6(true);
canvas_pipeline_check($initialV6['state']==='ready'&&count($initialV6['roles'])===29
    &&$initialV6['items'][0]['outcome']==='unknown'&&!str_contains(json_encode($initialV6),'vendor'),
    '28 specialists and OB1 have private status with no assumed outcome or message body');
$versionV6=(int)$ownerRowV6()['version_no'];
$ownerRejectV6(static fn()=>$ownerWriteV6('decline',$versionV6,['revision'=>str_repeat('c',32)]),'old policy cannot change a current decision');
$ownerRejectV6(static fn()=>$ownerWriteV6('call',$versionV6),'an owner review cannot authorize a tool');
$ownerRejectV6(static fn()=>$ownerWriteV6('quiet_hours',0,['timezone'=>'UTC','start'=>'25:00','end'=>'09:00']),'invalid hours are rejected');
$hoursV6=['start'=>'22:00','end'=>'06:00','timezone'=>'America/Phoenix'];
$ownerWriteV6('quiet_hours',0,$hoursV6);
canvas_pipeline_check(vp3_owner_quiet_v6($pdo,$ownerScopeV6,strtotime('2026-12-21T05:00:00Z'))['active']
    &&!vp3_owner_quiet_v6($pdo,$ownerScopeV6,strtotime('2026-12-21T13:00:00Z'))['active'],'overnight Phoenix hours start and end at exact boundaries');
$ownerRejectV6(static fn()=>$ownerWriteV6('quiet_hours',0,$hoursV6),'stale tab cannot overwrite current quiet hours');
$ownerWriteV6('quiet_hours',1,['start'=>gmdate('H:i',time()-3600),'end'=>gmdate('H:i',time()+3600),'timezone'=>'UTC']);
$attemptsV6=$events()[0]['attempts'];
$holdV6=static function(string $label)use($events,$attemptsV6,$retry,$pdo){
    $retry();$stats=vp3_specialist_events_drain_v1($pdo,5);
    canvas_pipeline_check(array_sum($stats)===0&&$events()[0]['attempts']===$attemptsV6
        &&$events()[0]['state']==='pending'&&!(int)$events()[0]['message_id'],$label);
};
$holdV6('quiet hours do not post, duplicate or count as a failed delivery');
$ownerWriteV6('quiet_hours',2,['start'=>'00:00','end'=>'00:00','timezone'=>'UTC']);
foreach(['snooze','decline','dismiss','accept','priority_low','unhelpful'] as $choiceV6){
    $nextV6=$ownerWriteV6($choiceV6,$versionV6);
    $ownerRejectV6(static fn()=>$ownerWriteV6('restore',$versionV6),'stale feedback rejected for '.$choiceV6);
    $holdV6($choiceV6.' prevents an interruption and leaves the original intent intact');
    $versionV6=$ownerWriteV6('restore',$nextV6);
}
canvas_pipeline_check($ownerRowV6()['outcome']==='unknown'&&(int)$pdo->query('SELECT COUNT(*) FROM vp3_owner_feedback_v6')->fetchColumn()===12,
    'undo clears effects and retains an ordered correction history');
$ownerPostedV6=static function(array $post)use($pdo,$owner,$binding,$ownerReadV6,$ownerKeyV6,$ownerWriteV6,$versionV6){
    $mid=(int)$post['id'];
    $ctx=json_decode($post['context_json'],true);
    $review=$ownerReadV6();
    $item=$review['items'][0];
    canvas_pipeline_check($review['state']==='ready'&&$item['id']===$ownerKeyV6&&$ctx['owner_decision_id']===$ownerKeyV6
        &&$item['message']===$mid&&$item['channels']['chat']==='posted'&&!$item['channels']['main_push']
        &&!$item['channels']['phone_push']&&$item['channels']['voice']==='unconfirmed',
        'the exact Chat post is linked without inventing voice or either push receipt');
    $feed=['agent_id'=>7,'conversation_id'=>11];
    $caption=static fn()=>vp3_main_push_caption_v1($pdo,$owner,$feed,$post,time());
    $voice=static fn()=>vp3_initiative_voice_notice_record_v1($pdo,['scope'=>$feed+['user'=>$owner],'policy'=>$binding],$mid,$mid,true);
    canvas_pipeline_check(str_starts_with($voice()['text'],'Check whether')&&str_contains((string)$caption(),'schedule'),
        'verified Chat post is independently eligible for voice and a content-free push');
    $changed=$ownerWriteV6('dismiss',$versionV6);
    try{$voice();$stopped=false;}catch(Vp3InitiativeVoiceRefusalV1){$stopped=true;}
    canvas_pipeline_check($stopped&&$caption()===null&&$ownerReadV6()['items'][0]['message']===$mid,
        'dismissal after Chat stops unclaimed voice and push without removing the original post');
    $ownerWriteV6('restore',$changed);
};
$ownerWithdrawnV6=static function()use($ownerReadV6,$ownerKeyV6,$ownerWriteV6,$ownerRowV6,$ownerRejectV6){
    canvas_pipeline_check(!in_array($ownerKeyV6,array_column($ownerReadV6()['items'],'id'),true),'withdrawn evidence leaves the review immediately');
    $ownerRejectV6(static fn()=>$ownerWriteV6('useful',(int)$ownerRowV6()['version_no']),'a withdrawn suggestion cannot train future decisions');
};
