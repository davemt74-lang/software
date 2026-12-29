<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||function_exists('db'))exit(64);
require __DIR__.'/agent-stoneward-cases-v1.php';
require_once dirname(__DIR__).'/includes/agent-coordination-schedule-v1.php';
$pdo->exec("UPDATE music_provider_ops_v1 SET scopes='vinyl',access_state='active',control_json='{}'");
if(in_array('--closed',$argv,true))$pdo->exec('DELETE FROM agent_activity_state');
$settings=vp3_coordination_rule_settings_v1($pdo,$one,17,170,vp3_coordination_rules_v1($pdo,$one,17)['revision'],
    ['connected-sites'=>['stoneward_activity'=>'ask']]);
$record=static function(int $requests,int $blocked=0)use($pdo,$save,$read,$snapshot):array{
    $pdo->exec("UPDATE music_provider_ops_v1 SET seq=seq+1");
    $save(['metrics'=>['vinyl_threshold'=>20],'releases'=>[['ref'=>hash('sha256','test release'),'open'=>$requests,'blocked'=>$blocked]]]+$snapshot);
    $items=$read()['items'];
    foreach($items as $item)if(str_contains($item['title'],'Vinyl requests'))return $item;
    throw new RuntimeException('Expected demand case');
};
$first=$record(20);
$primary=$first['ref'];
$route=vp3_coordination_item_route_v1($settings,$first);
$id=vp3_coordination_scan_id_v1($one,$policy,$primary);
$asked=static fn(array $item)=>vp3_coordination_site_asked_v1($pdo,$one,$policy,$id,$primary,$item['site_episode']);
scope_check(!$asked($first)&&$route['action']==='ask','First demand question eligible under Ask');
$execute=static function(array $item)use($id,$primary,$policy,$route,$pdo,$one,$read):array{
    $goal=['binding'=>$policy,'tool'=>'coordination.review','coordination_id'=>$id,'primary'=>$primary,
        'sources'=>[$primary=>$item['revision']],'focus'=>'Review verified requests.',
        'report'=>true,'coordination_coverage'=>vp3_coordination_scan_coverage_v1($read()['coverage']),
        'coordination_priority'=>'normal','coordination_route'=>$route,'coordination_routes'=>[$primary=>$route],
        'coordination_saved'=>true];
    $did=vp3_initiative_enqueue_v1($pdo,$one,'initiative.prepare',$goal,hash('sha256','site-review-'.$item['revision']),$run);
    scope_check($did,'Real site decision admitted');
    $result=vp3_initiative_execute_v1($pdo,$one,scope_claim($one,$run),static function(){throw new RuntimeException('Unexpected inference');});
    scope_check($result['ok'],'Saved question goes through actual worker');
    $row=$pdo->query("SELECT * FROM agent_workflow_runs WHERE id=$run")->fetch(PDO::FETCH_ASSOC);
    return vp3_coordination_verified_run_v1($pdo,$one,$row);
};
$r=$execute($first);
scope_check($r['initiative_delivery']==='delivered'&&$asked($first),'Real delivery and matched receipt establish the question');
$next=$record(21);
scope_check($next['revision']!==$first['revision']&&$asked($next),'Count-only change stays in same decision');
require_once dirname(__DIR__).'/includes/agent-coordination-chat-v1.php';
require_once dirname(__DIR__).'/includes/agent-initiative-engagement-memory-v1.php';
$mid=(int)$r['initiative_message_id'];$principal=vp3_initiative_principal_v1($pdo,$one,17);
$load=static fn()=>vp3_initiative_followthrough_load_v1($pdo,$one,$principal,170,$mid);
$readPost=static fn()=>$pdo->query("SELECT * FROM chat_messages WHERE id=$mid")->fetch(PDO::FETCH_ASSOC);
$display=static fn()=>vp3_coordination_chat_history_v1($pdo,$one,17,170,[$readPost()])[0];
$reply=static function(string $text,callable $model)use($pdo,$one,$principal,$mid,$load):array{
    $post=$load();
    $ref=['message_id'=>$mid,'reply_ref'=>$post['state']['reply_ref'],'revision'=>$post['state']['revision']];
    $pdo->prepare("INSERT INTO chat_messages(conversation_id,user_id,role,message) VALUES(170,1,'user',?)")->execute([$text]);
    $rid=(int)$pdo->lastInsertId();
    return vp3_initiative_followthrough_reply_v1($pdo,$one,$principal,170,$rid,$ref,$text,null,$model);
};
scope_check(($r['initiative_site_intent']??null)===$first['site_intent']&&$first['site_intent']===$next['site_intent'],
    'A count-only revision keeps the same question identity');
