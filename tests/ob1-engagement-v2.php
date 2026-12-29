<?php
declare(strict_types=1);

// Extend the existing real native Mission and Commerce transaction fixture.
require __DIR__.'/ob1-engagement-regression-v1.php';
require_once __DIR__.'/../includes/agent-review-decisions-v8.php';
require_once __DIR__.'/../includes/agent-coordination-rules-v1.php';
require_once __DIR__.'/../includes/ob1-management-v1.php';
require_once __DIR__.'/../includes/ddd-productivity-sources-v1.php';
require_once __DIR__.'/../includes/ddd-productivity-metrics-v1.php';

$groups=[];
$expect=function(string $group,bool $ok,string $name)use(&$groups){
    check($ok,$name);
    $groups[$group][]=$name;
};
$now=time();
$catalog=vp3_specialist_catalog_v1();
$access=array_fill_keys(array_keys($catalog),['allowed'=>true,'enabled'=>true,'activity_mode'=>'proactive']);
$settings=['rules'=>vp3_coordination_rule_defaults_v1()];
$routes=vp3_engagement_routes_v2(vp3_review_rights_v8($access,$settings));
$g='coverage';
$expect($g,count($routes)===29&&!array_diff_key($catalog,$routes)&&$routes['ob1']==='coordinate','28 specialists and OB1');
$expect($g,!in_array('rules_unavailable',$routes,true)&&count(array_filter($routes,fn($r)=>$r==='verified_finding'))===6,'All paths have owners');
$expect($g,$routes['github']==='watch_only'&&$routes['operator']==='watch_only','Watch-only preserved');
$access['commerce']['activity_mode']='on_request';
$access['mission']['allowed']=false;
$inactive=vp3_engagement_routes_v2(vp3_review_rights_v8($access,null));
$expect($g,$inactive['commerce']==='inactive'&&$inactive['mission']==='inactive'&&$inactive['tasks']==='rules_unavailable','Missing settings and opt-outs');
$native=['a'=>['specialist'=>'tasks'],'b'=>['specialist'=>'tasks'],'c'=>['specialist'=>'research']];
$order=fn($items)=>vp3_ob1_report_order_v4(array_keys($items),$items,$db,$scope,$now);
$expect($g,$order($native)===['a','c','b'],'Second routine slot across roles');
$expect($g,$order(array_slice($native,0,2))===['a','b'],'FIFO within a single role');
$mission=reset($reports);
$native['d']=$mission;
$expect($g,$order($native)===['a','d','b','c']
    &&$order(['a'=>$native['a'],'c'=>$native['c'],'d'=>$mission])===['a','c','d'],
    'Verified choice without displacing an independent specialist already due');
$expect($g,$order(['d'=>['partial'=>true]+$mission]+$native)===['d','a','b','c'],'Oldest protected on incomplete source');
$expect($g,$order($native+['mail'=>['specialist'=>'email','latest_completed_scan'=>['important'=>2]]])[0]==='mail','Important mail priority');
$expect($g,$order($native+['buyer'=>['specialist'=>'commerce','customer_decision'=>true]])[0]==='buyer','Buyer priority');

$g='spacing';
$now=time();
$q=$db->prepare('SELECT * FROM vp3_owner_decisions_v6 WHERE message_id=?');
$q->execute([$saved['id']]);
$posted=$q->fetch(PDO::FETCH_ASSOC);
$other=['topic'=>str_repeat('f',64)]+$posted;
$put=function(array $context,int $age)use($db,$saved,$now){
    $db->prepare('UPDATE chat_messages SET context_json=?,created_at=? WHERE id=?')->execute([
        json_encode($context),gmdate('Y-m-d H:i:s',$now-$age),$saved['id']]);
};
$hold=fn($candidate)=>vp3_engagement_hold_v1($db,$scope,$candidate,$user,$now);
$put([],1);
$expect($g,$hold($posted)==='','Normal reply leaves space for findings');
$put(['source'=>'digest'],1);
$expect($g,$hold($posted)==='','Unrelated digest');
$put(['owner_report_id'=>'other']+$ctx,1);
$expect($g,$hold($posted)==='','Foreign report marker');
$put($ctx,14);
$windows=vp3_engagement_intervals_v13($db,$scope,$now);
$expect($g,$hold($other)==='question_spacing'&&vp3_engagement_spacing_v13($windows,$other,$now)['pause']==='burst'
    &&vp3_engagement_spacing_v13($windows,$other,$now)['next_eligible_at']===$now+1,'Burst next eligible second');
$put($ctx,15);
$expect($g,$hold($other)==='','Independent subject');
$put($ctx,299);
$windows=vp3_engagement_intervals_v13($db,$scope,$now);
$expect($g,$hold($posted)==='question_spacing'&&vp3_engagement_spacing_v13($windows,$posted,$now)['pause']==='subject'
    &&vp3_engagement_spacing_v13($windows,$posted,$now)['next_eligible_at']===$now+1,'Subject next eligible second');
