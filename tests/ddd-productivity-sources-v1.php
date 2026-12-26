<?php
declare(strict_types=1);

// Isolated worker fixture. No hosted account, model, notification or network.
if(PHP_SAPI!=='cli'||function_exists('db'))exit(64);
require __DIR__.'/fixtures/autonomous-owner-v7.php';
require_once dirname(__DIR__).'/includes/ddd-productivity-v1.php';
require_once dirname(__DIR__).'/includes/ddd-productivity-sources-v1.php';

$grants=vp3_specialist_cycle_access_v1($pdo,$one);
$epochs=['ob1'=>vp3_role_epoch_v3($one,'ob1')];
foreach($grants as $role=>$grant)if($grant['allowed'])$epochs[$role]=vp3_role_epoch_v3($one,$role,$grant);
vp3_initiative_schedule_v1($pdo,$one,17);
$plans=scope_runs(1,17,'initiative.plan');
$plan=(int)end($plans)['id'];
$verified=vp3_initiative_execute_v1($pdo,$one,scope_claim($one,$plan),static fn($p)=>'{"jobs":[]}',allowDelivery:false);
scope_check($verified['ok']&&count($epochs)===29,'An actual isolated planner transaction covers all roles');
$pdo->exec("UPDATE agent_workflow_runs SET created_at=CURRENT_TIMESTAMP,updated_at=CURRENT_TIMESTAMP");
$read=static function(int $since=0,?array $eligible=null,?array $where=null)use($pdo,$one,$grants,$epochs,$scope):array{
    $issues=[];
    $pdo->exec('PRAGMA query_only=ON');
    try{
        $rows=vp3_prod_sources_v1($pdo,$one,$where??$scope,$grants,$eligible??$epochs,$since?:time()-3600,time(),$issues);
        $index=array_column($rows,null,'id');
        scope_check(count($index)===count($rows),'Stable unique event IDs');
        foreach($rows as $row)if(!vp3_prod_event_v1($row,$eligible??$epochs))throw new RuntimeException('Invalid event');
        return [$index,$issues];
    }finally{$pdo->exec('PRAGMA query_only=OFF');}
};
[$actual,$partial]=$read();
scope_check(count(array_filter($actual,static fn($r)=>$r['kind']==='review'))===29
    &&!in_array('outcome',array_column($actual,'kind'),true),'No outputs credited for a planner review alone');
scope_check($partial===['usage_history'],'Missing accounting is visible and cannot remove planner receipts');

$now=time();
$secret='THIS MUST NOT BE EMITTED';
$sources=['task:1'=>str_repeat('b',64)];
$goal=['binding'=>$binding,'sources'=>$sources,'primary'=>'task:1','tool'=>'work.prepare_private',
    'focus'=>$secret,'report'=>true,'ob1_assessment_run_id'=>$plan];
scope_check(vp3_initiative_enqueue_v1($pdo,$one,'initiative.prepare',$goal,hash('sha256','test'),$child),'Queued real assignment');
$pdo->exec("UPDATE agent_workflow_runs SET created_at=CURRENT_TIMESTAMP,updated_at=CURRENT_TIMESTAMP WHERE id=$child");

// Supply one controlled pair of matching action / receipt documents. A
// claimed peer has to survive both fences and the independent-origin checks.
$proof=json_decode($pdo->query("SELECT result_json FROM agent_workflow_actions WHERE run_id=$plan")->fetchColumn(),true);
$proof['effect_state']='assignments_queued';$proof['ob1_assignment_run_ids']=[$child];$proof['jobs']=1;
$proof['role_reviews_v8']['tasks']=array_replace($proof['role_reviews_v8']['tasks'],[
    'outcome'=>'queued','depth'=>'compare','basis'=>'new_fact','preference'=>'default','alternative'=>'wait','next'=>'prepare',
    'source_bound'=>true,'peer_input'=>true,'inspection'=>['fact'=>VP3_REVIEW_DOMAINS_V8['tasks'][0],'gap'=>'none',
        'observations'=>2,'reviewed'=>$now,'recheck'=>$now+60],
    'comparison'=>['advisor'=>'planning','solo'=>'hold','outcome'=>'changed','deadline'=>$now+60,'effect'=>'related',
        'authority'=>$proof['role_reviews_v8']['planning']['fence'],'origins'=>[str_repeat('c',64),str_repeat('d',64)],
        'link'=>str_repeat('f',24)],
]);
$idea=['tool'=>$goal['tool'],'primary'=>$goal['primary'],'refs'=>['task:1'],'objective'=>$secret,
    'rationale'=>'A test proposal for a time-sensitive task.'];
$identity=vp3_initiative_brainstorm_identity_v1($idea['tool'],$idea['primary'],$sources,$secret);
$proof['initiative_tool_result']=vp3_initiative_brainstorm_result_v1([$idea],['task:1'=>['revision'=>$sources['task:1']]],[$identity=>'queued']);
foreach(['actions','receipts'] as $table)
    $pdo->prepare("UPDATE agent_workflow_$table SET result_json=? WHERE run_id=?")->execute([json_encode($proof),$plan]);

