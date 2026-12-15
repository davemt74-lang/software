<?php
declare(strict_types=1);

// The established Education order suite provides real private sessions and package policies.
$startDirectory=$checks;
$directoryRead=static fn($attrs=[])=>$write($read(),$attrs+['action'=>'home_directory','operation'=>'list']);
$directoryPin=static fn($s,$kind,$on,$extra=[])=>$write($s,$extra+['action'=>'home_directory','operation'=>'pin',
    'kind'=>$kind,'pinned'=>$on,'directory_revision'=>$s['directory']['revision'],'stamp'=>$s['directory']['stamp']]);
$directoryOpen=static fn($s,$kind)=>$write($s,['action'=>'personal_home','operation'=>'load','kind'=>$kind]);
$expected=static function()use($pdo,$owner){
    $roster=vp3_specialist_management_state_v1($pdo,$owner);
    return array_column(array_filter($roster['specialists'],fn($row)=>$row['allowed']&&$row['rail_visible']),'id');
};
$list=$directoryRead();$visible=array_column($list['directory']['items'],'id');
canvas_pipeline_check($visible===$expected()&&in_array('tasks',$visible,true)&&!in_array('development',$visible,true),'Directory is the permitted roster without the admin-only specialist');
canvas_pipeline_check($list['directory']['pins']===[]&&$list['directory']['revision']===0&&$list===$directoryRead(),'Opening twice creates no favorites');
$reject(fn()=>$directoryRead(['scope'=>'other']),409,'Wrong Chat cannot list');
$reject(fn()=>$directoryRead(['operation'=>'launch']),422,'No implicit tool dispatch');
$reject(fn()=>$directoryPin($list,'development',true),403,'Cannot pin an inaccessible app');
$reject(fn()=>$directoryPin($list,'tasks',1),422,'Pin choice must be boolean');
$reject(fn()=>$directoryPin($list,'tasks',true,['layout'=>[]]),422,'Pins cannot change layouts');
$reject(fn()=>$directoryPin($list,'tasks',true,['stamp'=>'other']),409,'No obsolete permission stamp');
$reject(fn()=>$directoryPin($list,'tasks',true,['directory_revision'=>'0']),409,'Strict pin revision type');
$reject(fn()=>$directoryPin($list,'tasks',true,['scope'=>'other']),409,'No wrong Chat pin');
$onePin=$directoryPin($list,'tasks',true);
canvas_pipeline_check($onePin['directory']['pins']===['tasks']&&$onePin===$directoryRead()&&$directoryPin($onePin,'tasks',true)===$onePin,'Pin persists and idempotent save keeps revision');
$reject(fn()=>$directoryPin($list,'planning',true),409,'A stale second device cannot overwrite pins');
$twoPins=$directoryPin($onePin,'planning',true);
canvas_pipeline_check($twoPins['directory']['pins']===['tasks','planning'],'Favorites keep chosen order');
$removed=$directoryPin($twoPins,'tasks',false);
canvas_pipeline_check($removed['directory']['pins']===['planning'],'Remove only one pin');
canvas_pipeline_check(!vp3_personal_setting_read_v1($pdo,2,7,'directory','pinned_specialists')['revision']&&
    !vp3_personal_setting_read_v1($pdo,1,8,'directory','pinned_specialists')['revision'],'Favorites isolated by owner and agent');
$before=vp3_discovery_read_v1($pdo,$owner,$binding);
foreach(vp3_specialist_catalog_v1() as $id=>$item){
    if(in_array($id,['operator','education','curiosity'],true))continue;
    $ids=vp3_discovery_home_sections_v1($id);
    canvas_pipeline_check($ids===['workspace','activity','drafts','preferences'],'Per-app sections for '.$id);
    if(!in_array($id,$visible,true)){
        $reject(fn()=>$directoryOpen($removed,$id),403,'No direct read of unavailable '.$id);
        continue;
    }
    $first=$directoryOpen($removed,$id);
    $next=['order'=>['activity','workspace','drafts','preferences'],'collapsed'=>['drafts'],'compact'=>true];
    canvas_pipeline_check($first['home']['revision']===0&&$first['home']['kind']===$id,'No other layout leaks into '.$id);
    $saved=$saveHome($first,$next);
    canvas_pipeline_check($saved===$directoryOpen($removed,$id)&&$saved['home']['layout']===$next,'Live save and reopen '.$id);
    $reject(fn()=>$saveHome($first,$next),409,'Reject stale layout for '.$id);
    $undo=$sendHome($saved,'undo');
    canvas_pipeline_check($undo['home']['layout']===$first['home']['layout'],'Undo '.$id);
    $again=$saveHome($undo,$next);$reset=$sendHome($again,'reset');
    canvas_pipeline_check($reset['home']['layout']===$first['home']['layout']&&$reset['home']['previous']===$next,'Reversible reset '.$id);
}
$deny=$directoryOpen($removed,'tasks');
$reject(fn()=>$directoryOpen($removed,'ob1'),422,'Coordinator has no separate app');
$reject(fn()=>$directoryOpen($removed,'email'),422,'No duplicate alias home');
$reject(fn()=>$saveHome($deny,$next,['kind'=>'planning']),409,'Cannot use a different specialist stamp');
$reject(fn()=>$saveHome($deny,['order'=>['activity','workspace','execute','preferences']]+$next),422,'No tool id as section');
$reject(fn()=>$saveHome($deny,['collapsed'=>$next['order']]+$next),422,'One expanded section is required');
canvas_pipeline_check($directoryRead()===$removed&&vp3_discovery_read_v1($pdo,$owner,$binding)===$before,'Layouts leave pins, goals, activity and feedback unchanged');
$setPlanning=static function($on)use($pdo,$owner){
    $state=vp3_specialist_management_state_v1($pdo,$owner);
    vp3_specialist_management_update_v1($pdo,$owner,'planning',$state['revision'],['enabled'=>$on]);
};
$prior=$directoryOpen($removed,'planning');$setPlanning(false);
$suspended=$directoryRead();
canvas_pipeline_check(!$suspended['directory']['pins']&&!in_array('planning',array_column($suspended['directory']['items'],'id'),true),'Disabled apps disappear from pins and list');
$reject(fn()=>$saveHome($prior,$next),403,'Disabled app cannot save');
$reject(fn()=>$directoryPin($removed,'planning',false),403,'Cannot address a disabled favorite');
$reject(fn()=>$write($removed,['action'=>'specialist_dashboard','operation'=>'open','kind'=>'planning']),403,'Disabled app cannot read prompts');
$reject(fn()=>$write($removed,['action'=>'specialist_dashboard','operation'=>'save_prompt','kind'=>'planning',
    'stamp'=>$prior['home']['stamp'],'prompt_id'=>'','prompt_revision'=>0,'title'=>'x','text'=>'y']),403,'Disabled app cannot save prompts');
