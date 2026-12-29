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
$r=$execute($next);
scope_check($r['initiative_delivery']==='private'&&$r['initiative_delivery_reason']==='duplicate','Concurrent preparation cannot repeat the same question');
$hold=$record(21,1);
scope_check(vp3_coordination_item_route_v1($settings,$hold)['action']==='watch'
    &&vp3_coordination_item_route_v1(['rules'=>['connected-sites'=>['stoneward_activity'=>'report']]],$hold)['action']==='report',
    'Fulfillment pauses the demand question but preserves explicit reporting');
scope_check($asked($record(21)),'Releasing a pressing hold alone does not repeat an answered matter');
$resolved=$record(19);
scope_check(!empty($resolved['history_only']),'Demand actually clears below threshold');
scope_check(!$asked($record(20)),'A fresh threshold crossing opens a distinct decision');