$pdo->exec("CREATE TABLE ai_execution_ledger(id INTEGER PRIMARY KEY,user_id INTEGER,agent_id INTEGER,conversation_id INTEGER,
    run_id INTEGER,specialist_key TEXT,service_key TEXT,service_job_key TEXT,source TEXT,service_status TEXT,usage_known INTEGER,
    total_tokens INTEGER,cost_currency TEXT,estimated_cost_micros INTEGER,created_at TEXT);
    INSERT INTO ai_execution_ledger VALUES
        (1,1,17,170,$plan,'','initiative','".hash('sha256','run:'.$plan)."','vp3_cloud','completed',1,1250,'USD',450,CURRENT_TIMESTAMP),
        (2,1,17,170,NULL,'tasks','','','user_provider','unknown',0,0,'USD',NULL,CURRENT_TIMESTAMP),
        (3,2,17,170,NULL,'tasks','','','user_provider','completed',1,999,'USD',999,CURRENT_TIMESTAMP),
        (4,1,17,171,NULL,'tasks','','','user_provider','completed',1,999,'USD',999,CURRENT_TIMESTAMP),
        (5,1,17,170,$plan,'research','initiative','wrong','vp3_cloud','completed',1,999,'USD',999,CURRENT_TIMESTAMP)");
$key=vp3_owner_record_v6($pdo,$scope,'brainstorm','opportunity',str_repeat('e',64),'topic',$epochs['brainstorm'],
    'opportunity','high',$now-7200,$now+7200,$plan,sources:$sources,primary:'task:1');