$setPlanning(true);
$reject(fn()=>$saveHome($prior,$next),409,'Re-enabled app requires fresh stamp');
$reject(fn()=>$directoryPin($removed,'tasks',true),409,'Re-enabled app invalidates old pin stamp');
canvas_pipeline_check($directoryRead()['directory']['pins']===['planning'],'Reactivated favorites recover');
$pdo->exec("UPDATE agent_personal_settings_v1 SET body_json='{\"format\":2}' WHERE setting_name='pinned_specialists'");
$future=$directoryRead();
canvas_pipeline_check(!$future['directory']['editable']&&$future['directory']['items'],'Unknown pin format keeps directory usable');
$reject(fn()=>$directoryPin($future,'tasks',true),409,'Unknown pin format cannot be overwritten');
echo 'SPECIALIST_DIRECTORY=PASS ('.($checks-$startDirectory)." checks)\n";

// Expand only the disposable fixture after the restricted account checks. Exercise
// all specialist IDs through the real scoped API, including package-only apps.
$pdo->exec("ALTER TABLE users ADD COLUMN role VARCHAR(20) DEFAULT NULL");
$pdo->exec("UPDATE users SET role='admin' WHERE id=1");
$GLOBALS['profileSpecialistCapabilities']['profile_agent.access']=true;
$record=vp3_specialist_management_record_v1($pdo,$owner,vp3_specialist_management_rollout_v1($pdo));
$all=[];
foreach(vp3_specialist_catalog_v1() as $id=>$def){
    $record['preferences'][$id]['enabled']=true;
    if($def['kind']==='extra')$all[$id]=true;
}
$record['preferences']['planning']['display_name']='My week';
$pdo->prepare('UPDATE agent_specialist_management_v1 SET preferences_json=?,legacy_access_json=? WHERE owner_user_id=1')
    ->execute([json_encode($record['preferences']),json_encode($all)]);
$pdo->exec("DELETE FROM agent_personal_settings_v1 WHERE setting_name IN ('pinned_specialists','home_layout')");
$full=$directoryRead();
canvas_pipeline_check(count($full['directory']['items'])===count(vp3_specialist_catalog_v1()),'An eligible account can see every enabled app');
foreach($full['directory']['items'] as $row){
    $id=$row['id'];
    if(!vp3_shared_specialist_home_v1($id))continue;
    $initial=$directoryOpen($full,$id);$saved=$saveHome($initial,$next);
    canvas_pipeline_check($saved===$directoryOpen($full,$id)&&$saved['home']['layout']===$next&&
        $sendHome($saved,'undo')['home']['layout']===$initial['home']['layout'],'Full roster save, reopen and undo '.$id);
}
echo 'FULL_ROSTER=PASS ('.count($full['directory']['items'])." specialists)\n";
require __DIR__.'/agent-discovery-prompts-v1.php';
if(!defined('VP3_DIRECTORY_BROWSER'))require __DIR__.'/agent-discovery-learning-v1.php';
if(!defined('VP3_DIRECTORY_BROWSER'))require __DIR__.'/agent-discovery-outcomes-v1.php';
if(!defined('VP3_DIRECTORY_BROWSER'))require __DIR__.'/agent-discovery-monitor-v1.php';
if(!defined('VP3_DIRECTORY_BROWSER'))require __DIR__.'/agent-discovery-everyday-v1.php';
if(!defined('VP3_DIRECTORY_BROWSER'))require __DIR__.'/agent-discovery-adaptation-v1.php';
if(!defined('VP3_DIRECTORY_BROWSER'))require __DIR__.'/agent-discovery-workflows-v1.php';
if(!defined('VP3_DIRECTORY_BROWSER'))require __DIR__.'/agent-discovery-improvements-v1.php';
