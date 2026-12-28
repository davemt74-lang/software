<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(1);

// The disposable owner has real consent, routing, receipts and a private Chat.
// This suite admits work only. It never executes a model or sends a message.
define('VP3_TRIAL_RECOVERY_V7',true);
require __DIR__.'/fixtures/autonomous-owner-v7.php';
foreach(['opportunity-schedule','brainstorm-specialist','curiosity-analysis','office-entry-scan','mission-schedule',
    'research-schedule','app-suggestions-schedule','media-image-schedule'] as $part){
    require_once dirname(__DIR__).'/includes/agent-initiative-'.$part.'-v1.php';
}
$counts=[];
$check=static function(bool $ok,string $name)use(&$counts,&$section):void{
    if(!$ok)throw new RuntimeException("$section / $name");
    $counts[$section]=($counts[$section]??0)+1;
    echo "PASS $section / $name\n";
};
$refs=static function(string $lane)use($pdo):array{
    $q=$pdo->prepare("SELECT json_extract(goal,'$.primary') FROM agent_workflow_runs
        WHERE source_kind='agent_initiative' AND json_extract(goal,'$.opportunity_lane')=? ORDER BY id");
    $q->execute([$lane]);return $q->fetchAll(PDO::FETCH_COLUMN);
};
$seed=static function(array $goal,string $state='approved',int $owner=1,int $agent=17,
    string $cap='initiative.prepare')use($pdo,$binding):int{
    $pdo->prepare("INSERT INTO agent_workflow_runs(owner_user_id,agent_id,source_kind,source_key,
        execution_target,capability_key,status,goal) VALUES(?,?,'agent_initiative','fixture','cloud',?,?,?)")
        ->execute([$owner,$agent,$cap,$state,json_encode($goal+['binding'=>$binding],JSON_THROW_ON_ERROR)]);
    return (int)$pdo->lastInsertId();
};
$section='Opportunity discovery';
$check(vp3_brainstorm_schedule_v1($pdo,$one,$binding)==='queued'
    &&vp3_brainstorm_schedule_v1($pdo,$one,$binding)==='already_handled','one Brainstorm run per equivalent brief');
$check(vp3_curiosity_analysis_schedule_v1($pdo,$one,$binding)==='queued'
    &&vp3_curiosity_analysis_schedule_v1($pdo,$one,$binding)==='already_handled','one Curiosity run per equivalent brief');

// Introduce two separate owner-confirmed goals with verifiable replies.
require_once dirname(__DIR__).'/includes/agent-curiosity-v1.php';
$private=vp3_curiosity_private_scope_v1($pdo,$one,17,170);
foreach(['garden','kitchen'] as $i=>$topic){
    $thread=vp3_curiosity_new_thread_v1($private,['id'=>$topic,'title'=>$topic],time());
    $assistant=11000+2*$i;$reply=$assistant+1;
    $text='Please build a '.$topic.' tracker';$hash=hash('sha256',$text);
    $context=['initiative_reply_anchor_v1'=>['version'=>1,'owner_user_id'=>1,'agent_id'=>17,'conversation_id'=>170,
        'user_message_id'=>$reply,'initiative_reply'=>['message_id'=>$assistant],'query_hash'=>$hash]];
    $pdo->prepare("INSERT INTO chat_messages(id,conversation_id,user_id,role,message,context_json)
        VALUES(?,170,NULL,'assistant',?,'{}'),(?,170,1,'user',?,?)")
        ->execute([$assistant,$thread['questions'][0]['question'],$reply,$text,json_encode($context)]);
    $thread['state']='answered';$thread['conversation_id']=170;
    $thread['questions'][0]=['state'=>'answered','conversation_id'=>170,'message_id'=>$assistant,'reply_message_id'=>$reply]+$thread['questions'][0];
    $thread['confirmed']['goal']=['conversation_id'=>170,'message_id'=>$reply,'question_id'=>$thread['questions'][0]['id'],'answer_hash'=>$hash];
    vp3_curiosity_write_thread_v1($private,$thread);
}
$check(vp3_brainstorm_schedule_v1($pdo,$one,$binding)==='queued'
    &&vp3_brainstorm_schedule_v1($pdo,$one,$binding)==='capacity','changed Brainstorm evidence progresses within its cap');
$check(vp3_curiosity_analysis_schedule_v1($pdo,$one,$binding)==='queued'
    &&vp3_curiosity_analysis_schedule_v1($pdo,$one,$binding)==='capacity','changed Curiosity evidence progresses within its cap');
$check(vp3_initiative_schedule_app_suggestions_v1($pdo,$one,$binding)==='queued'
    &&vp3_initiative_schedule_app_suggestions_v1($pdo,$one,$binding)==='queued'
    &&count(array_unique($refs('app_suggestions')))===2
    &&vp3_initiative_schedule_app_suggestions_v1($pdo,$one,$binding)==='capacity','distinct confirmed app goals can coexist');
$pdo->exec("UPDATE agent_workflow_runs SET status='completed' WHERE source_kind='agent_initiative'
    AND json_extract(goal,'$.opportunity_lane')='app_suggestions'");
$seed(['opportunity_lane'=>'app_suggestions','canvas_candidate_sources'=>['finding:a'],
    'sources'=>['finding:a'=>'r','canvas:1'=>'c']],'approved',cap:'initiative.plan');
$slots=vp3_discovery_capacity_v2($pdo,1,$binding,'app_suggestions');
$evidence=[];
foreach(['a','b'] as $key){
    $ref='finding:'.$key;
    $evidence[$ref]=['ref'=>$ref,'kind'=>'specialist_finding','specialist'=>'tasks','status'=>'ready',
        'routing'=>'ask','priority'=>'high','revision'=>str_repeat($key,64)];
}
$choices=vp3_initiative_canvas_discovery_sources_v1($pdo,$one,$binding,$evidence,$slots);
$check($choices['candidates']===['finding:b']&&!vp3_discovery_occupied_v2($slots,'canvas:1'),
    'pending assessments reserve only their candidates and leave shared inventory available');

// Native play metadata only. No audio, generation or provider transport.
function get_track_by_id(int $id):?array{return in_array($id,[617,618],true)?['id'=>$id,'title'=>'Local metadata '.$id,'is_published'=>1]:null;}
function can_view_track(array $track,?array $viewer):bool{return ($viewer['id']??0)===1;}
$pdo->exec("INSERT INTO track_play_sessions(id,user_id,track_id,started_at,listened_seconds,qualified_play) VALUES (11,1,617,CURRENT_TIMESTAMP,100,1),(12,1,618,CURRENT_TIMESTAMP,100,1)");
$check(vp3_initiative_schedule_media_images_v1($pdo,$one,$binding)==='queued'
    &&vp3_initiative_schedule_media_images_v1($pdo,$one,$binding)==='queued'
    &&count(array_unique($refs('media_images')))===2
    &&vp3_initiative_schedule_media_images_v1($pdo,$one,$binding)==='capacity','distinct written concepts keep the media cap');
$taskInsert->execute([3400,1,17,'Local task','scope-task-3400','{"task_status":"open"}']);
$check(vp3_initiative_schedule_research_v1($pdo,$one,$binding)==='no_opportunity'&&!$refs('research'),
    'private tasks without a research grant stay private');
foreach([1002=>'Community art exhibitions',3400=>'Urban gardening workshops'] as $id=>$topic){
    agent_brain_v122_upsert_system_memory($one,'initiative_policy','public-research-task:'.$id,
        'Public research task.',['topic'=>$topic,'authorized_message_id'=>$id]);
}
$check(vp3_initiative_schedule_research_v1($pdo,$one,$binding)==='queued'
    &&vp3_initiative_schedule_research_v1($pdo,$one,$binding)==='queued'
    &&count(array_unique($refs('research')))===2
    &&vp3_initiative_schedule_research_v1($pdo,$one,$binding)==='capacity','independent granted research survives a pending assignment');
$time=new DateTimeImmutable('+40 minutes');
$mission=$pdo->query('SELECT mission_id FROM agent_cloud_missions_v1 WHERE owner_user_id=1')->fetchColumn();
$primary='mission:'.$mission;
$sample=['opportunity_lane'=>'missions','tool'=>'work.prepare_private','primary'=>'mission:other',
    'sources'=>['mission:other'=>'old'],'report'=>true];
$first=$seed($sample,'executing');
$check(vp3_initiative_schedule_missions_v1($pdo,$one,$binding,$time)==='queued'
    &&$refs('missions')===['mission:other',$primary]
    &&vp3_initiative_schedule_missions_v1($pdo,$one,$binding,$time)==='capacity',
    'an executing Mission does not consume a second independent discovery slot');
$section='Paused Missions';
$pdo->exec("UPDATE agent_workflow_runs SET status='paused' WHERE source_kind='agent_initiative'
    AND json_extract(goal,'$.opportunity_lane')='missions' AND id<>$first");
$missions=static fn()=>vp3_initiative_mission_assignments_v1($pdo,$one,$binding);
[$full,$history,$slots]=$missions();
$check(!$full&&$slots['active']===1&&isset($slots['paused'][$primary]),
    'paused work reserves exactly its subject without consuming active capacity');
$check(vp3_initiative_schedule_missions_v1($pdo,$one,$binding,$time)==='already_handled'
    &&count($refs('missions'))===2,'an existing paused review stays paused');
$pdo->exec("UPDATE agent_workflow_runs SET title='Revised private review' WHERE source_kind='cloud_mission'");
$revised=vp3_initiative_evidence_v1($pdo,$one,$time,selectedRefs:[$primary],agentId:17);
$check(!isset($history[$primary][$revised[$primary]['revision']])
    &&vp3_initiative_schedule_missions_v1($pdo,$one,$binding,$time)==='already_handled',
    'changing source data cannot evade a subject pause');
$pdo->exec("UPDATE agent_workflow_runs SET status='cancelled' WHERE id=$first");
cloud_mission_prepare_v1($pdo,$one,['thread_id'=>170,'agent_id'=>17,'request_id'=>'independent-review-170',
    'objective'=>'Review a separate set of dashboard options.']);
$pdo->exec("UPDATE agent_workflow_runs SET created_at=CURRENT_TIMESTAMP,updated_at=CURRENT_TIMESTAMP WHERE source_kind='cloud_mission'");
$check(vp3_initiative_schedule_missions_v1($pdo,$one,$binding)!=='queued'
    &&count($refs('missions'))===2,'new owner proposals retain the original fifteen-minute review delay');
$check(vp3_initiative_schedule_missions_v1($pdo,$one,$binding,$time)==='queued'
    &&count(array_unique($refs('missions')))===3,'a different native Mission is discovered alongside a paused review');
$check((int)$pdo->query("SELECT count(*) FROM agent_workflow_runs WHERE source_kind='cloud_mission'
    AND status='approval_pending'")->fetchColumn()===2,'discovery cannot approve or restart a native Mission');
$check(vp3_initiative_schedule_missions_v1($pdo,$one,$binding,$time)==='already_handled'
    &&count($refs('missions'))===3,'second pass does not duplicate an active or paused subject');
foreach(range(1,85) as $i)$seed(['primary'=>'mission:historical-'.$i]+$sample,'completed');
$check(vp3_discovery_occupied_v2($missions()[2],$primary),'pauses remain visible beyond the historical page');
$seed(['binding'=>['conversation_id'=>171]+$binding]+$sample,'paused');
$seed(['binding'=>['revision'=>str_repeat('b',32)]+$binding]+$sample,'paused');
$seed(['binding'=>['screen_enabled'=>true]+$binding]+$sample,'paused');
$seed($sample,'paused',2);
$seed($sample,'paused',1,18);
$check(!vp3_discovery_occupied_v2($missions()[2],'mission:other'),
    'other owners, agents, Chats, revisions and decoded consents are isolated');
$seed(['tool'=>'missions.prepare','primary'=>'task:idea','sources'=>['task:idea'=>'v1']],'paused');
$seed(['tool'=>'missions.prepare','primary'=>'task:planned','sources'=>['task:planned'=>'v1']],'approved');
[$full,,$slots]=$missions();
$check(!$full&&vp3_discovery_occupied_v2($slots,'task:idea')&&vp3_discovery_occupied_v2($slots,'task:planned')
    &&!vp3_discovery_occupied_v2($slots,'task:new'),'shared Mission planning suppresses only equivalent subjects');

$section='Office discovery';
$pdo->exec("INSERT INTO agent_task_lists_v1 VALUES(410,1,17,'Research notes','notes',CURRENT_TIMESTAMP),(411,1,17,'Tax plan','tax',CURRENT_TIMESTAMP);
    INSERT INTO agent_reminders_v1(id,owner_user_id,title,timezone,start_local,recurrence,delivery,next_at,status,conversation_id,created_at,updated_at)
    VALUES(910,1,'Review notes','UTC',CURRENT_TIMESTAMP,'none','chat',CURRENT_TIMESTAMP,'active',170,CURRENT_TIMESTAMP,CURRENT_TIMESTAMP),
      (911,1,'Read report','UTC',CURRENT_TIMESTAMP,'none','chat',datetime(CURRENT_TIMESTAMP,'+9 minutes'),'active',170,CURRENT_TIMESTAMP,CURRENT_TIMESTAMP);");

$scan=static function()use($pdo,$one,$binding){
    $pdo->exec("UPDATE agent_memory_items SET metadata_json=json_set(metadata_json,'$.checked_at',1)
        WHERE user_id=1 AND user_agent_id=17 AND subject='office-entry-scan'");
    vp3_initiative_schedule_office_entries_v1($pdo,$one,$binding);
    return vp3_initiative_office_entry_scan_state_v1($one,$binding);
};
$officeRows=static fn()=> $pdo->query("SELECT json_extract(goal,'$.primary') FROM agent_workflow_runs WHERE source_key LIKE 'office-entry:%' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
$firstScan=$scan();
$check($officeRows()===['task:3400','task-list:411','reminder:911']
    &&array_column($firstScan['checks'],'state')===['queued','queued','queued']
    &&(int)$pdo->query("SELECT COUNT(*) FROM agent_workflow_runs r JOIN agent_reminders_v1 m ON m.id=911
        WHERE r.source_key LIKE 'office-entry:%' AND json_valid(r.goal) AND json_extract(r.goal,'$.primary')='reminder:911'
        AND json_extract(r.goal,'$._deadline_v9')=CAST(strftime('%s',m.next_at) AS INTEGER)")->fetchColumn()===1,
    'each kind gets its own admission on the first visit');
vp3_initiative_schedule_office_entries_v1($pdo,$one,$binding);
$check(count($officeRows())===3&&!vp3_initiative_office_entry_scan_due_v1($one,$binding),
    'the thirty-second owner checkpoint prevents duplicate visits');
$filled=$scan();
$check($filled['checks']['task-list']['state']==='queued'&&$officeRows()[4]==='task-list:410',
    'a waiting task leaves list discovery available');
$check($filled['checks']['reminder']['state']==='queued'&&$officeRows()[5]==='reminder:910',
    'a waiting list and task leave reminder discovery available');
$check($filled['checks']['task']['state']==='queued'&&$officeRows()[3]==='task:1002',
    'the next task can progress while the prior task is waiting');
$check($officeRows()===['task:3400','task-list:411','reminder:911','task:1002','task-list:410','reminder:910'],
    'independent cursors cover each kind and exclude other owners and agents');
$pdo->exec("UPDATE agent_memory_items SET metadata_json=json_set(metadata_json,'$.scanned_at',2)
    WHERE user_id=1 AND user_agent_id=17 AND subject='office-entry-scan'");
$capacity=$scan();
$check($capacity['state']==='capacity'&&$capacity['scanned_at']===2
    &&$capacity['before']===$filled['before']&&count($officeRows())===6,
    'capacity does not advance evidence timestamps or cursors');
$check(vp3_initiative_office_entry_scan_due_v1($one,['conversation_id'=>171]+$binding)
    &&vp3_initiative_office_entry_scan_due_v1($one,['revision'=>'new']+$binding),
    'a previous Chat or policy cannot block a fresh visit');
$pdo->exec("UPDATE agent_workflow_runs SET status='paused' WHERE source_key LIKE 'office-entry:%'
    AND json_extract(goal,'$.primary')='task:3400';
    UPDATE agent_memory_items SET memory_text='Changed while paused' WHERE id=3400");
$taskInsert->execute([3300,1,17,'Another task','scope-task-3300','{"task_status":"open"}']);
$scan();$scan();
$check(count($officeRows())===7&&$officeRows()[6]==='task:3300',
    'a changed paused record is skipped on wraparound while an unrelated task advances');
$check(!$scopeInference&&count(array_unique($officeRows()))===7
    &&!str_contains(json_encode(vp3_initiative_office_entry_scan_state_v1($one,$binding)),'Changed while paused'),
    'no model calls, duplicate work or task contents in the checkpoint');
if(array_values($counts)!==[10,10,10])throw new RuntimeException('Incomplete discovery test matrix.');
echo json_encode($counts,JSON_THROW_ON_ERROR)."\n";