$pdo->exec("UPDATE vp3_owner_decisions_v6 SET version_no=2 WHERE decision_id='$key';
    INSERT INTO vp3_owner_feedback_v6 VALUES('$key',2,'useful',$now,0)");
[$open,$issues]=$read();
scope_check(!$issues,'Native collector has complete read coverage '.implode(',',$issues));
$get=static fn(string ...$parts):string=>vp3_prod_id_v1($scope,...$parts);
$assignment=$get('assignment',(string)$child);$review=$get('review',(string)$plan,'tasks');
$comparison=$get('comparison',(string)$plan,'tasks','planning');
$opportunity=$get('opportunity',$key);
scope_check(($open[$assignment]['parent']??null)===$review&&($open[$assignment]['active']??null)===true
    &&$open[$review]['source']===$open[$assignment]['source']
    &&($open[$comparison]['link']??null)===str_repeat('f',24),'Only an admitted assignment and independently verified peer link are joined');
$admitted=$open[$get('admitted_idea',$identity)]??[];
scope_check(($admitted['status']??null)==='assigned'&&$admitted['link']===$assignment,'Typed, intent-matched opportunity conversion');
scope_check(!empty($open[$opportunity]['active'])&&$open[$opportunity]['source']===$open[$assignment]['source']
    &&$open[$get('feedback',$key,'2')]['parent']===$opportunity,'Open backlog and owner feedback preserve source revisions');
scope_check(count(array_filter($open,static fn($e)=>$e['kind']==='usage'))===2
    &&$open[$get('usage','1')]['role']==='ob1'&&$open[$get('usage','1')]['value']===450
    &&!isset($open[$get('usage','2')]['tokens'])&&!isset($open[$get('usage','2')]['value']),'Exact usage and unknown costs remain distinct');
[$overlap]=$read($now-60);
scope_check($open===$overlap,'Incremental overlap reuses stable IDs without inflating counts');
[$different]=$read(where:[1,17,171,$scope[3]]);
scope_check(!$different,'Scope mismatch fails closed');
$excluded=$epochs;unset($excluded['planning']);
[$blocked]=$read(eligible:$excluded);
scope_check(!isset($blocked[$comparison])&&!isset($blocked[$review]),'Revoked advisor excludes dependent comparison');

$pdo->exec("UPDATE agent_workflow_runs SET status='completed' WHERE id=$child;
    UPDATE vp3_owner_decisions_v6 SET response='performed',changed_epoch=$now WHERE decision_id='$key';
    INSERT INTO chat_messages(id,conversation_id,user_id,role,message,created_at) VALUES(9001,170,NULL,'assistant','private',CURRENT_TIMESTAMP)");
$document=json_encode(['effect_state'=>'private_draft_ready','initiative_draft'=>$secret,'initiative_message_id'=>9001,
    'initiative_delivery'=>'delivered','initiative_tool_result'=>['draft'=>$secret,'output'=>['status'=>'read_complete']]]);
$pdo->prepare("UPDATE agent_workflow_actions SET status='completed',result_json=?,attempt_count=2 WHERE run_id=?")->execute([$document,$child]);
$pdo->prepare("INSERT INTO agent_workflow_receipts(run_id,owner_user_id,action_id,executor,attempt_no,status,receipt_key,result_json)
    SELECT run_id,owner_user_id,id,'cloud',attempt_count,'completed','productive',? FROM agent_workflow_actions WHERE run_id=?")
    ->execute([$document,$child]);
[$closed,$issues]=$read();
$outcome=$get('outcome',(string)$child);
scope_check(!$issues&&$closed[$outcome]['parent']===$assignment&&$closed[$outcome]['contributors']===['ob1']
    &&$closed[$get('post','9001')]['parent']===$outcome&&$closed[$get('recovery',(string)$child)]['status']==='recovered'
    &&!isset($closed[$assignment]['active'])&&$closed[$opportunity]['status']==='closed','Verified outputs, posts, recovery and closed backlog');
scope_check(!str_contains(json_encode($closed),$secret)&&!str_contains(json_encode($closed),'task:1')
    &&!str_contains(json_encode($closed),$sources['task:1']),'No prompts, drafts or native source IDs');
$pdo->exec("UPDATE agent_workflow_receipts SET result_json='{}' WHERE run_id=$child");
[$broken,$issues]=$read();
scope_check(in_array('workflow_proof',$issues,true)&&!isset($broken[$outcome])&&!isset($broken[$get('post','9001')]),
    'Mismatched output proof yields no accomplishment or Chat claim');
$issues=[];
$worker=vp3_prod_sources_v1($pdo,$one,$scope,$grants,$epochs,time()-3600,time(),$issues,false);
scope_check(!array_intersect(['feedback','decision'],array_column($worker,'kind'))
    &&!in_array($opportunity,array_column($worker,'id'),true),'Revocable owner records are not written to the worker history');
for($i=1;$i<=66;$i++)
    vp3_owner_record_v6($pdo,$scope,'tasks','work',hash('sha256',"extra$i"),"extra$i",$epochs['tasks'],
        'private_review','normal',$now,$now+7200);
$issues=[];
$eligible=vp3_prod_owner_events_v1($pdo,$one,$scope,$grants,$epochs,$now,$issues);
scope_check(!$issues&&isset($eligible[$opportunity])&&count(vp3_owner_rows_v6($pdo,$scope,$now))===64,
    'The DDD backlog extends beyond the original 64-row UI page without changing its defaults');

$pdo->exec("CREATE TABLE agent_image_generations_v1(generation_id TEXT,owner_user_id INTEGER,agent_id INTEGER,
    conversation_id INTEGER,run_id INTEGER,config_json TEXT,asset_id INTEGER)");
$insert=static function(string $kind,string $capability,array $goal,array $result)use($pdo):int{
    $pdo->prepare("INSERT INTO agent_workflow_runs(owner_user_id,agent_id,workflow_type,origin,source_kind,source_key,
        dedupe_key,title,goal,status,execution_target,capability_key,created_at,updated_at)
        VALUES(1,17,?,'chat',?,?,?,?,?,'completed','cloud',?,CURRENT_TIMESTAMP,CURRENT_TIMESTAMP)")
        ->execute([$kind,$kind,$kind,hash('sha256',$kind),'test',json_encode($goal),$capability]);
    $id=(int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO agent_workflow_actions(run_id,owner_user_id,sequence_no,action_key,action_type,label,status,
        execution_target,capability_key,attempt_count,result_json) VALUES(?,1,1,?,'execute','test','completed','cloud',?,1,?)")
        ->execute([$id,$kind,$capability,json_encode($result)]);
    $pdo->prepare("INSERT INTO agent_workflow_receipts(run_id,owner_user_id,action_id,executor,attempt_no,status,receipt_key,result_json)
        VALUES(?,1,?,'cloud',1,'completed',?,?)")->execute([$id,(int)$pdo->lastInsertId(),$kind,json_encode($result)]);
    return $id;
};
$image=$insert('image_generation','images.generate',[],['generation_id'=>'image_generation','asset_id'=>100,'effect_state'=>'image_saved']);
$pdo->prepare("INSERT INTO agent_image_generations_v1 VALUES('image_generation',1,17,170,?,?,100)")
    ->execute([$image,json_encode(['mode'=>'initiative_concept','_specialist_management'=>vp3_specialist_runtime_stamp_v1($grants['image-generator'])])]);
$canvas=$insert('coding_canvas','coding.build',['canvas_id'=>'demo','conversation_id'=>170,
    '_specialist_management'=>vp3_specialist_runtime_stamp_v1($grants['coding'])],['canvas_id'=>'demo','canvas_revision'=>1]);
[$created]=$read();
scope_check(($created[$get('outcome',(string)$image)]['status']??null)==='image'
    &&($created[$get('outcome',(string)$canvas)]['status']??null)==='canvas','Separate image and saved Canvas evidence');
$pdo->exec("UPDATE agent_image_generations_v1 SET asset_id=999");
[$changed]=$read();
scope_check(!isset($changed[$get('outcome',(string)$image)])&&isset($changed[$get('outcome',(string)$canvas)]),
    'Changed image asset proof affects only that output');
echo "DDD productivity source checks passed.\n";
