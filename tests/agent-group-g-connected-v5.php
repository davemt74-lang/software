<?php
declare(strict_types=1);

require __DIR__.'/fixtures/specialist-soul-v5.php';
require __DIR__.'/fixtures/initiative-scope-ready-v1.php';
require __DIR__.'/fixtures/specialist-controls-v5.php';
require __DIR__.'/fixtures/initiative-live-route-v5.php';
require __DIR__.'/fixtures/connected-sources-v5.php';
require_once dirname(__DIR__).'/includes/agent-specialist-work-cycle-v1.php';
require_once dirname(__DIR__).'/includes/agent-specialist-review-v2.php';
require_once dirname(__DIR__).'/includes/agent-initiative-connected-sites-v1.php';

vp3_agent_memory_scope_set_current_v410(1,17);
vp3_role_install_v3($pdo);
$policy=vp3_initiative_policy_v1($one,17);
foreach(VP3_CONNECTED_ROLES_V5 as $role){
    si_edit($role,['enabled'=>true,'activity_mode'=>'on_request']);
    scope_check(!vp3_specialist_runtime_access_v1($pdo,$one,$role,true)['allowed'],$role.' honors on-request mode');
    si_edit($role,['activity_mode'=>'proactive']);
}
connected_setup_v5($pdo);
$pdo->exec("CREATE TABLE agent_compute_preferences(user_id INTEGER PRIMARY KEY,preference TEXT);
    CREATE TABLE agent_compute_overrides(user_id INTEGER,agent_id INTEGER,preference TEXT);
    INSERT INTO agent_compute_preferences VALUES(1,'vp3_cloud')");
$page=static function(string $role,int $offset=0)use($pdo,$one,$policy){
    $stamp=vp3_specialist_runtime_stamp_v1(vp3_specialist_runtime_access_v1($pdo,$one,$role,true));
    return vp3_connected_page_v5($pdo,$one,$policy,$role,$offset,$stamp);
};
$site=connected_property_v5($pdo,1);
$stale=connected_property_v5($pdo,2,false,'unavailable');
$sales=connected_property_v5($pdo,3,true);
[$project,$draft]=connected_design_v5($pdo,$one);
[$phone,$rule]=connected_arrival_v5($pdo,true);
connected_reference_v5($pdo);
connected_live_v5($pdo);
$before=count(scope_messages());
$all=[];
foreach(VP3_CONNECTED_ROLES_V5 as $role){
    [$status,$data]=$page($role);
    $all+=$data;
    scope_check(count($data)===['connected-sites'=>3,'hardware'=>1,'location'=>2,'eyes'=>2][$role],$role.' reads independent records');
}

$observations=array_column($all,null,'observed');
scope_check(isset($observations['open_ticket_exception'],$observations['feed_stale'],$observations['closed_day_sales_only'])
    &&!isset($observations['closed_day_sales_only']['tickets_checked'])&&!isset($observations['feed_stale']['tickets_checked']),
    'a stale store leaves an independent open ticket, and sales never certify a ticket');
scope_check($observations['simulation_fault']['blocked']===1&&$observations['simulation_fault']['physical_measurement']==='unknown',
    'exact replay of a saved sensor failure leaves a physical test open');
scope_check($observations['recent_authorized_zone_entry']['direction']==='phone_to_owner'
    &&$observations['saved_option_only']['direction']==='owner_to_phone'&&!$observations['saved_option_only']['uses_live_fix'],
    'the inbound holder grant is independent of an outbound saved plan');
scope_check($observations['authorized_reference_only']['capture_time']==='unknown'
    &&!$observations['provisional_camera_signal']['identity_verified'],'a previously saved photo cannot establish live identity');
$encoded=json_encode($all,JSON_THROW_ON_ERROR);
foreach(['PRIVATE','34.67893','111.78554','9432.10',$phone,$rule,$site,$project['id']] as $value)
    if(str_contains($encoded,$value))throw new RuntimeException('Leaked raw source data.');
$combined=vp3_connected_verification_v5($all);
scope_check(!$combined['capture_authorized']&&!$combined['device_action_authorized']&&$combined['current_presence']==='unverified'
    &&$combined['handoff']==='unverified','OB1 cannot infer pickup, identity or fulfillment from correlated signals');

$pdo->beginTransaction();
vp3_initiative_owner_lock_v1($pdo,$one);
vp3_specialist_cycle_tick_v1($pdo,$one,$policy,time()-601);
$pdo->commit();
$observed=[];
for($i=0;$i<8;$i++){
    $claims=vp3_review_reserve_v2($pdo,$one,$policy);
    if(!$claims)break;
    $observed+=vp3_review_discover_v2($pdo,$one,$policy,$claims,[]);
}
$read=static function()use($pdo,$one,$policy){
    $coverage=[];
    return vp3_connected_reports_v5($pdo,$one,$policy,$coverage);
};
scope_check(array_keys($read())===array_keys($all),'the real worker journals eight distinct reports with no new camera or scan');
$cycle=vp3_review_load_v2($pdo,1,17);
scope_check(!str_contains(json_encode($cycle),'PRIVATE')&&!str_contains(json_encode($cycle),$phone),
    'the review checkpoint retains no place, image, device identifier or project notes');
$scopeB=vp3_initiative_policy_v1($one,18);
$coverage=[];
scope_check(!vp3_connected_reports_v5($pdo,$one,$scopeB,$coverage),'another Agent cannot inherit unreviewed records');

$kinds=static fn()=>array_column($read(),'source_kind');
connected_live_v5($pdo,0,2);
scope_check(!in_array('camera_context',$kinds(),true)&&in_array('saved_visual_reference',$kinds(),true),
    'a different capture generation cannot inherit the previous observation');
connected_live_v5($pdo,100);
scope_check(count($page('eyes')[1])===1,'a new heartbeat cannot refresh an expired visual sample');
connected_live_v5($pdo);
$pdo->exec("UPDATE agent_compute_preferences SET preference='homeserver_only'");
scope_check(!in_array('camera_context',$kinds(),true),'unavailable private routing never falls back to Cloud for live samples');
$pdo->exec("UPDATE agent_compute_preferences SET preference='vp3_cloud'");
$pdo->exec("UPDATE agent_activity_state SET details_json='{}' WHERE user_id=1");
scope_check(!in_array('camera_context',$kinds(),true)&&in_array('saved_visual_reference',$kinds(),true),
    'stopping the camera leaves separately permitted reference metadata usable');
$pdo->exec('UPDATE studio_participants SET local_visual_consent=0 WHERE id=501');
scope_check(!in_array('saved_visual_reference',$kinds(),true),'withdrawn reference consent retires the matching report');

$pdo->exec('UPDATE vp3_phone_devices_v1 SET accuracy=300');
scope_check(!in_array('phone_arrival',$kinds(),true),'inaccurate live fixes cannot establish a current zone match');
$pdo->exec('UPDATE vp3_phone_devices_v1 SET accuracy=9,fix_at=fix_at-120');
scope_check(!in_array('phone_arrival',$kinds(),true),'a stale fix cannot refresh a current arrival');
$pdo->exec('UPDATE vp3_phone_devices_v1 SET fix_at=fix_at+120,generation=4');
scope_check(!in_array('phone_arrival',$kinds(),true),'another phone generation cannot reuse an arrival');
$pdo->exec('UPDATE vp3_phone_devices_v1 SET generation=3');
scope_check(in_array('phone_arrival',$kinds(),true),'the exact current arrival remains eligible');
vp3_phone_owner_v1($pdo,1,'stop',['device_id'=>$phone,'generation'=>3,'request_id'=>'group-g-stop-1234']);
scope_check(!in_array('phone_arrival',$kinds(),true)&&in_array('saved_trip',$kinds(),true),
    'native Stop removes a pending arrival while the independently saved trip continues');
$pdo->exec('DELETE FROM vp3_phone_trip_shortcuts_v1');
scope_check(!in_array('saved_trip',$kinds(),true),'deleting the saved plan retires its report');

$draft['threshold']=73;
vp3_hardware_request_v1($pdo,$one,$project+['action'=>'lab_save','expected_revision'=>1,
    'request_id'=>'ff000000-1111-4111-8111-000000000004','draft'=>$draft]);
scope_check(!in_array('prototype_lab',$kinds(),true)&&array_column($page('hardware')[1],'observed')===['untested_revision'],
    'a saved revision cannot inherit an older simulation');
$sample=['online'=>true,'level'=>86,'battery'=>90,'fault'=>''];
vp3_hardware_request_v1($pdo,$one,$project+['action'=>'lab_run','expected_revision'=>2,
    'request_id'=>'ff000000-1111-4111-8111-000000000005','steps'=>[$sample]]);
$run=$page('hardware')[1];
$draft['threshold']=91;
$preview=vp3_hardware_request_v1($pdo,$one,['owner_id'=>1,'action'=>'lab_preview','draft'=>$draft,'steps'=>[$sample]]);
scope_check(reset($run)['observed']==='simulation_only'&&reset($run)['physical_measurement']==='unknown'
    &&reset($run)['saved_revision']===2&&$page('hardware')[1]===$run,'an unsaved preview cannot inherit or replace the saved simulation');
$pdo->exec("UPDATE vp3_hardware_lab_records_v1 SET data_json=REPLACE(data_json,'\"events\":1','\"events\":99') WHERE kind='run' AND revision=2");
scope_check(!$page('hardware')[1]&&$page('hardware')[0]==='limited','a fabricated simulator count cannot pass the model replay');
$pdo->prepare('DELETE FROM vp3_gelato_connections_v1 WHERE id=?')->execute([$stale]);
scope_check(count($read())===2&&in_array('site_tickets',$kinds(),true),'disconnecting one site preserves the independent ticket and sales evidence');
$pdo->prepare("UPDATE vp3_gelato_connections_v1 SET scopes_json='[]' WHERE id=?")->execute([$sales]);
scope_check($kinds()===['site_tickets'],'retiring a sales grant leaves only the unrelated authorized ticket');
for($i=4;$i<=8;$i++)connected_property_v5($pdo,$i);
$pdo->exec('UPDATE vp3_connected_site_reports_v1 SET checked_at=1 WHERE location_id>=4');
$duplicate=sprintf('%032x',4);
$place=['id'=>4,'name'=>'PRIVATE LOCATION','timezone'=>'UTC'];
$pdo->prepare('UPDATE vp3_gelato_connections_v1 SET locations_json=? WHERE id=?')
    ->execute([json_encode(array_fill(0,12,$place)),$duplicate]);
$broken=connected_property_v5($pdo,9);
$pdo->prepare("UPDATE vp3_gelato_connections_v1 SET locations_json='[' WHERE id=?")->execute([$broken]);
$siteReport=vp3_connected_sites_report_v1($pdo,['user'=>$one,'principal'=>['kind'=>'user_agent','owner_user_id'=>1]]);
scope_check($siteReport['connections'][$broken]['state']==='unavailable'&&$siteReport['connections'][$site]['state']==='ready'
    &&count($siteReport['connections'][$duplicate]['locations'])===1,'malformed and duplicate grants do not bury an independent property');
$scans=static function()use($pdo){
    $targets=[];
    foreach(scope_runs(1,17,'initiative.prepare') as $run){
        $goal=json_decode($run['goal'],true);
        if(($goal['tool']??null)==='connected-sites.scan')$targets[]=$goal['connected_site_target']['location_id'];
    }
    return $targets;
};
vp3_initiative_connected_sites_schedule_v1($pdo,$one,$policy);
scope_check($scans()===[4,5,6,7],'a single pass admits four new site jobs');
vp3_initiative_connected_sites_schedule_v1($pdo,$one,$policy);
vp3_initiative_connected_sites_schedule_v1($pdo,$one,$policy);
scope_check($scans()===[4,5,6,7,8],'the fifth site proceeds despite four busy sites without duplicate work');
si_edit('connected-sites',['enabled'=>false]);
scope_check(!$read()&&count(scope_messages())===$before,'disabled sources disappear without posting, ordering, polling or restarting sensors');
echo "GROUP_G_CONNECTED_V5=PASS\n";
