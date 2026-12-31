<?php
declare(strict_types=1);
// One synthetic source and one adverse counterexample per specialist, real
// review validator, lease, permissions, private SQL store and re-read.
require __DIR__.'/specialist-decisions-v8.php';
require_once __DIR__.'/../includes/agent-finding-engagement-v1.php';
require_once __DIR__.'/../includes/agent-media-entertainment-v1.php';
if($mode==='closed')$pdo->exec('DELETE FROM agent_activity_state');
$now=time();
$observed=vp3_initiative_owner_context_v1($pdo,$one,$binding,false);
scope_check(!empty($observed['quiet_chat'])===($mode==='open'),"Matched $mode owner state");
$expected=[
    'watch_only'=>['github','annotation','operator'],
    'owner_rules'=>['tasks','planning','gmail','media','curiosity','connected-sites','canvas','marketing','transcripts','profile'],
    'verified_finding'=>['commerce','mission','production','video','development','hardware'],
    'specialist_workflow'=>['coding','app-suggestions','image-generator','research','brainstorm'],
    'native_controls'=>['advertising','education','eyes','location'],
    'coordinate'=>['ob1'],
];
$rights=vp3_review_rights_v8($access,$rules);
$routes=vp3_engagement_routes_v2($rights);
$triggers=vp3_engagement_triggers_v1($rights,$now);
$run30=$save("route checks $mode",$eligible,true);
$read30=static fn()=>vp3_review_latest_v8($pdo,$one,$binding,$access,$rules['revision'],['run'=>$run30]);
$restored30=$read30();
$blank=$packet;$blank['evidence']=[];
$missing=decide8($blank,$proposals,$now);
$held30=decide8($falseLead,$proposals,$now);
$verified=[];
foreach($expected as $route=>$group)foreach($group as $id){
    $record=$restored30[$id]??[];
    scope_check(!isset($verified[$id])&&$routes[$id]===$route&&$record['decision_validated']
        &&$record['inspection']['gap']==='none'&&$record['next']==='review'
        &&!isset($deniedRows[$id])&&!isset($missing[$id])&&$held30[$id]['next']==='hold',
        "$id verified review, adverse hold, missing source and denied access");
    if($route==='watch_only')scope_check(count($triggers[$id])>0
        &&array_unique(array_column($triggers[$id],'action'))===['watch'],"$id keeps each trigger private");
    if($id!=='ob1'){
        $denied=$access;
        $denied[$id]['allowed']=false;
        $denied[$id]['reason']='disabled';
        $masked=vp3_review_rights_v8($denied,$rules);
        scope_check(vp3_engagement_routes_v2($masked)[$id]==='inactive'
            &&!isset(vp3_engagement_triggers_v1($masked,$now)[$id]),"$id withdrawn access cannot speak");
    }
    $verified[$id]=$route;
}
scope_check(count($verified)===29&&count($routes)===29&&count($restored30)===29&&$read30()===$restored30
    &&!scope_messages(),'All 29 review receipts survive replay without a message or duplicate');
$roles30=vp3_specialist_catalog_v1();
foreach($roles30 as $id=>$profile){
    if($profile['default_activity_mode']!=='on_request')continue;
    si_edit($id,['activity_mode'=>'on_request']);
    $requested=vp3_specialist_runtime_access_v1($pdo,$one,$id,false);
    $background=vp3_specialist_runtime_access_v1($pdo,$one,$id,true);
    scope_check($requested['allowed']&&!$background['allowed']&&$background['reason']==='on_request_only'
        &&vp3_engagement_routes_v2(vp3_review_rights_v8([$id=>$background],$rules))[$id]==='inactive',
        "$id usable on request while autonomous work stays off");
}
scope_check($roles30['coding']['slot_group']===$roles30['app-suggestions']['slot_group']
    &&$refs['coding']!==$refs['app-suggestions'],'Coding and App Suggestions keep distinct evidence');
scope_check($triggers['connected-sites']['stoneward_activity']['action']==='watch'
    &&$triggers['media']['stoneward_repeat']['action']==='ask','Site activity is private while repeat listening may ask');
$patch=['connected-sites'=>['stoneward_activity'=>'report'],'media'=>['stoneward_repeat'=>'watch']];
$custom=['rules'=>vp3_coordination_rule_patch_v1($rules['rules'],$patch)];
$changed=vp3_engagement_triggers_v1(vp3_review_rights_v8($access,$custom),$now);
scope_check($changed['connected-sites']['stoneward_activity']['action']==='report'&&$changed['media']['stoneward_repeat']['action']==='watch',
    'Actual owner trigger overrides a role-wide summary');
$until=$now+14400;
$paused=vp3_engagement_triggers_v1($rights,$now,$until);
scope_check($paused['media']['stoneward_repeat']['next_eligible_at']===$until
    &&!isset($paused['media']['production_attention']['pause'])&&!isset($paused['connected-sites']['stoneward_activity']['pause'])
    &&vp3_engagement_triggers_v1($rights,$until,$until)===$triggers,'Media-only cooldown and production exception');
$pdo->exec("UPDATE users SET role='member' WHERE id=1");
$nonAdmin=['role'=>'member']+$one;
scope_check(!vp3_specialist_runtime_access_v1($pdo,$nonAdmin,'development',true)['allowed'],'Development denied to a member');
scope_check(!scope_messages()&&!$GLOBALS['scopeInference'],'Private routes never infer, deliver or invoke external tools');
echo "ENGAGEMENT_ROUTES_V30=PASS mode=$mode roles=".count($verified)." guarded=".count($held30)
    ." replay=".count($restored30)." choices=$combos comparisons=$directions\n";
