<?php
declare(strict_types=1);
require __DIR__.'/fixtures/github-dependencies-native-v1.php';
$f=gd_fixture();$pdo=$f['pdo'];$reads=count($GLOBALS['csgHttpReads']);$review=gd_review($f);
csg_check($review['ready']&&(int)$pdo->query('SELECT COUNT(*) FROM chat_github_dependencies_v1')->fetchColumn()===0&&count($GLOBALS['csgHttpReads'])===$reads,'dependency review uses current private watch observations without provider reads or persistence');
$group=gd_save($f,$review);$graph=$group['dependencies'];$nodes=array_column($graph['nodes'],null,'watch_id');
csg_check($graph['order']===array_reverse($f['ids'])&&$nodes[$f['ids'][0]]['status']==='waiting_dependencies'&&$nodes[$f['ids'][2]]['status']==='observed_clear','saved acyclic dependencies calculate a stable order and block earlier PRs until their required PRs merge');
csg_check(!$graph['merge_authorized']&&str_contains($graph['meaning'],'does not prove code integration'),'clear observations grant no merge authority or code-integration claim');
$pdo->prepare('UPDATE agent_github_watches_v1 SET last_success_epoch=?')->execute([time()-5]);$same=vp3_chat_github_watch_group_v1($pdo,$f['scope'],$f['group']['id']);
csg_check($same['projection_revision']===$group['projection_revision']&&$same['dependencies']['nodes'][0]['last_checked_epoch']!==$graph['nodes'][0]['last_checked_epoch'],'fresh check timestamps update without moving an otherwise unchanged dependency Chat to the front');
$revision=$graph['revision'];$again=gd_save($f,$review);
csg_check($again['dependencies']['revision']===$revision&&(int)$pdo->query('SELECT COUNT(*) FROM chat_github_dependencies_v1')->fetchColumn()===1,'a lost save acknowledgment recovers the same dependency plan without another revision');
$stored=$pdo->query('SELECT plan_enc FROM chat_github_dependencies_v1')->fetchColumn();
csg_check(!str_contains($stored,$f['ids'][0])&&$GLOBALS['csgDispatches']===0&&count($GLOBALS['csgHttpReads'])===$reads,'plans are encrypted and review/save cannot issue provider writes or inference');
foreach([
    [['dependent'=>$f['ids'][0],'requires'=>$f['ids'][0]]],
    [['dependent'=>$f['ids'][0],'requires'=>str_repeat('f',32)]],
    [$f['edges'][0],$f['edges'][0]],
    [$f['edges'][0],['dependent'=>$f['ids'][1],'requires'=>$f['ids'][0]]],
] as $invalid)csg_reject(fn()=>gd_review($f,$invalid),'self, outside-group, duplicate and cyclic relationships cannot be reviewed');
csg_reject(fn()=>vp3_github_dependencies_review_v1($pdo,csg_scope(7,12),$f['group']['id'],[]),'another Chat cannot review the original group’s dependency plan');
$GLOBALS['csgPrStates'][18]='merged';$nodes=array_column(gd_refresh($f)['dependencies']['nodes'],null,'watch_id');
csg_check($nodes[$f['ids'][1]]['status']==='merged_dependencies_unverified'&&$nodes[$f['ids'][0]]['status']==='waiting_dependencies','an out-of-order merge cannot bypass an unmet transitive prerequisite');
$GLOBALS['csgPrStates'][18]='passed';gd_refresh($f);
$GLOBALS['csgPrStates'][19]='merged';$graph=gd_refresh($f)['dependencies'];$nodes=array_column($graph['nodes'],null,'watch_id');
csg_check($nodes[$f['ids'][2]]['status']==='merged'&&$nodes[$f['ids'][1]]['status']==='observed_clear'&&$nodes[$f['ids'][0]]['status']==='waiting_dependencies','merged prerequisites advance only the next eligible dependency in the reviewed order');
$GLOBALS['csgPrStates'][18]='conflict';$nodes=array_column(gd_refresh($f)['dependencies']['nodes'],null,'watch_id');
csg_check($nodes[$f['ids'][1]]['status']==='conflict'&&$nodes[$f['ids'][0]]['status']==='waiting_dependencies','current GitHub conflicts remain explicit blockers despite completed checks');
$ref=hash('sha256','dependencies|'.$f['group']['id']);$coordination=vp3_coordination_github_sources_v1($pdo,$f['scope'],[$ref],new DateTimeImmutable('now',new DateTimeZone('UTC')));
csg_check(($coordination['items']['github:'.$ref]['priority']??null)==='high'&&str_contains($coordination['items']['github:'.$ref]['url'],'conversation_id=11'),'OB1 and Top of Mind receive current dependency conflicts in the originating private Chat');
csg_check(vp3_coordination_github_dependencies_v1($pdo,csg_scope(7,12),[$ref])===[],'dependency coordination never moves the plan into another Chat');
$GLOBALS['csgPrStates'][18]='passed';$GLOBALS['csgHeads'][18]=str_repeat('c',40);$nodes=array_column(gd_refresh($f)['dependencies']['nodes'],null,'watch_id');
csg_check($nodes[$f['ids'][1]]['status']==='review_changed'&&$nodes[$f['ids'][0]]['status']==='waiting_dependencies','a changed linked PR head requires a new dependency review before restoring clear observations');
$new=gd_review($f);$group=gd_save($f,$new);$nodes=array_column($group['dependencies']['nodes'],null,'watch_id');
csg_check($nodes[$f['ids'][1]]['status']==='observed_clear','explicit renewed review binds dependencies to the new current head');
$GLOBALS['csgPrStates'][18]='closed';$nodes=array_column(gd_refresh($f)['dependencies']['nodes'],null,'watch_id');
csg_check($nodes[$f['ids'][1]]['status']==='closed'&&$nodes[$f['ids'][0]]['status']==='waiting_dependencies','closing a prerequisite without merging cannot satisfy a dependency');
$GLOBALS['csgPrStates'][18]='merged';$graph=gd_refresh($f)['dependencies'];$nodes=array_column($graph['nodes'],null,'watch_id');
csg_check($nodes[$f['ids'][0]]['status']==='observed_clear','all required merges can clear the selected dependency blocker while preserving the no-merge-authority boundary');
$watch=vp3_github_watch_row_v1($pdo,1,$f['ids'][2]);vp3_github_watch_control_v1($pdo,$f['owner'],$watch['id'],$watch['revision'],'pause');
$nodes=array_column(vp3_chat_github_watch_group_v1($pdo,$f['scope'],$f['group']['id'])['dependencies']['nodes'],null,'watch_id');
csg_check($nodes[$f['ids'][2]]['status']==='unverified'&&$nodes[$f['ids'][1]]['blocking_dependencies'],'paused watches cannot leave dependency evidence labeled current');

