<?php
declare(strict_types=1);

require __DIR__.'/fixtures/specialist-soul-v5.php';
require __DIR__.'/agent-specialist-initiative-v1.php';
require_once dirname(__DIR__).'/includes/agent-specialist-work-cycle-v1.php';
require_once dirname(__DIR__).'/includes/agent-specialist-review-v2.php';
require_once dirname(__DIR__).'/includes/agent-specialist-delivery-v5.php';
require_once dirname(__DIR__).'/includes/agent-initiative-specialist-reports-v1.php';
require_once dirname(__DIR__).'/includes/agent-development-v1.php';

require __DIR__.'/fixtures/delivery-sources-v5.php';
$one['role']='admin';
$binding=vp3_initiative_policy_v1($one,17);
vp3_agent_memory_scope_set_current_v410(1,17);
vp3_role_install_v3($pdo);
vp3_dev_install_v1($pdo);
vp3_dev_set_mode_v1($pdo,$one,'outline',0);
foreach(VP3_DELIVERY_ROLES_V5 as $role){
    si_edit($role,['enabled'=>true,'activity_mode'=>'on_request']);
    scope_check(!vp3_specialist_runtime_access_v1($pdo,$one,$role,true)['allowed'],$role.' honors on-request mode');
    si_edit($role,['activity_mode'=>'proactive']);
    scope_check(vp3_specialist_runtime_access_v1($pdo,$one,$role,true)['allowed'],$role.' independently checks permitted sources');
}
require __DIR__.'/fixtures/delivery-annotations-v5.php';
for($i=2;$i<=7;$i++){
    $pdo->exec("INSERT INTO browser_shares_v2010 VALUES($i,1,'PRIVATE TITLE','https://example.org/$i','PRIVATE REGION $i','PRIVATE NOTE $i',NULL);
        INSERT INTO browser_capture_deliveries_r4 VALUES($i,1,$i,170,101,CURRENT_TIMESTAMP)");
}
$pdo->exec("INSERT INTO browser_capture_deliveries_r4 VALUES(8,1,2,180,101,CURRENT_TIMESTAMP)");
delivery_setup_v5($pdo);
[$watched,$planned]=delivery_sources_v5($pdo,$one);
$before=count(scope_messages());
putenv('VP3_AGENT_DEVELOPMENT_BASE_SHA='.str_repeat('a',40));
for($i=0;$i<6;$i++){
    vp3_dev_create_v1($pdo,$one,'PRIVATE PROPOSAL review a missed check-in.',1,170,static fn()=>['ok'=>false]);
}
$page=static function(string $role,int $offset=0)use($pdo,$one,$binding){
    $stamp=vp3_specialist_runtime_stamp_v1(vp3_specialist_runtime_access_v1($pdo,$one,$role,true));
    return vp3_delivery_page_v5($pdo,$one,$binding,$role,$offset,$stamp);
};
[$status,$dev,$next]=$page('development');
$scope=vp3_role_scope_v3($one,$binding);
$case=reset($dev);
scope_check(count($dev)===1&&$case['observed']==='repeated_failure'&&$case['failed_attempts_in_last_five']===5
    &&$next===4&&!$page('development',$next)[1]&&!str_contains(json_encode($dev),'PRIVATE PROPOSAL'),
    'repeated failures across two pages produce one private, bounded proposal without the request');
[$state,$head,$after]=$page('annotation');
$tail=$page('annotation',$after)[1];
scope_check(count($head+$tail)===7&&$after===4&&in_array('question_in_note',array_column($tail,'observed'),true)
    &&!str_contains(json_encode($head+$tail),'PRIVATE'),'a question behind newer notes remains discoverable in the original Chat only');

$pdo->beginTransaction();
vp3_initiative_owner_lock_v1($pdo,$one);
vp3_specialist_cycle_tick_v1($pdo,$one,$binding,time()-601);
$pdo->commit();
$seen=[];
for($pass=0;$pass<8;$pass++){
    $claims=vp3_review_reserve_v2($pdo,$one,$binding);
    if(!$claims)break;
    $seen+=vp3_review_discover_v2($pdo,$one,$binding,$claims,[]);
}
$read=static function()use($pdo,$one,$binding){
    $coverage=[];
    return vp3_delivery_reports_v5($pdo,$one,$binding,$coverage);
};
$reports=$read();
scope_check(count(array_unique(array_column($reports,'specialist')))===4
    &&in_array('awaiting_review',array_column($reports,'observed'),true)
    &&in_array('awaiting_first_observation',array_column($reports,'observed'),true),
    'all four roles submit distinct observations together without inferring outcomes for the open Mission or watch');
scope_check(count(array_intersect_key($reports,$dev))===1&&count(array_intersect_key($reports,$head))===4,
    'the server sweep hands off authorized work even when other sources have no records');
$waiting=vp3_role_stage_v3($pdo,$one,$binding,['report_keys'=>$reports],time());
scope_check($waiting===vp3_role_stage_v3($pdo,$one,$binding,['report_keys'=>$read()],time()),
    'replaying the same inspection does not enqueue a duplicate proposal');
$pdo->exec("UPDATE browser_shares_v2010 SET selected_text='new region' WHERE id=7");
scope_check(count(array_intersect_key($read(),$head))===3,'the source region changes before reinspection and its old conclusion is gone');
$pdo->exec("UPDATE browser_shares_v2010 SET deleted_at=CURRENT_TIMESTAMP WHERE id=6");
scope_check(count(array_intersect_key($read(),$head))===2&&isset($read()[array_key_first($dev)]),
    'deleting a note leaves other sources and the development proposal available');
$pdo->exec("UPDATE users SET role='member' WHERE id=1");
scope_check(!array_intersect_key($read(),$dev)&&count(array_intersect_key($read(),$head))===2,
    'a stale admin principal cannot keep the private proposal after losing the role');
$pdo->exec("UPDATE users SET role='admin' WHERE id=1");
si_edit('annotation',['activity_mode'=>'on_request']);
scope_check(!array_intersect_key($read(),$head),'on-request mode retires outstanding automatic note findings');

putenv('VP3_AGENT_DEVELOPMENT_PREVIEW_ORIGIN=https://stage.example.org');
putenv('VP3_AGENT_DEVELOPMENT_RUNNER_TOKEN='.str_repeat('x',48));
vp3_dev_set_mode_v1($pdo,$one,'code_stage',1);
scope_check(!array_intersect_key($read(),$dev),'a new control epoch retires the earlier proposal');
$queued=vp3_dev_create_v1($pdo,$one,'Check the original case in isolation.',2,170);
$claim=vp3_dev_claim_v1($pdo);
scope_check($claim&&$claim['id']===$queued['id'],'a separately permitted native job can be claimed');
$write=$pdo->prepare('UPDATE agent_development_revisions_v1 SET status=?,result_json=?,stage_expires_at=?,lease_expires_at=0 WHERE id=?');
$artifact=json_encode(['head_sha'=>str_repeat('b',40),'artifact_sha'=>str_repeat('c',64),
    'preview_url'=>'https://stage.example.org/revisions/'.str_repeat('b',40).'/']);
foreach(['staged','approved','published'] as $status){
    $write->execute([$status,$artifact,time()+100,$queued['id']]);
    $report=array_values($page('development')[1])[0];
    scope_check($report['observed']===$status&&!isset($report['publish'])&&!isset($report['tool']),$status.' is separate from deployment and gives no release authority');
}
$write->execute(['approved',$artifact,time()-1,$queued['id']]);
scope_check(array_values($page('development')[1])[0]['observed']==='stage_needs_revalidation','expired preview cannot count as a current approval');
$write->execute(['publishing',$artifact,time()+1,$queued['id']]);
scope_check(array_values($page('development')[1])[0]['observed']==='uncertain','an expired publication lease requires independent verification');
$pending=vp3_dev_create_v1($pdo,$one,'An unrelated revision waiting for the runner.',2,170);
si_edit('development',['enabled'=>false]);
scope_check(!vp3_dev_claim_v1($pdo)&&vp3_dev_row_v1($pdo,1,$pending['id'])['status']==='cancelled'
    &&!array_intersect_key($read(),$dev)&&count(scope_messages())===$before,
    'disabling the specialist cancels its queued work at claim and no assessment sends a message');
echo "GROUP_F_DELIVERY_V5=PASS\n";
