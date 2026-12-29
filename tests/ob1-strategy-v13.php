<?php
declare(strict_types=1);

// Runs the real 28-role inspection and OB1 claim fixture first. All additional
// cases use the same scoped SQLite session, controlled dates and private data.
require __DIR__.'/ob1-scheduling-v9.php';
require_once dirname(__DIR__).'/includes/agent-initiative-runtime-v1.php';
require_once dirname(__DIR__).'/includes/agent-project-planning-v1.php';
require_once dirname(__DIR__).'/includes/agent-finding-engagement-v1.php';
require_once dirname(__DIR__).'/includes/agent-goal-review-v1714.php';
$clock=time();
$setup=['kind'=>'task','revision'=>str_repeat('a',64),'deadline_epoch'=>$clock+540];
$plays=['kind'=>'task','revision'=>str_repeat('b',64)];
$hold=['specialist'=>'connected-sites','status'=>'open','site_kind'=>'vinyl_blocked','revision'=>str_repeat('d',64)];
$evidence=['task:1'=>$plays,'task:2'=>$setup,'task:3'=>$hold];
$study=['tool'=>'work.prepare_private','primary'=>'task:1','refs'=>['task:1'],'focus'=>'Review confirmed plays','report'=>false];
$urgent=['primary'=>'task:3','refs'=>['task:3','task:2']]+$study;
$sorted=vp3_strategy_order_v13([$study,$urgent],$evidence,$clock);
$slot=static fn($seconds)=>vp3_strategy_next_pass_v13($clock,['started'=>$clock,'seconds'=>$seconds]);
$risk=vp3_strategy_timing_v13($sorted[0]['deadline'],$clock,$slot(900));
scope_check($sorted[0]['job']===$urgent&&$sorted[1]['job']===$study&&$risk['priority_reason']==='imminent_override'
    &&$risk['at_risk']&&!vp3_strategy_timing_v13($clock+540,$clock,$slot(300))['at_risk']
    &&vp3_strategy_timing_v13($clock+540,$clock+541,0)['missed']
    &&vp3_ob1_urgency_v12($setup,$clock+540,$clock)<vp3_ob1_urgency_v12($hold,0,$clock),
    '2.01 The earliest setup fact wins, a shorter next pass is safe and a late one retains the miss');
foreach([599,600,601] as $s){
    $evidence['task:2']['deadline_epoch']=$clock+$s;
    $primary=['primary'=>'task:2','refs'=>['task:2']]+$study;
    foreach([$primary,$urgent] as $job){
        $at=vp3_strategy_order_v13([$job],$evidence,$clock)[0]['deadline'];
        scope_check($at===$clock+$s&&(vp3_strategy_timing_v13($at,$clock,0)['priority_reason']==='imminent_override')===($s<=600),
            "2.02 Exact $s second boundary on ".$job['primary']);
    }
}
scope_check(vp3_ob1_deadline_v9([['review_window'=>['start_at_utc'=>gmdate('Y-m-d',$clock)]]+$plays],$clock)===0
    &&vp3_ob1_deadline_v9([['review_window'=>['all_day'=>true,'start_at_utc'=>gmdate(DATE_ATOM,$clock+80)]]+$plays],$clock)===0,
    '2.02 No time inferred for a date or all-day event');
$blocked=[['source'=>'task:3','next'=>'hold']];
$payload=$get($second);
$receipt=vp3_strategy_receipt_v13(1,$payload,[],[],1,true,false,$clock,0);
scope_check(vp3_review_job_allowed_v8($study,$blocked)&&!vp3_review_job_allowed_v8($urgent,$blocked)
    &&vp3_review_job_allowed_v8($urgent,[])&&$receipt['alternative']==='wait'&&$receipt['trigger']==='resolve_conflict'
    &&$receipt['held']&&vp3_strategy_safe_v13($receipt)===$receipt&&vp3_strategy_safe_v13($receipt+['text'=>'private'])===null,
    '2.03 A disputed commercial fact blocks only dependent work and records the reversal trigger');
$history=vp3_initiative_runtime_assessment_rows_v1($pdo,1,17,$binding,true,false);
$records=array_column($history,null,'id');
$proof=json_decode($records[$brief['id']]['receipt_json'],true);
$decision=$proof['ob1_strategy_v13'];
scope_check($decision['reportOnly']&&$decision['assigned']===0&&$decision['trigger']==='authorized_assessment'
    &&!isset(agent_workflow_public_json_v1400(json_encode($proof))['ob1_strategy_v13']),
    '2.04 A report-only pass observes all 28 roles without adding a job or public private data');
