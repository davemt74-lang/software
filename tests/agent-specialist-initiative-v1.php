<?php
declare(strict_types=1);

require __DIR__.'/fixtures/initiative-scope-ready-v1.php';
require __DIR__.'/fixtures/specialist-controls-v5.php';
$binding=vp3_initiative_policy_v1($one,17);
$cases=[
    'tasks'=>['tool'=>'tasks.read'],
    'planning'=>['tool'=>'calendar.read'],
    'research'=>['tool'=>'topic.research'],
    'brainstorm'=>['tool'=>'brainstorm.explore'],
    'curiosity'=>['tool'=>'curiosity.analyze'],
    'profile'=>['tool'=>'work.prepare_private','primary'=>'specialist:profile:conversation:1'],
    'media'=>['tool'=>'playlist.prepare'],
    'coding'=>['tool'=>'canvas.prepare'],
    'app-suggestions'=>['opportunity_lane'=>'app_suggestions'],
    'canvas'=>['tool'=>'coordination.review','coordination_route'=>['specialist'=>'canvas']],
    'mission'=>['tool'=>'missions.prepare'],
    'marketing'=>['tool'=>'work.prepare_private','primary'=>'specialist:marketing:product-plan:1'],
    'commerce'=>['tool'=>'products.content.prepare'],
    'gmail'=>['tool'=>'gmail.prepare_reply'],
    'transcripts'=>['tool'=>'transcripts.read'],
    'connected-sites'=>['tool'=>'connected-sites.scan'],
    'eyes'=>['tool'=>'chat.check_in','primary'=>'eyes-visit:123e4567-e89b-42d3-a456-426614174000'],
    'location'=>['tool'=>'coordination.review','coordination_route'=>['specialist'=>'location']],
    'operator'=>['tool'=>'coordination.review','coordination_route'=>['specialist'=>'operator']],
];
foreach($cases as $id=>$goal){
    scope_check(vp3_initiative_goal_specialist_v1($goal)===$id,$id.' assignment resolves its canonical executor identity');
    si_edit($id,['enabled'=>false]);
    $before=(int)$pdo->query('SELECT COUNT(*) FROM agent_workflow_runs')->fetchColumn();
    $payload=['binding'=>$binding,'sources'=>[]]+$goal;
    $queued=vp3_initiative_enqueue_v1($pdo,$one,$id==='app-suggestions'?'initiative.plan':'initiative.prepare',$payload,hash('sha256','denied-'.$id));
    scope_check(!$queued&&(int)$pdo->query('SELECT COUNT(*) FROM agent_workflow_runs')->fetchColumn()===$before,
        $id.' is rejected by the actual Initiative enqueue adapter without creating a workflow');
    si_edit($id,['enabled'=>true,'activity_mode'=>'proactive']);
}
scope_check(vp3_initiative_goal_specialist_v1(['tool'=>'connected-sites.scan','connected_site_target'=>['provider'=>'stoneward']])==='media',
    'Stoneward listening analysis belongs to Media rather than a Connected Sites slot');
si_edit('media',['enabled'=>false]);$network=0;
try{vp3_stoneward_media_scan_v1($pdo,$one,new DateTimeImmutable('now',new DateTimeZone('UTC')),[],static function()use(&$network):array{$network++;return [];});
    throw new RuntimeException('Expected disabled Media denial');}
catch(Vp3SpecialistUnavailableV1){scope_check($network===0,'disabled Media stops the actual Stoneward scanner before any source request');}
si_edit('media',['enabled'=>true,'activity_mode'=>'proactive']);
scope_check(vp3_initiative_goal_specialist_v1(['tool'=>'chat.check_in','primary'=>'curiosity-finding:'.str_repeat('a',32)])==='curiosity',
    'a generic check-in cannot bypass Curiosity activation for its saved finding');
scope_check(vp3_initiative_goal_specialist_v1(['tool'=>'work.prepare_private','primary'=>'specialist:gmail:'.str_repeat('a',64)])==='gmail',
    'private-preparation delegation cannot hide the Gmail source behind the coordinator');

// A real queued task report must be fenced before reading sources or invoking a model.
$goal=['binding'=>$binding,'sources'=>['task:1002'=>str_repeat('a',64)],'tool'=>'tasks.read','primary'=>'task:1002',
    'focus'=>'Review the current task.','report'=>true];
