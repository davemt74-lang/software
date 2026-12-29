<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||function_exists('db'))exit(64);
define('VP3_PHASE4_FIXTURE',true);
require __DIR__.'/specialist-obligations-v8.php';
require_once dirname(__DIR__).'/includes/agent-coordination-work-v1.php';
require_once dirname(__DIR__).'/includes/agent-work-protocol-v1.php';
$scope=vp3_role_scope_v3($one,$binding);
$closed=in_array('--closed',$argv,true);
$tool=$closed?'tasks.read':'work.prepare_private';
if($closed)$pdo->exec("DELETE FROM agent_activity_state");
$focus='Review my open task.';
$fresh=in_array('--fresh',$argv,true);
[$queued,$run]=request_work($fresh,$focus,'task:1002',$tool);
scope_check($queued&&$run>0,'Task work admitted');
prepare_work_v8($run,'CONFIDENTIAL private details');
$proof=vp3_review_proof_v8($pdo,$scope,$run);
scope_check(!scope_messages()&&$proof['result']['initiative_delivery']==='private','The underlying read stays private');
if(!$fresh){
    $requested=request_work(true,$focus,'task:1002',$tool);
    scope_check(!$requested[0]&&!scope_messages(),'Report reuses the original evidence without republishing private work');
}
$saved=$closed?vp3_initiative_delivery_sweep_v1($pdo,4):vp3_initiative_deliver_pending_v1($pdo,$one,17);
$messages=scope_messages();
scope_check($saved&&count($messages)===1,'Requested report produced one separate response');
$mid=(int)$pdo->query('SELECT MAX(id) FROM chat_messages WHERE conversation_id=170')->fetchColumn();
$post=$pdo->query("SELECT * FROM chat_messages WHERE id=$mid")->fetch();
scope_check((int)$post['conversation_id']===170&&str_contains($post['message'],'Only Agent A task')
    &&!str_contains(json_encode($post),'CONFIDENTIAL')&&!str_contains(json_encode($post),'Existing private task')
    &&vp3_review_proof_v8($pdo,$scope,$run)['proof']===$proof['proof'],'The original agent and thread receive only the permitted summary');
$loaded=vp3_initiative_followthrough_load_v1($pdo,$one,scope_principal($one,17),170,$mid);
scope_check($loaded['result']['initiative_draft']===$post['message']&&!str_contains(json_encode($loaded['result']),'CONFIDENTIAL'),
    'Follow-through only exposes the answer');
scope_check(request_work(true,$focus,'task:1002',$tool)===[false,null,$mid]&&!vp3_initiative_delivery_sweep_v1($pdo,4),'A replay returns the existing receipt');
$now=time();
$make=static fn(int $i)=>['type'=>'initiative_coordination','state'=>'needs_owner',
    'evidence_revisions'=>['task:'.$i=>'revision-'.$i],'question'=>'Which option for task '.$i.'?',
    'situation_id'=>'choice-'.$i,'next_step'=>'Choose a time for task '.$i];