scope_check(str_contains($display()['message'],'21 open requests')&&str_contains($readPost()['message'],'20 open requests')
    &&($load()['evidence'][$primary]['revision']??null)===$next['revision'],'Fresh display without rewriting receipt');
$denied=static function()use($load,$display):bool{
    try{$load();return false;}
    catch(RuntimeException $e){return in_array($e->getCode(),[403,409],true)&&!str_contains($display()['message'],'open requests');}
};
$pdo->beginTransaction();
$pdo->exec("UPDATE music_provider_ops_v1 SET access_state='revoked'");
scope_check($denied(),'A revoked site cannot be reopened by the original question');
$pdo->rollBack();
$pdo->beginTransaction();
$save(['metrics'=>['vinyl_threshold'=>19],'releases'=>[['ref'=>hash('sha256','test release'),'open'=>21,'blocked'=>0]]]+$snapshot);
$changed=$read()['items'][$primary];
scope_check($denied()&&!vp3_coordination_site_asked_v1($pdo,$one,$policy,$id,$primary,$changed['site_episode'],$changed['site_intent']),
    'Threshold change cannot rebind the old question or suppress the new one');
$pdo->rollBack();
$pdo->beginTransaction();
$record(21,1);
scope_check($denied(),'Fulfillment holds disable same-episode rebasing');
$pdo->rollBack();
$r=$execute($next);
scope_check($r['initiative_delivery']==='private'&&$r['initiative_delivery_reason']==='duplicate','Concurrent preparation cannot repeat the same question');
$bare=$reply('Yes',static function(){throw new RuntimeException('Bare consent reached inference');});
scope_check(!$bare['initiative_followthrough']['continuation_run_id']&&!empty($bare['advisory_context']['followup_clarification']),
    'Bare consent never carries to a newer count');
$out=$reply('Review 100 copies by June 1. '.str_repeat('Keep it private. ',160).'Only if demand remains above 20.',static function(string $input)use($record):string{
    scope_check(str_contains($input,'21 open requests'),'Inference sees fresh verified demand');
    $record(22);
    return '{"intent":"advance","focus":"Review the proposed date and capacity privately."}';
});
$child=(int)$out['initiative_followthrough']['continuation_run_id'];
$childGoal=json_decode($pdo->query("SELECT goal FROM agent_workflow_runs WHERE id=$child")->fetchColumn(),true);
scope_check($child>0&&$childGoal['sources']===[$primary=>$read()['items'][$primary]['revision']]
    &&str_contains($out['advisory_context']['proposal_text'],'22 open requests'),'Private review binds the final count after a slow reply');
scope_check(vp3_initiative_followthrough_job_current_v1($pdo,$one,$childGoal,$child)['state']['state']==='queued',
    'Existing owner reply and child job still verify');
$pdo->beginTransaction();$record(23);
try{vp3_initiative_followthrough_job_current_v1($pdo,$one,$childGoal,$child);throw new RuntimeException('Moved a queued decision to new evidence');}
catch(Vp3InitiativeSourcesChangedV1 $e){scope_check(true,'A queued job never inherits another revision');}
$pdo->rollBack();
$completed=vp3_initiative_execute_v1($pdo,$one,scope_claim($one,$child),static function(string $input)use($primary):string{
    $job=json_decode($input,true);
    scope_check(str_contains($input,'22 open requests')&&str_ends_with($job['owner_reply'],'Only if demand remains above 20.'),
        'Worker receives final demand and the condition beyond character 2500');
    return json_encode(['title'=>'Pressing review','summary'=>'Compare 22 requests against the proposed 100 copies for June 1.',
        'state'=>'resolved','question'=>'','next_step'=>'Keep requests separate from confirmed orders.','refs'=>[$primary]]);
});
scope_check(!empty($completed['ok'])&&$load()['state']['state']==='completed','Fresh private review completes without a domain action');
$hold=$record(21,1);
scope_check(vp3_coordination_item_route_v1($settings,$hold)['action']==='watch'
    &&vp3_coordination_item_route_v1(['rules'=>['connected-sites'=>['stoneward_activity'=>'report']]],$hold)['action']==='report',
    'Fulfillment pauses the demand question but preserves explicit reporting');
scope_check($asked($record(21)),'Releasing a pressing hold alone does not repeat an answered matter');
$resolved=$record(19);
scope_check(!empty($resolved['history_only']),'Demand actually clears below threshold');
scope_check(!$asked($record(20)),'A fresh threshold crossing opens a distinct decision');