$run=null;
scope_check(vp3_initiative_enqueue_v1($pdo,$one,'initiative.prepare',$goal,hash('sha256','managed-task'),$run)&&is_int($run),
    'an allowed native Initiative task admission persists a real queued workflow');
$saved=$pdo->query('SELECT goal FROM agent_workflow_runs WHERE id='.$run)->fetchColumn();
scope_check(isset(json_decode($saved,true)['_specialist_management']['entitlement_revision']),
    'the persisted assignment contains user, admin and package policy fences');
si_edit('tasks',['enabled'=>false]);si_edit('tasks',['enabled'=>true]);$modelCalls=0;
$result=vp3_initiative_execute_v1($pdo,$one,scope_claim($one,$run),static function()use(&$modelCalls):string{$modelCalls++;return '{"draft":"Should not run"}';});
scope_check(!$result['ok']&&$result['reason']==='specialist_unavailable'&&$modelCalls===0,
    'the native Initiative worker rejects a pre-disable task after re-enable before source reads or model transport');
si_edit('brainstorm',['activity_mode'=>'on_request']);
scope_check(!vp3_initiative_enqueue_v1($pdo,$one,'initiative.prepare',['binding'=>$binding,'sources'=>[],'tool'=>'brainstorm.explore'],hash('sha256','on-request-auto')),
    'on-request Brainstorm prevents autonomous enqueue without changing its active selection');

// Duplicate detection reads semantic work, while the persisted management
// fence still governs whether an existing assignment is allowed to execute.
$eyesRef='eyes-visit:123e4567-e89b-42d3-a456-426614174000';
$eyesGoal=['binding'=>$binding,'sources'=>[$eyesRef=>hash('sha256','managed visit')],
    'eyes_visit_ref'=>$eyesRef,'reassessment_slot'=>100];
$eyesOriginal=$eyesGoal;$eyesRun=null;
scope_check(vp3_initiative_enqueue_v1($pdo,$one,'initiative.plan',$eyesGoal,hash('sha256','managed eyes assessment'),$eyesRun),
    'installed Eyes assessment is admitted through the actual shared enqueue adapter');
$eyesJson=$pdo->query('SELECT goal FROM agent_workflow_runs WHERE id='.$eyesRun)->fetchColumn();
$eyesSaved=json_decode($eyesJson,true,16,JSON_THROW_ON_ERROR);
$eyesStamp=$eyesSaved['_specialist_management']??null;
scope_check(is_array($eyesStamp)&&$eyesStamp['id']==='eyes'&&$eyesStamp['entitlement_revision']!==''
    &&vp3_specialist_runtime_assert_v1($pdo,$one,'eyes',true,$eyesStamp,true)['allowed'],
    'queued Eyes assessment retains its installed current authorization fence');
$eyesLater=array_replace($eyesGoal,['reassessment_slot'=>101]);
scope_check(vp3_initiative_brainstorm_pending_v1($pdo,$one,$eyesLater),
    'installed stamped Eyes assessment remains pending in a later reassessment slot');
scope_check(!vp3_initiative_brainstorm_pending_v1($pdo,$one,$eyesLater+['_other_internal_field'=>'different work'])
    &&!vp3_initiative_brainstorm_pending_v1($pdo,$one,array_replace($eyesLater,
        ['sources'=>[$eyesRef=>hash('sha256','changed managed visit')]])),
    'duplicate reader ignores only its named server field and preserves actual source changes');
scope_check($eyesGoal===$eyesOriginal
    &&$pdo->query('SELECT goal FROM agent_workflow_runs WHERE id='.$eyesRun)->fetchColumn()===$eyesJson,
    'duplicate reader preserves the caller payload and complete stored management fence byte for byte');
si_edit('eyes',['enabled'=>false]);si_edit('eyes',['enabled'=>true]);$modelCalls=0;
$result=vp3_initiative_execute_v1($pdo,$one,scope_claim($one,$eyesRun),static function()use(&$modelCalls):string{
    $modelCalls++;return '{"jobs":[]}';
});
scope_check(!$result['ok']&&$result['reason']==='specialist_unavailable'&&$modelCalls===0
    &&$pdo->query('SELECT goal FROM agent_workflow_runs WHERE id='.$eyesRun)->fetchColumn()===$eyesJson,
    'semantic duplicate detection cannot refresh or authorize an Eyes assignment after disable and re-enable');
echo 'SPECIALIST_INITIATIVE_V1=PASS ('.$checks.' cases)'.PHP_EOL;