$f=gd_fixture();$review=gd_review($f);$GLOBALS['csgHeads'][17]=str_repeat('d',40);gd_refresh($f);
csg_reject(fn()=>gd_save($f,$review),'source changes between review and save reject stale plan approval');
$review=gd_review($f);$other=gd_review($f,[]);gd_save($f,$review);
csg_reject(fn()=>gd_save($f,$other),'concurrent different plans cannot overwrite the reviewed saved revision');
$review=gd_review($f,[]);csg_reject(fn()=>gd_save($f,$review,static fn()=>false),'revoked browser authority prevents dependency persistence');
csg_check(count(vp3_chat_github_watch_group_v1($pdo,$f['scope'],$f['group']['id'])['dependencies']['edges'])===2,'failed browser approval preserves the original plan');
$grant=vp3_github_grant_v1($pdo,$f['owner']);$policy=$grant['policy'];$policy['agent_read']=false;vp3_github_save_setting_v1($pdo,vp3_github_policy_key_v1(1),$policy);
csg_check(!vp3_chat_github_watch_group_v1($pdo,$f['scope'],$f['group']['id'])['dependencies']['available'],'revocation withdraws private dependency relationships');
$policy['agent_read']=true;vp3_github_save_setting_v1($pdo,vp3_github_policy_key_v1(1),$policy);
$pdo->exec('DROP TABLE chat_github_dependencies_v1');$group=vp3_chat_github_watch_group_v1($pdo,$f['scope'],$f['group']['id']);
csg_check($group['dependencies']['reason']==='upgrade_required'&&!vp3_github_dependencies_ready_v1($pdo),'read-only projection detects missing dependency storage without installing it');
vp3_github_dependencies_install_v1($pdo);vp3_github_dependencies_install_v1($pdo);
csg_check(vp3_github_dependencies_ready_v1($pdo),'the explicit dependency migration is idempotent');
$f=gd_fixture();gd_save($f,gd_review($f));$grant=vp3_github_grant_v1($pdo,$f['owner']);$policy=$grant['policy'];$policy['revision']=bin2hex(random_bytes(16));vp3_github_save_setting_v1($pdo,vp3_github_policy_key_v1(1),$policy);
foreach($f['ids'] as $id){$row=vp3_github_watch_row_v1($pdo,1,$id);vp3_github_watch_control_v1($pdo,$f['owner'],$id,$row['revision'],'resume',null,$policy['revision']);}
$group=gd_refresh($f);csg_check($group['dependencies']['available']&&$group['dependencies']['reason']==='plan_access_changed'&&$group['dependencies']['edges']===[],'renewed grant withdraws old relationships while allowing a fresh explicit review');
$group=gd_save($f,gd_review($f));csg_check($group['dependencies']['reason']==='ready'&&count($group['dependencies']['edges'])===2,'explicit renewed approval rebinds a plan to the current grant');
$pdo->prepare('UPDATE chat_github_dependencies_v1 SET plan_enc=?')->execute([ai_encrypt_secret('{}')]);$group=vp3_chat_github_watch_group_v1($pdo,$f['scope'],$f['group']['id']);
csg_check($group['available']&&!$group['dependencies']['available']&&$group['dependencies']['reason']==='plan_unavailable','invalid optional plan data cannot fabricate clear dependencies or discard the normal watch card');
$pdo->exec('DELETE FROM chat_messages');csg_reject(fn()=>gd_review($f),'a missing original Chat card cannot authorize dependency persistence');
$f=gd_fixture();$group=gd_refresh($f,static function($path,$token,$timeout):array{
    $r=csg_http($path,$token,$timeout);if(str_ends_with($path,'/pulls/17'))$r['body']['mergeable']=null;return $r;
});$nodes=array_column($group['dependencies']['nodes'],null,'watch_id');
csg_check($nodes[$f['ids'][0]]['status']==='unverified'&&$nodes[$f['ids'][0]]['reason']==='conflict_status_unverified','unknown GitHub mergeability cannot be promoted to a clear conflict observation');
$pdo->prepare('UPDATE agent_github_watches_v1 SET last_success_epoch=?')->execute([time()-301]);$group=vp3_chat_github_watch_group_v1($pdo,$f['scope'],$f['group']['id']);
csg_check(count(array_filter($group['dependencies']['nodes'],static fn($node)=>$node['status']==='unverified'))===3,'overdue observations cannot remain clear dependency evidence');
$group=gd_refresh($f,static function($path,$token,$timeout):array{
    $r=csg_http($path,$token,$timeout);if(str_ends_with($path,'/pulls/17')){$r['body']['base']['ref']='feature/18';$r['body']['base']['sha']=csg_pr(18)['head']['sha'];}return $r;
});
csg_check($group['dependencies']['edges']===[]&&$group['dependencies']['suggestions']===[['dependent'=>$f['ids'][0],'requires'=>$f['ids'][1]]],'stacked PR suggestions require the exact selected base branch and commit and never auto-save a relationship');
csg_reject(fn()=>gd_review($f,array_fill(0,21,$f['edges'][0])),'dependency reviews retain a bounded edge budget');
echo 'GITHUB_DEPENDENCIES_NATIVE_V1=PASS '.($GLOBALS['csgChecks']??0).' checks; '.$pdo->getAttribute(PDO::ATTR_DRIVER_NAME).PHP_EOL;