$put($ctx,300);
$expect($g,$hold($posted)==='','Five minute boundary');
$expect($g,$hold(['snooze_until'=>$now+10]+$other)==='deferred','Personal snooze');
$expect($g,$hold(['owner_priority'=>'low']+$other)==='owner_priority','Low priority');
$expect($g,$hold(['owner_priority'=>'informational']+$other)==='owner_priority','Informational');

$g='duplicates';
$choice=$ctx['finding_choice_v2'];
$dupe=fn($current,$hash,$copy)=>vp3_engagement_duplicate_v2($db,$scope,$current,$now,$hash,$copy);
$expect($g,$dupe($posted,$choice,'Edited copy'),'Same decision with changed wording');
$expect($g,!$dupe($other,$choice,$saved['message']),'Independent orders or Missions with equal copy');
$expect($g,!$dupe(['authority'=>str_repeat('e',64)]+$posted,$choice,$saved['message']),'Changed authority');
$expect($g,!$dupe(['role_id'=>'hardware']+$posted,$choice,$saved['message']),'Independent specialist');
$expect($g,!$dupe($posted,vp3_engagement_choice_v2($mission),$saved['message']),'Material state changed');
$expect($g,vp3_engagement_choice_v2($mission)===vp3_engagement_choice_v2(['source_revision'=>'new']+$mission),'Cosmetic revision');
$expect($g,vp3_engagement_choice_v2($mission)!==vp3_engagement_choice_v2(['next_step'=>3]+$mission),'Different failed step');
$legacy=$ctx;unset($legacy['finding_choice_v2']);$put($legacy,301);
$expect($g,$dupe($posted,$choice,$saved['message'])&&!$dupe($other,$choice,$saved['message']),'Legacy scoped question');
$put([],301);
$expect($g,!$dupe($posted,$choice,$saved['message']),'Missing post receipt');
$expect($g,vp3_engagement_prompt_v1(['observed'=>'awaiting_review','proposal_route'=>true]+$mission,$now)===null,'Existing proposal owns review');

$g='follow_through';
$put($ctx,60);
$base=['role'=>'mission','run'=>97,'at'=>$now-120,'start'=>$now-240];
$assignment=['id'=>'a','kind'=>'assignment','status'=>'completed']+$base;
$result=['id'=>'o','kind'=>'outcome','status'=>'report','parent'=>'a']+$base;
$decision=['id'=>'d','kind'=>'decision','parent'=>'a','status'=>'posted']+$base;
$posts=vp3_prod_posts_v1($db,$scope,[(int)$saved['id']=>['parent'=>'d']+$base]);
$post=reset($posts);
$trace=static fn($rows)=>vp3_mgmt_trace_v1([],array_column($rows,null,'id'),['mission'=>'x','video'=>'y'],$now)['assignments'][0];
$expect($g,$post['at']===$now-60,'UTC Chat timestamp');
$expect($g,!vp3_prod_posts_v1($db,[1,1,17,$scope[3]],[(int)$saved['id']=>$base]),'Wrong Agent denied');
$expect($g,$trace([$assignment,$result,$decision,$post])['delivery']==='posted','Recovered exact work decision link');
$expect($g,$trace([$assignment,$result,['parent'=>'o']+$post])['delivery']==='posted','Normal result link');
$expect($g,$trace([$assignment,$result,$post])['delivery']==='unverified','Unlinked post excluded');
$expect($g,$trace([$assignment,$result,$decision,['run'=>98]+$post])['delivery']==='unverified','Wrong run excluded');
$expect($g,$trace([$assignment,$result,$decision,['role'=>'video']+$post])['delivery']==='unverified','Wrong role excluded');
$expect($g,$trace([['delivery'=>'private']+$assignment,$result])['delivery']==='private','Private result retained');
$epochs=['mission'=>'x','ob1'=>'z'];
$reviews=[];
foreach([true,false,'yes'] as $i=>$valid)$reviews[]=vp3_prod_event_v1(['kind'=>'review','status'=>'idle',
    'id'=>str_repeat((string)$i,24),'validated'=>$valid]+$base,$epochs);
$metrics=vp3_prod_metrics_v1($reviews,['mission'=>'Mission','ob1'=>'OB1'],$now-600,$now,['eligible'=>array_keys($epochs)]);
$expect($g,$metrics['team']['reviews']===3&&$metrics['team']['validated_decisions']===1,'Separate assessments and validated decisions');
$expect($g,$metrics['roles']['ob1']['validated_decisions']===1&&!isset($reviews[2]['validated']),'Reject string validation flags');
foreach($groups as $name=>$list){
    if(count($list)!==10)throw new LogicException($name);
    echo $name." 10/10\n";
}