$windows=['burst'=>$clock+1,'subjects'=>['one|r'=>$clock+286]];
$timing=static fn($topic,$at)=>vp3_engagement_spacing_v13($windows,['topic'=>$topic,'authority'=>'r'],$at);
$quiet=['start'=>'22:00','end'=>'06:00','active'=>true,'timezone'=>'America/New_York'];
scope_check($timing('other',$clock)['pause']==='burst'&&!$timing('other',$clock+1)
    &&$timing('one',$clock+285)['pause']==='subject'&&!$timing('one',$clock+286)
    &&vp3_engagement_quiet_end_v13($quiet,strtotime('2026-03-08 03:00:00 UTC'))===strtotime('2026-03-08 10:00:00 UTC'),
    '2.04 The shared burst, subject wait and owner local quiet hours expire at their own boundaries');
$ref='task:1501';$versions=$payload['sources'];$native=[$ref=>['revision'=>$versions[$ref]]+$plays];
$tools=['work.prepare_private'=>['ready'=>true]];
$idea=static fn($text)=>(object)['tool'=>'work.prepare_private','primary'=>$ref,'refs'=>[$ref],
    'objective'=>$text,'rationale'=>'Assess privately before requesting approval.'];
$ideas=vp3_initiative_brainstorm_opportunities_v1([$idea('Prepare album art'),$idea('Draft a cover design'),$idea('Review the schedule')],
    $native,array_keys($tools),$tools);
$key=static fn($text)=>vp3_strategy_work_key_v13($binding,['primary'=>$ref,'focus'=>$text]+$study,$versions);
scope_check(count($ideas)===2&&$key('Prepare album art')===$key('Draft a cover design')&&$key('Review the schedule')!==$key('Prepare album art'),
    '2.05 Private preparation and opportunity identity coalesce a paraphrase, retaining a separate objective');
$original=vp3_initiative_brainstorm_result_v1($ideas,$native);
$oneQueued=vp3_initiative_brainstorm_result_v1($ideas,$native,[$original['output']['opportunities'][0]['id']=>'queued']);
$row=$records[$second['id']];
$historyRow=static function(array $prepared)use($row):array{
    $data=json_decode($row['result_json'],true);
    $data['initiative_tool_result']=$prepared;
    $json=json_encode($data,JSON_THROW_ON_ERROR);
    return ['result_json'=>$json,'receipt_json'=>$json]+$row;
};
$open=$historyRow($original);$restarted=$historyRow($oneQueued);
$pending=static fn($rows,$p,$e)=>vp3_strategy_pending_v13($rows,$p,$e,$tools,[]);
$remaining=$pending([$restarted,$open],$payload,$native);
$changed=$native;$changed[$ref]['revision']=str_repeat('e',64);
scope_check(count($pending([$open],$payload,$native))===2&&count($remaining)===1&&$remaining[0]['objective']==='Review the schedule'
    &&!$pending([$restarted],$payload,$changed)&&!$pending([$restarted],['binding'=>[]]+$payload,$native)
    &&!$pending([['receipt_json'=>'{}']+$open],$payload,$native),
    '2.05 Replay recovers only the unassigned objective on matching receipt, grant, Chat and evidence');