$gate=static function(int $i,int $at,array $replace=[],bool $urgent=false,array $evidence=[])use($pdo,$binding,$one,$make,&$gateDetail):string{
    $goal=['tool'=>'coordination.review','binding'=>$binding,'primary'=>'task:'.$i,'sources'=>['task:'.$i=>'revision-'.$i],
        'coordination_route'=>['action'=>'ask','specialist'=>'tasks'],'coordination_priority'=>$urgent?'high':'normal'];
    return vp3_coordination_question_gate_v1($pdo,$goal,$replace+$make($i),$at,$one,$evidence,$gateDetail);
};
$seed=static function(int $i,int $at)use($pdo,$make):int{
    $context=['source'=>'agent_initiative','initiative_work'=>['agent_id'=>17],
        'initiative_followthrough_state'=>['state'=>'open'],'initiative_output'=>$make($i)];
    $pdo->prepare("INSERT INTO chat_messages(conversation_id,user_id,role,message,context_json,created_at)
        VALUES(170,NULL,'assistant',?,?,?)")->execute([$make($i)['question'],json_encode($context),gmdate('Y-m-d H:i:s',$at)]);
    return (int)$pdo->lastInsertId();
};
vp3_owner_install_v6($pdo);
$at=$now-1200;
$minute=(int)gmdate('G',$at)*60+(int)gmdate('i',$at);
$pdo->prepare("INSERT INTO vp3_owner_quiet_v6 VALUES(?,?,?,?,?,?,'UTC',1)")
    ->execute([...$scope,$minute,($minute+30)%1440]);
scope_check($gate(22,$at)==='question_spacing'&&$gateDetail===['reason'=>'quiet','next'=>$at+1800-(int)gmdate('s',$at)],
    'Explicit quiet time is distinguished from duplicate spacing until local quiet end');
$pdo->exec('DELETE FROM vp3_owner_quiet_v6');
$start=$now-1200;
$first=$seed(1,$start);
$pdo->prepare("INSERT INTO chat_messages(conversation_id,user_id,role,message,context_json,created_at)
    VALUES(170,1,'user','An unrelated reply','{}',?)")->execute([gmdate('Y-m-d H:i:s',$start+1)]);
foreach([0,59,60,61,299,300] as $age){
    $at=$start+$age;
    scope_check($gate(2,$at)==='ready','Independent question at '.$age.' seconds');
    scope_check($gate(1,$at,['evidence_revisions'=>['task:1'=>'changed']])===($age<300?'question_spacing':'ready'),
        'Same subject with a changed fact at '.$age.' seconds');
    scope_check($age===300?$gateDetail===null:$gateDetail===['reason'=>'question_spacing','next'=>$start+300],
        'Related question eligibility time at '.$age.' seconds');
    scope_check($gate(1,$at)==='duplicate','Identical question stays coalesced at '.$age.' seconds');
}
scope_check($gate(2,$start+3,[],true)==='ready'
    &&$gate(2,$start+3,[],true,['task:2'=>['revision'=>'stale','priority'=>'high']])==='ready'
    &&$gate(2,$start+3,[],true,['task:2'=>['revision'=>'revision-2','priority'=>'high','due_at'=>gmdate('c',$start+400)]])==='ready',
    'An unrelated question needs no priority exception');
for($i=2;$i<=11;$i++){
    $at=$start+2;
    scope_check($gate($i,$at)==='ready',"Independent decision $i can coexist in the same second");
    $seed($i,$at);
}
$pdo->exec("UPDATE chat_messages SET context_json=json_set(context_json,'$.initiative_followthrough_state.state','answered') WHERE id=$first");
scope_check($gate(2,$now)==='duplicate'&&$gate(1,$now)==='ready','Resolving one subject leaves the other outstanding');
$count=count(scope_messages());
for($i=0;$i<10;$i++){
    scope_check($gate(2,$now+60*$i)==='duplicate'&&!vp3_initiative_delivery_sweep_v1($pdo,4)&&count(scope_messages())===$count,
        'No filler during idle check '.($i+1));
}
if(!$closed){
    foreach(['typed_draft','restored_draft','voice_turn','voice_playback','voice_preview','chat_request'] as $busy){
        $pdo->prepare("UPDATE agent_activity_state SET details_json=?,last_heartbeat_at=NOW() WHERE user_id=1")
            ->execute([json_encode(['conversation_id'=>170,'visible'=>true,'chat_focused'=>true,'chat_busy'=>true,'chat_busy_reason'=>$busy])]);
        scope_check($gate(22,time())==='question_spacing',"Preserve $busy");
        $receipt=['initiative_delivery'=>'pending','initiative_delivery_reason'=>'question_spacing','initiative_question_hold'=>$gateDetail];
        $saved=agent_workflow_public_json_v1400(json_encode($receipt),true);
        scope_check(vp3_agent_protocol_reason_v1($saved)===(str_contains($busy,'draft')?'composing':$busy)
            &&vp3_agent_protocol_hold_next_v1($saved)>time()+80,'DDD distinguishes '.$busy.' and shows expiring heartbeat');
        scope_check(!isset(agent_workflow_public_json_v1400(json_encode($saved))['initiative_question_hold']),
            'Question metadata stays out of public workflow projections');
        if($busy==='voice_playback')scope_check(!vp3_attention_busy_v8($pdo,$one,170),'Existing deliveries keep their timing during playback');
    }
    $pdo->exec("UPDATE agent_activity_state SET last_heartbeat_at=datetime('now','-95 seconds') WHERE user_id=1");
    scope_check($gate(22,time())==='ready'&&$gateDetail===null,'An expired draft heartbeat cannot block a closed-browser question');
    $pdo->prepare("UPDATE agent_activity_state SET details_json=?,last_heartbeat_at=NOW() WHERE user_id=1")
        ->execute([json_encode(['conversation_id'=>170,'visible'=>true,'chat_focused'=>true,'chat_busy'=>false])]);
    scope_check($gate(22,time())==='ready','Questions can resume as soon as playback ends');
}
echo 'SPECIALIST_ENGAGEMENT_V8=PASS '.($closed?'closed':'open')." Chat, real task delivery and controlled question boundaries\n";