// A bounded page may contain only vetoed ideas. Keep scanning after filters,
// then advance the committed cursor before the next oldest active page.
$assessments=[];
foreach(['Compare desks','Compare tablets','Compare chairs','Compare seats'] as $text){
    $fresh=vp3_initiative_brainstorm_opportunities_v1([$idea($text)],$native,array_keys($tools),$tools);
    $assessments[]=$historyRow(vp3_initiative_brainstorm_result_v1($fresh,$native));
}
$fourth=vp3_strategy_pending_v13($assessments,$payload,$native,$tools,[],static fn($value)=>$value['objective']==='Compare seats');
scope_check(count($fourth)===1&&$fourth[0]['objective']==='Compare seats','A fourth valid idea gets through three prior vetoes');
$oldest=null;
for($i=0;$i<26;$i++){
    $goal=['binding'=>$binding,'sources'=>[$ref=>$native[$ref]['revision']]];
    $ok=vp3_initiative_enqueue_v1($pdo,$one,'initiative.plan',$goal,hash('sha256','page-v14-'.$i),$parent14);
    if(!$ok)throw new RuntimeException('Unable to populate history');
    $oldest??=$parent14;
    $current=scope_claim($one,$parent14);
    $fresh=vp3_initiative_brainstorm_opportunities_v1([$idea('Compare option '.($i+1))],$native,array_keys($tools),$tools);
    $result=vp3_initiative_brainstorm_result_v1($fresh,$native);
    $ok=agent_worker_cloud_result_v1910($pdo,$one,$current,true,'Test bounded history',
        ['effect_state'=>'idle','jobs'=>0,'initiative_tool_result'=>$result]);
    if(!$ok['receipt_id'])throw new RuntimeException('Unable to save history');
}
$onePage=vp3_initiative_runtime_assessment_rows_v1($pdo,1,17,$binding,true,false,ideasOnly:true);
$twoPage=vp3_initiative_runtime_assessment_rows_v1($pdo,1,17,$binding,true,false,ideasOnly:true,before:(int)end($onePage)['id']);
scope_check(count($onePage)===25&&(int)$twoPage[0]['id']===$oldest,'The 26th actual saved idea returns on the second page');
foreach(['planning',''] as $role){
    $steps=array_fill(0,7,['done'=>false,'role'=>$role,'hours'=>1,'needs'=>[]]);
    $steps[0]['hours']=48;
    $parallel=vp3_plan_schedule_v1($steps,'parallel',$clock,$clock+172800);
    $sequence=vp3_plan_schedule_v1($steps,'sequence',$clock,$clock+172800);
    $steps[6]['needs']=[0];
    $dependent=vp3_plan_schedule_v1($steps,'parallel',$clock,$clock+172800);
    $steps[1]['done']=$steps[2]['done']=true;
    $recovery=vp3_plan_schedule_v1($steps,'parallel',$clock+3600,$clock+172800);
    scope_check(!array_filter($parallel['deps'])&&$sequence['deps'][6]===[5]&&$dependent['deps'][6]===[0]
        &&$recovery['deps'][6]===[0]&&$recovery['deps'][3]===[]&&!isset($recovery['deps'][1]),
        '2.06 Seven tasks resume independently without weakening true prerequisites for '.($role?:'unassigned work'));
}
$event=['id'=>3,'start_at_utc'=>'2026-03-07 14:00:00','end_at_utc'=>'2026-03-07 15:00:00',
    'timezone'=>'America/New_York','recurrence'=>'daily'];
$slots=user_calendar_occurrences_v1340($event,'2026-03-07 00:00:00','2026-03-09 00:00:00');
$next=user_calendar_occurrences_v1340($event,'2026-03-08 00:00:00','2026-03-09 00:00:00');
$occurrence=static fn($entry)=>vp3_strategy_work_key_v13($binding,['primary'=>'calendar:'.$entry['occurrence_id']]+$study,$versions);
scope_check($slots[1]['start_at_utc']==='2026-03-08 13:00:00'&&$next===[$slots[1]]
    &&$occurrence($slots[0])!==$occurrence($slots[1])&&$occurrence($next[0])===$occurrence($slots[1]),
    '2.07 Saved local recurrence survives midnight and DST with a stable new occurrence identity');
$pdo->exec("CREATE TABLE agent_personal_settings_v1(owner_user_id INTEGER,agent_id INTEGER,specialist TEXT,setting_name TEXT,body_json TEXT)");
$access=vp3_specialist_runtime_access_v1($pdo,$one,'tasks',true);
$access['ready']=true;
$stamp=vp3_response_stamp_v1(hash('sha256',json_encode([$binding['revision'],1,17,170])),$access);
$style=vp3_response_initial_v1($stamp);
$style['style']='short';
$style['test']=['style'=>'next','after'=>0,'started'=>$clock,'until'=>$clock+VP3_PERSONAL_WEEK_V1,'ended'=>false,'ratings'=>[]];
$pdo->prepare("INSERT INTO agent_personal_settings_v1 VALUES(1,17,'tasks','response_learning',?)")->execute([json_encode($style)]);
$cue=static fn($p,$role,$at)=>vp3_response_planner_v1($pdo,$one,$p,['tasks'=>$access],$at,$role)['tasks']??null;
$styles=vp3_response_styles_v1('tasks');
scope_check($cue($binding,null,$clock)===$styles['short']['cue']&&$cue($binding,'tasks',$clock)===$styles['next']['cue']
    &&$cue($binding,'planning',$clock)===$styles['short']['cue']&&!$cue(['conversation_id'=>999]+$binding,'tasks',$clock)
    &&$cue($binding,'tasks',$clock+VP3_PERSONAL_WEEK_V1)===$styles['short']['cue'],
    '2.08 Only the authorized specialist draft can use the trial during the active period');
$pdo->exec("DELETE FROM agent_personal_settings_v1");
scope_check(!$cue($binding,'tasks',$clock),'2.08 A revoked cue cannot enter a queued pass');
require __DIR__.'/fixtures/ob1-strategy-goals-v13.php';
echo "OB1_STRATEGY_V13=PASS mode=$mode roles=29\n";
